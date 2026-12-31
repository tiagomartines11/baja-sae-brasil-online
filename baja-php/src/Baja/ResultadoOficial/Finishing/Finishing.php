<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\ContagemService;
use Baja\Contagem\Service\LockBusy;
use Baja\Evento\EventEnding;
use Baja\Evento\EventLock;
use Baja\Evento\EventLocked;
use Baja\Evento\PointsPending;
use Baja\Fila\QueueChange;
use Baja\Formula\FormulaEngines;
use Baja\Logger;
use Baja\Model\EventoQuery;
use Baja\Model\Prova;
use Baja\Notas\Recalculations;
use Baja\Posicoes\EventGraph;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultadoOficial\KnownDifferences;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\VersionKind;
use Baja\ResultsArchive\Queue;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Ends an event and saves its official result, all or nothing (BAJAAPP-160,
 * docs/evento.md, "Depois do fim").
 *
 *   check()   what the person reads before
 *   finish()  the same check again and, in the transaction that made the
 *             result, the version, the end of the event and the archive's request
 *
 * HOW NOTHING THAT SOMEBODY SAVES IS LEFT OUT. The result is worked out from
 * the event at one instant (FrozenView), while judges go on saving. Then the
 * event's row is taken for writing: whoever is saving holds it for reading
 * (EventLock), so this waits for them, and nobody else can start. Now the
 * event is compared with what it was at the instant (EventDigest). If a row is
 * another one, everything is undone and it starts again.
 */
final class Finishing
{
    /** resultado_oficial.avisos is a TEXT. */
    private const LONGEST_WARNINGS = 65535;

    /** How long a request waits for points and saves to settle. */
    private const WAIT_SECONDS = 10;
    private const MOST_TRIES = 5;

    private const ORIGIN = 'calculado';

    /** @param ?\Closure(): void $beforeTaking for the tests: runs when the result is ready, before the event is taken */
    public function __construct(private readonly ?\Closure $beforeTaking = null)
    {
    }

    /**
     * Waits a moment for what is being saved, and says how the event stands.
     *
     * @throws LockBusy when a lap counting does not let its race be counted
     */
    public function check(string $eventId): Check
    {
        $until = microtime(true) + self::WAIT_SECONDS;
        do {
            [$races, $broken] = $this->settle($eventId, $until);
            $check = FrozenView::of(static fn(): Check => new Check($eventId, $races, $broken));
        } while ($check->isMoving && microtime(true) < $until);
        return $check;
    }

    /**
     * @param string $fingerprint of the Check the person read
     * @param bool $keep the published points, and the scores, stay as they are
     * @param string $reason why; only with $keep
     */
    public function finish(string $eventId, string $user, string $fingerprint, bool $keep, string $reason): Outcome
    {
        if (EventLock::isLocked($eventId)) {
            return self::already($eventId);
        }
        $until = microtime(true) + self::WAIT_SECONDS;
        try {
            $outcome = EventEnding::end($eventId, function () use ($eventId, $user, $fingerprint, $keep, $reason, $until): Outcome {
                for ($try = 1; ; $try++) {
                    try {
                        [$races, $broken] = $this->settle($eventId, $until);
                        return FrozenView::of(fn(): Outcome => $this->now($eventId, $races, $broken, $user, $fingerprint, $keep, $reason));
                    } catch (Throwable $error) {
                        if (!self::isPassing($error)) {
                            throw $error;
                        }
                        if ($try >= self::MOST_TRIES || microtime(true) > $until) {
                            return new Outcome(Outcome::BUSY, 'Ainda estão chegando notas. Nada foi salvo e o evento continua aberto. Tente de novo daqui a pouco.');
                        }
                    }
                }
            });
            // Who did it can only be read after the transaction of the instant.
            return $outcome->result === Outcome::ALREADY ? self::already($eventId) : $outcome;
        } catch (LockBusy) {
            return new Outcome(Outcome::BUSY, self::countIsBusy($eventId));
        } catch (Throwable $error) {
            Logger::error('The event was not ended', ['evento_id' => $eventId, 'error' => $error::class . ': ' . $error->getMessage()]);
            return new Outcome(Outcome::FAILED, 'Não foi possível guardar o resultado. O evento continua aberto e nada mudou. Tente de novo. Se acontecer outra vez, avise a equipe técnica.');
        }
    }

    /**
     * The points of now, in place of the published ones: these provas, and
     * those that read their positions, are worked out again. The event is
     * open, so the public sees the new points at once.
     *
     * @param list<string> $provaIds of the event
     * @param list<string> $counts its lap-counted provas whose scores become what was counted
     */
    public function recalculate(string $eventId, array $provaIds, array $counts): Outcome
    {
        try {
            foreach (Races::provas($eventId) as $prova) {
                if (in_array((string) $prova->getProvaId(), $counts, true)) {
                    $service = ContagemService::forProva($prova);
                    $service->withLock(static fn() => $service->republishAll());
                }
            }
            $graph = EventGraph::load($eventId);
            $first = array_values(array_intersect($graph->recalculationOrder([], $provaIds), $provaIds));
            if ($first !== [] && !Recalculations::runAllAndWait($eventId, $first, $graph->recalculationOrder($first))) {
                return new Outcome(Outcome::BUSY, 'O cálculo está demorando e continua sozinho. Espere um pouco e confira de novo.');
            }
            return new Outcome(Outcome::DONE);
        } catch (LockBusy) {
            return new Outcome(Outcome::BUSY, self::countIsBusy($eventId));
        } catch (Throwable $error) {
            if (EventLocked::in($error) !== null) {
                return self::already($eventId);
            }
            Logger::error('The points were not worked out again', ['evento_id' => $eventId, 'error' => $error::class . ': ' . $error->getMessage()]);
            return new Outcome(Outcome::FAILED, 'Não foi possível calcular os pontos de novo. A fórmula da prova pode estar com erro.');
        }
    }

    /** Opens the event again. The saved result stays, and ending it once more adds another version. */
    public function reopen(string $eventId, string $user, string $reason): Outcome
    {
        return Propel::getWriteConnection('resultados')->transaction(static function () use ($eventId, $user, $reason): Outcome {
            if (!self::take($eventId)) {
                return new Outcome(Outcome::ALREADY, 'Este evento já está aberto.');
            }
            EventoQuery::create()->findPk($eventId)->setFinalizado(false)->save();
            EventEnding::recordReopening($eventId, $user, $reason);
            Queue::forApp()->finalizadoChanged($eventId, true, false, $user, Clock::nowMs());
            return new Outcome(Outcome::DONE);
        });
    }

    /** In the transaction of the instant. @param list<string> $broken as settle() gives it */
    private function now(string $eventId, Races $races, array $broken, string $user, string $fingerprint, bool $keep, string $reason): Outcome
    {
        $digest = EventDigest::ofTheInstant($eventId);
        $check = new Check($eventId, $races, $broken);
        if ($check->isMoving) {
            throw new ChangedMeanwhile();
        }
        if ($check->hasProblems()) {
            return new Outcome(Outcome::REFUSED, null, $check);
        }
        if (!hash_equals($check->fingerprint(), $fingerprint)) {
            return new Outcome(Outcome::CHANGED, 'O evento mudou depois que esta página conferiu. Leia de novo antes de finalizar.', $check);
        }
        $isKept = $check->needsAChoice();
        if ($isKept && !$keep) {
            return new Outcome(Outcome::REFUSED, 'Escolha qual resultado vale.', $check);
        }
        if ($isKept && $reason === '') {
            return new Outcome(Outcome::REFUSED, 'Escreva por que os pontos publicados ficam.', $check);
        }
        $warnings = self::accepted($check);
        if (strlen((string) json_encode($warnings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::LONGEST_WARNINGS) {
            return new Outcome(Outcome::REFUSED, 'As diferenças são tantas que não cabem com o resultado. Use o cálculo de agora, ou avise a equipe técnica.', $check);
        }

        ($this->beforeTaking ?? static fn() => null)();
        if (self::take($eventId)) {
            return new Outcome(Outcome::ALREADY);
        }
        if (EventDigest::ofNow($eventId) !== $digest || !$races->areSettled()) {
            throw new ChangedMeanwhile();
        }
        $nowMs = Clock::nowMs();
        EventoQuery::create()->findPk($eventId)->setFinalizado(true)->save();
        EventEnding::recordEnd($eventId, $user, $isKept ? $reason : null);
        if ($check->hasResults()) {
            OfficialResults::forApp()->add($eventId, VersionKind::Finished, $user, self::ORIGIN, $check->picture->items, $nowMs, $isKept ? $reason : null, $warnings, $check->codeVersion, FormulaEngines::answering());
            Queue::forApp()->finalizadoChanged($eventId, false, true, $user, $nowMs);
        }
        return new Outcome(Outcome::DONE);
    }

    /** @return list<string> what is kept with the version: what the person read, and what the nightly check must not report as new */
    private static function accepted(Check $check): array
    {
        return [
            ...array_map(static fn(Notice $notice): string => $notice->line(), $check->warnings),
            ...array_map(static fn(array $prova): string => 'Ficaram as notas, e não a contagem de voltas. ' . $prova['name'] . ': ' . implode(' ', $prova['lines']), $check->laps),
            ...$check->points->lines(),
            ...KnownDifferences::toWarnings([], $check->points->all),
        ];
    }

    /**
     * Counts the races, and gives the points until $until to be worked out.
     *
     * @return array{Races, list<string>} and the provas whose points can't be: waiting longer does not help
     */
    private function settle(string $eventId, float $until): array
    {
        $races = Races::count($eventId);
        $broken = [];
        while (($pending = array_diff_key(PointsPending::in($eventId), $broken)) !== []) {
            foreach (array_map('strval', array_keys($pending)) as $provaId) {
                try {
                    Recalculations::run($eventId, $provaId, $until);
                } catch (Throwable $error) {
                    $broken[$provaId] = true;
                    error_log("Finalizar $eventId/$provaId: " . $error->getMessage());
                }
            }
            if (microtime(true) > $until) {
                break;
            }
            usleep(100_000); // somebody else may be working one out
        }
        return [$races, array_map('strval', array_keys($broken))];
    }

    /** Takes the event's row until the transaction ends, after whoever is saving. @return bool whether it has ended */
    private static function take(string $eventId): bool
    {
        $statement = Propel::getWriteConnection('resultados')->prepare('SELECT finalizado FROM evento WHERE evento_id = ? FOR UPDATE');
        $statement->execute([$eventId]);
        return (bool) $statement->fetchColumn();
    }

    private static function already(string $eventId): Outcome
    {
        $end = EventEnding::lastEnd($eventId);
        return new Outcome(Outcome::ALREADY, $end === null ? 'Este evento já foi finalizado.'
            : 'Este evento já foi finalizado por ' . $end['username'] . ' em ' . (new \DateTimeImmutable($end['at']))->format('d/m/Y \à\s H:i') . '.');
    }

    private static function countIsBusy(string $eventId): string
    {
        $names = array_map(static fn(Prova $prova): string => (string) $prova->getNome(), Races::provas($eventId));
        return 'A contagem de voltas de ' . Notice::names($names) . ' ainda está gravando. Espere alguns segundos e confira de novo.';
    }

    /** Whether starting again may be enough. Propel wraps what stops a save. */
    private static function isPassing(Throwable $error): bool
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof ChangedMeanwhile || $e instanceof PointsPending) {
                return true;
            }
        }
        return QueueChange::isPassing($error);
    }
}
