<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Contagem\Service\LockBusy;
use Baja\Contagem\Service\ProvaLock;
use Baja\Model\Prova;
use Baja\Notas\Recalculations;
use Baja\Notas\ScoreRows;
use Baja\Posicoes\EventGraph;

/**
 * Stores a config: the one way the new editors save, create, copy and put
 * back an older version.
 *
 * In ONE step, with the config's row locked:
 *
 *   1. the event is finished, and no reason was given   → reason_needed
 *   2. it is what is stored already                     → unchanged
 *   3. somebody changed it since it was opened          → conflict
 *   4. it has an error the stored one does not have     → refused
 *   5. the version before goes to the backups, the new one is stored, the
 *      history gets a line, and the points are marked as outdated
 *
 * Then, with nothing locked, the points are worked out again, as today's
 * pages do (Baja\Notas\Recalculations). If that takes longer than somebody
 * waits, the mark stays and the work is finished later.
 *
 * The lap counting changes its settings inside the same JSON, so a prova is
 * saved under its count lock: neither can erase what the other just wrote.
 *
 * Who may do it is the caller's to check.
 */
final class ConfigSaver
{
    /**
     * @param string $user who is saving, for the history
     * @param ?string $reason why, when the event is finished
     */
    public function __construct(private readonly string $user, private readonly ?string $reason = null)
    {
    }

    /**
     * @param string $openedVersion StoredConfig::$version when the editor opened it
     * @param ?string $restored the backup or history line the text came from, for the history
     * @throws LockBusy when the lap counting holds the prova for too long
     */
    public function save(Draft $draft, string $openedVersion, ?string $restored = null): SaveResult
    {
        return $this->finish($draft, $this->locked($draft, fn(): SaveResult => ScoreRows::step(function () use ($draft, $openedVersion, $restored): SaveResult {
            $stored = ConfigStore::read($draft->kind, $draft->eventId, $draft->id, true);
            if ($stored === null) {
                return new SaveResult(SaveResult::CONFLICT, null);  // deleted meanwhile
            }
            if ($draft->sameAs($stored->config)) {
                return new SaveResult(SaveResult::UNCHANGED, $stored);
            }
            if ($stored->version !== $openedVersion) {
                return new SaveResult(SaveResult::CONFLICT, $stored);
            }
            $refused = $this->refusal($draft, $stored->config, $stored);
            if ($refused !== null) {
                return $refused;
            }
            $textChanged = !(new Draft($draft->kind, $draft->eventId, $draft->id, $stored->config->name, $stored->config->provas, $draft->json->text))->sameAs($stored->config);
            $backups = $draft->kind->backupColumn() !== null && $textChanged && !$stored->config->json->isBlank()
                ? Backups::read($stored->backups)->push($stored->config->json->text)->json()
                : null;
            ConfigStore::write($draft, $backups);
            return $this->recorded($draft, $stored, $restored === null ? ConfigHistory::SAVED : ConfigHistory::RESTORED, $restored);
        })));
    }

    /**
     * Stores a new prova or resultado.
     *
     * @param ?StoredConfig $source what it is a copy of. Its own errors do not stop the copy
     */
    public function create(Draft $draft, ?StoredConfig $source = null): SaveResult
    {
        return $this->finish($draft, ScoreRows::step(function () use ($draft, $source): SaveResult {
            $stored = ConfigStore::read($draft->kind, $draft->eventId, $draft->id, true);
            if ($stored !== null) {
                return new SaveResult(SaveResult::EXISTS, $stored);
            }
            $refused = $this->refusal($draft, $source?->config, null);
            if ($refused !== null) {
                return $refused;
            }
            try {
                ConfigStore::create($draft);
            } catch (\PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062) {
                    return new SaveResult(SaveResult::EXISTS, null);  // somebody else created it this instant
                }
                throw $error;
            }
            $from = $source === null ? null : ($source->config->kind === ConfigKind::Prova ? $source->config->eventId . '_' : '') . $source->config->id;
            return $this->recorded($draft, null, $source === null ? ConfigHistory::CREATED : ConfigHistory::COPIED, $from);
        }));
    }

    /**
     * Stores or removes a named backup. The config does not change, so there
     * is no line in the history and no recalculation.
     *
     * @param callable(Backups): Backups $change
     */
    public static function changeBackups(ConfigKind $kind, string $eventId, string $id, callable $change): void
    {
        ScoreRows::step(static function () use ($kind, $eventId, $id, $change): void {
            $stored = ConfigStore::read($kind, $eventId, $id, true);
            if ($stored !== null) {
                ConfigStore::writeBackups($kind, $eventId, $id, $change(Backups::read($stored->backups))->json());
            }
        });
    }

    /** @param ?Draft $baseline the config whose errors are not new */
    private function refusal(Draft $draft, ?Draft $baseline, ?StoredConfig $stored): ?SaveResult
    {
        if (self::isFinished($draft->eventId) && $this->reason === null) {
            return new SaveResult(SaveResult::REASON_NEEDED, $stored);
        }
        $problems = ConfigValidator::problems($draft, $baseline);
        foreach ($problems as $problem) {
            if ($problem->blocks()) {
                return new SaveResult(SaveResult::REFUSED, $stored, $problems);
            }
        }
        return null;
    }

    public static function isFinished(string $eventId): bool
    {
        $statement = ConfigStore::connection()->prepare('SELECT finalizado FROM evento WHERE evento_id = ?');
        $statement->execute([$eventId]);
        return (bool) $statement->fetchColumn();
    }

    /** After the write, in the same transaction: the line in the history and the mark on the points. */
    private function recorded(Draft $draft, ?StoredConfig $before, string $action, ?string $origin): SaveResult
    {
        // Read back: MySQL orders the keys its own way, and the version is of what is stored.
        $after = ConfigStore::read($draft->kind, $draft->eventId, $draft->id);
        ConfigHistory::add($action, $this->user, $this->reason, $origin, $before, $after);
        if ($draft->kind === ConfigKind::Prova) {
            Recalculations::request($draft->eventId, $draft->id);
        } elseif ($draft->kind === ConfigKind::Resultado) {
            foreach (self::readers($draft) as $provaId) {
                Recalculations::request($draft->eventId, $provaId);
            }
        }
        return new SaveResult(SaveResult::SAVED, $after);
    }

    /** Works the points out, with the transaction over and nothing locked. */
    private function finish(Draft $draft, SaveResult $result): SaveResult
    {
        if ($result->status !== SaveResult::SAVED || $draft->kind === ConfigKind::Menu) {
            return $result;
        }
        $done = $draft->kind === ConfigKind::Prova
            ? Recalculations::runAndWait($draft->eventId, $draft->id)
            : Recalculations::runAllAndWait($draft->eventId, self::readers($draft));
        return new SaveResult($result->status, $result->stored, $result->problems, $done);
    }

    /** @return list<string> the provas that take a position from this resultado, and those they feed */
    private static function readers(Draft $draft): array
    {
        $graph = EventGraph::load($draft->eventId);
        return $graph->recalculationOrder([], $graph->provasReading($draft->id));
    }

    /** @param callable(): SaveResult $step */
    private function locked(Draft $draft, callable $step): SaveResult
    {
        if ($draft->kind !== ConfigKind::Prova) {
            return $step();
        }
        $prova = new Prova();
        $prova->setEventoId($draft->eventId);
        $prova->setProvaId($draft->id);
        return (new ProvaLock($prova))->run($step);
    }
}
