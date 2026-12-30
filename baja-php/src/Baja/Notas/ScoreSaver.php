<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Contagem\Review\ManualScoreFields;
use Baja\Contagem\Service\LockBusy;
use Baja\Evento\EventLock;
use Baja\Evento\EventLocked;
use Baja\Juiz\EntryValidator;
use Baja\Model\EquipeQuery;
use Baja\Model\JSON\Field;
use Baja\Model\Prova;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Saving and clearing one car's score (BAJAAPP-136, docs/notas.md). The
 * judge pages call it, and so will the new app: the rules are only here.
 *
 *   1. A value the form does not allow is refused (EntryValidator).
 *   2. If anybody saved the car since this judge opened it, the save is
 *      refused, also when the fields are different: nothing is merged.
 *   3. The values are stored, with a line in the log.
 *   4. The points are asked for (Recalculations), and with them the team's
 *      notification, unless a "sensitive" field changed.
 *
 * All of that is ONE transaction: it happens whole or not at all. The caller
 * answers the judge and then calls Recalculations::afterAnswer().
 *
 * In a lap counting prova the same row also holds VOLTAS, LAST and BEST,
 * which the count writes many times a minute. There the save is made holding
 * the count's lock, and only the typed fields change.
 */
final class ScoreSaver
{
    /** The form field that carries the version the score was opened with. */
    public const VERSION_FIELD = '_versao';

    private readonly string $eventId;
    private readonly string $provaId;

    /**
     * @param string|null $sendId the app's id of this save: arriving twice, it counts once (SentSaves)
     * @param string|null $openedFields fieldsMark() of the form the values were typed in. A save that
     *                    waited on a phone may be older than the prova's configuration; it is then
     *                    refused, and the judge decides. Null: not checked, as on the old pages
     */
    public function __construct(
        private readonly Prova $prova,
        private readonly string $user,
        private readonly ?string $sendId = null,
        private readonly ?string $openedFields = null,
    ) {
        $this->eventId = (string) $prova->getEventoId();
        $this->provaId = (string) $prova->getProvaId();
    }

    /**
     * The version a form was opened with; null for a form that carries none
     * (it was opened before versions existed), which saves without a check.
     *
     * @param array<string|int, mixed> $post
     */
    public static function openedVersion(array $post): ?int
    {
        $sent = $post[self::VERSION_FIELD] ?? null;
        return is_string($sent) && preg_match('/^\d{1,9}$/', $sent) ? (int) $sent : null;
    }

    /**
     * Changes whenever anything about the form does: a field added or taken
     * out, renamed, or with other limits or options.
     *
     * @param Field[] $fields Prova::getParamsInputs()
     */
    public static function fieldsMark(array $fields): string
    {
        return substr(hash('sha256', serialize($fields)), 0, 16);
    }

    /**
     * @param array<string|int, mixed> $post what the form sent, as it arrived
     */
    public function save(int $car, array $post, ?int $openedVersion = null): SaveOutcome
    {
        return $this->attempt(false, $car, $post, function () use ($car, $post, $openedVersion): array {
            $fields = $this->currentFields();
            if ($this->formChanged($fields)) {
                return [SaveOutcome::formChanged(), []];
            }
            $engineOwned = ManualScoreFields::engineOwnedFields($this->prova);
            $errors = EntryValidator::forEntry($fields, $engineOwned)->errors($post);
            if ($errors !== []) {
                return [SaveOutcome::invalid($errors), []];
            }
            $typed = self::values($fields, $post, $engineOwned);
            $read = ScoreRows::read($this->eventId, $this->provaId, $car, true);

            // Also what a second click on Salvar gives, or sending again a
            // save whose answer was lost: there is nothing to overwrite, so
            // it is not a conflict. And it is not a save: were it counted as
            // one, another judge would be refused with nothing to show.
            if (self::differences($typed, $read->values) === []) {
                return [SaveOutcome::unchanged($read->version), []];
            }
            if ($openedVersion !== null && $openedVersion !== $read->version) {
                return [$this->refuse($read, $typed, false), []];
            }

            // What the log holds and what decides the notification, compared
            // as it always was: 10 stored and 10.0 typed count as different
            // (JudgeSavesTest::testAWholeNumberCountsAsChanged...).
            $changed = array_filter($typed, fn($value, $code) => $value !== ($read->values[$code] ?? null), ARRAY_FILTER_USE_BOTH);
            ScoreRows::write($read, self::after($this->prova, $read->values, $typed));
            ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, $changed);
            Recalculations::request($this->eventId, $this->provaId, self::anySensitive($fields, $changed) ? null : $car);
            return [SaveOutcome::saved($read->version + 1), $changed];
        });
    }

    /**
     * A rolling prova: adds an entry to the car's list. Adding never
     * conflicts, however many judges add at the same time: the car's row is
     * locked while its list is read and written.
     *
     * @param string $team the car as chosen in the form's list; '' when none was
     */
    public function addEntry(string $team, array $post): SaveOutcome
    {
        return $this->attempt(false, ctype_digit($team) ? (int) $team : null, $post, function () use ($team, $post): array {
            $fields = $this->currentFields();
            if ($this->formChanged($fields)) {
                return [SaveOutcome::formChanged(), []];
            }
            $errors = EntryValidator::forRolling($fields)->errors($post);
            $equipe = $team === '' ? null : EquipeQuery::create()->filterByEventoId($this->eventId)->findOneByEquipeId($team);
            if (!$equipe?->getPresente()) {
                $errors = ['team' => $team === '' ? 'Escolha a equipe.' : 'A equipe #' . $team . ' não está na lista de equipes presentes. Recarregue a página.'] + $errors;
            }
            if ($errors !== []) {
                return [SaveOutcome::invalid($errors), []];
            }
            $car = (int) $equipe->getEquipeId();
            $entry = [...self::values($fields, $post, []), RollingEntries::TIME => time()];
            $read = ScoreRows::read($this->eventId, $this->provaId, $car, true);
            $values = RollingEntries::add($read->values, $entry);
            ScoreRows::write($read, $values);
            ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, $values['entries'][array_key_last($values['entries'])]);
            Recalculations::request($this->eventId, $this->provaId);
            return [SaveOutcome::saved($read->version + 1), []];
        });
    }

    /**
     * A rolling prova: corrects one entry of the car's list. It keeps its
     * place, its time, and any value the form does not have.
     *
     * Unlike adding, this can conflict: it says what the entry becomes, and
     * the person decided that looking at the list of $openedVersion.
     *
     * @param string $entryId as RollingEntries::of() named it
     */
    public function correctEntry(int $car, string $entryId, array $post, int $openedVersion): SaveOutcome
    {
        return $this->attempt(false, $car, $post, function () use ($car, $entryId, $post, $openedVersion): array {
            $fields = $this->currentFields();
            if ($this->formChanged($fields)) {
                return [SaveOutcome::formChanged(), []];
            }
            $errors = EntryValidator::forRolling($fields)->errors($post);
            if ($errors !== []) {
                return [SaveOutcome::invalid($errors), []];
            }
            $typed = self::values($fields, $post, []);
            $read = ScoreRows::read($this->eventId, $this->provaId, $car, true);
            $before = RollingEntries::of($read->values)[$entryId] ?? null;
            if ($before !== null && self::differences($typed, $before) === []) {
                return [SaveOutcome::unchanged($read->version), []];
            }
            if ($before === null || $openedVersion !== $read->version) {
                return [$this->refuse($read, $typed, false, $entryId), []];
            }
            $after = array_merge($before, $typed);
            ScoreRows::write($read, RollingEntries::replace($read->values, $entryId, $after));
            ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, ['CORRIGIDO' => 'lançamento', 'antes' => $before, 'depois' => $after]);
            Recalculations::request($this->eventId, $this->provaId);
            return [SaveOutcome::saved($read->version + 1), []];
        });
    }

    /**
     * A rolling prova: removes one entry of the car's list. With the last
     * one, the car is again as if it had never had any.
     */
    public function removeEntry(int $car, string $entryId, int $openedVersion): SaveOutcome
    {
        return $this->attempt(true, $car, [], function () use ($car, $entryId, $openedVersion): array {
            $read = ScoreRows::read($this->eventId, $this->provaId, $car, true);
            $entry = RollingEntries::of($read->values)[$entryId] ?? null;
            if ($entry === null || $openedVersion !== $read->version) {
                return [$this->refuse($read, [], true, $entryId), []];
            }
            $left = RollingEntries::remove($read->values, $entryId);
            $left === [] ? ScoreRows::delete($read) : ScoreRows::write($read, $left);
            ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, ['REMOVIDO' => 'lançamento', 'antes' => $entry]);
            Recalculations::request($this->eventId, $this->provaId);
            return [SaveOutcome::saved($read->version + 1), []];
        });
    }

    /**
     * "Deletar Nota": removes the car's score. In a lap counting prova,
     * "Limpar campos manuais": empties the typed fields, and the row stays
     * with its laps.
     *
     * @param array<string|int, mixed> $post what was in the form, shown again if this is refused
     */
    public function clear(int $car, array $post = [], ?int $openedVersion = null): SaveOutcome
    {
        return $this->attempt(true, $car, $post, function () use ($car, $post, $openedVersion): array {
            $fields = $this->currentFields();
            $isLaps = ManualScoreFields::isLapsProva($this->prova);
            // The laps are never emptied here, whoever publishes them.
            $typedFields = self::values($fields, $post, $isLaps ? ManualScoreFields::LAP_FIELDS : []);
            $read = ScoreRows::read($this->eventId, $this->provaId, $car, true);
            if (!$read->exists) {
                return [SaveOutcome::unchanged($read->version), []];
            }
            if ($openedVersion !== null && $openedVersion !== $read->version) {
                return [$this->refuse($read, $typedFields, true), []];
            }
            if ($isLaps) {
                $empty = array_fill_keys(array_keys($typedFields), null);
                $changed = self::differences($empty, $read->values);
                if ($changed === []) {
                    return [SaveOutcome::unchanged($read->version), []];
                }
                ScoreRows::write($read, array_merge($read->values, $empty));
                ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, ['DELETED' => 'campos manuais']);
                Recalculations::request($this->eventId, $this->provaId);
                return [SaveOutcome::saved($read->version + 1), $changed];
            }
            ScoreRows::delete($read);
            ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, ['DELETED' => '---']);
            // The other cars' points are relative to the best one, which may
            // have been this one.
            Recalculations::request($this->eventId, $this->provaId);
            return [SaveOutcome::saved($read->version + 1), []];
        });
    }

    /**
     * Runs one save, in one transaction, and in a lap counting prova under
     * the count's lock.
     *
     * @param callable(): array{SaveOutcome, array<string, mixed>} $step the outcome and the fields that changed
     */
    private function attempt(bool $clearing, ?int $car, array $post, callable $step): SaveOutcome
    {
        $save = fn(): array => ScoreRows::step(function () use ($step, $car): array {
            $answered = $this->sendId === null || $car === null ? null
                : SentSaves::answered($this->sendId, $this->user, $this->eventId, $this->provaId, $car);
            if ($answered !== null) {
                return [$answered, []];  // stored before the event ended: the phone may forget it
            }
            // First of all, so that even "nothing to change" is said only of an event still open.
            EventLock::hold($this->eventId);
            $result = $step();
            if ($this->sendId === null || $car === null) {
                return $result;
            }
            if (!$result[0]->wasRefused()) {
                SentSaves::remember($this->sendId, $this->user, $this->eventId, $this->provaId, $car, $result[0]);
            }
            return $result;
        });
        try {
            return ManualScoreFields::isLapsProva($this->prova)
                ? ManualScoreFields::underCountLock($this->prova, $save)
                : $save()[0];
        } catch (EventLocked) {
            $this->logNotSaved($clearing, $car, $post, 'o evento terminou');
            return SaveOutcome::eventEnded($clearing);
        } catch (LockBusy) {
            $this->logNotSaved($clearing, $car, $post, 'a contagem de voltas estava ocupada, e a tela desistiu de esperar');
            return SaveOutcome::busy($clearing);
        } catch (Throwable $error) {
            error_log("Notas\ScoreSaver: $this->eventId/$this->provaId: " . $error->getMessage());
            $this->logNotSaved($clearing, $car, $post, 'erro no servidor');
            return SaveOutcome::failed($clearing);
        }
    }

    /** What the judge typed goes to the log also when it could not even be compared with what is stored. */
    private function logNotSaved(bool $clearing, ?int $car, array $post, string $why): void
    {
        try {
            $typed = self::values($this->prova->getParamsInputs(), $post, []);
            ScoreLog::write($this->user, $this->eventId, $this->provaId, $car, [
                ScoreLog::REFUSED => ($clearing ? 'apagar: ' : '') . $why,
                'digitado' => (object) array_filter($typed, fn($value) => $value !== null),
            ]);
        } catch (Throwable $error) {
            error_log("Notas\ScoreSaver: $this->eventId/$this->provaId: " . $error->getMessage());  // the database itself is down
        }
    }

    /** @param Field[] $now */
    private function formChanged(array $now): bool
    {
        return $this->openedFields !== null && $this->openedFields !== self::fieldsMark($now);
    }

    /**
     * The prova's fields as configured at this instant. The configuration
     * cannot change until the transaction is over, so what is stored obeys
     * the one it was checked against.
     *
     * @return Field[]
     */
    private function currentFields(): array
    {
        $statement = Propel::getWriteConnection('resultados')->prepare('SELECT 1 FROM prova WHERE evento_id = ? AND prova_id = ? FOR SHARE');
        $statement->execute([$this->eventId, $this->provaId]);
        $statement->closeCursor();
        $this->prova->reload();
        return $this->prova->getParamsInputs();
    }

    /**
     * Writes both values to the log: the stored ones and the ones that were refused.
     *
     * @param string|null $entryId in a rolling prova, the entry the person was changing
     */
    private function refuse(ScoreRow $stored, array $typed, bool $clearing, ?string $entryId = null): SaveOutcome
    {
        $values = $stored->values;
        $exists = $stored->exists;
        $entry = null;
        if ($entryId !== null) {
            $entry = RollingEntries::find($stored->values, $entryId);
            $values = $entry === null ? [] : RollingEntries::of($stored->values)[$entry];
            $exists = $entry !== null;
        }
        $fields = [];
        foreach (array_keys(self::differences($typed, $values)) as $code) {
            $fields[$code] = ['typed' => $typed[$code], 'stored' => $values[$code] ?? null];
        }
        [$by, $at] = $this->lastSave($stored->car);
        ScoreLog::write($this->user, $this->eventId, $this->provaId, $stored->car, [
            ScoreLog::REFUSED => ($clearing ? 'apagar: ' : '') . 'outra pessoa mudou esta nota depois que a tela foi aberta',
            'digitado' => (object) array_map(fn(array $field) => $field['typed'], $fields),
            'gravado' => $exists ? (object) array_map(fn(array $field) => $field['stored'], $fields) : null,
        ]);
        return SaveOutcome::conflict(new Conflict($stored->version, !$exists, $fields, $by, $at, $entry), $clearing);
    }

    /**
     * Who saved the car last, and when: the newest line about it in the log
     * that is not a refused save. Every save writes one in its own
     * transaction, so it is there.
     *
     * @return array{?string, ?string}
     */
    private function lastSave(int $car): array
    {
        $statement = Propel::getWriteConnection('resultados')->prepare(
            'SELECT user, data, dados FROM log WHERE pagina = ? AND equipe = ? ORDER BY id DESC LIMIT 50'
        );
        $statement->execute([$this->eventId . '_' . $this->provaId, $car]);
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$user, $at, $data]) {
            if (!array_key_exists(ScoreLog::REFUSED, (array) json_decode((string) $data, true))) {
                return [(string) $user, (string) $at];
            }
        }
        return [null, null];
    }

    /**
     * What a car's row holds after a form is saved over it: only the form's
     * values, so a field the prova no longer has goes. In a lap counting
     * prova, the rest of the row stays.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $typed values()
     * @return array<string, mixed>
     */
    public static function after(Prova $prova, array $stored, array $typed): array
    {
        return ManualScoreFields::isLapsProva($prova) ? array_merge($stored, $typed) : $typed;
    }

    /**
     * The posted form as it is stored: numbers as numbers, lists joined with
     * commas, an empty or missing field as null.
     *
     * @param Field[] $fields
     * @param string[] $leaveOut
     * @return array<string, mixed>
     */
    public static function values(array $fields, array $post, array $leaveOut): array
    {
        $values = [];
        foreach ($fields as $field) {
            $code = (string) $field->getCode();
            if (in_array($code, $leaveOut, true)) {
                continue;
            }
            $value = $post[$code] ?? null;
            if (is_array($value)) {
                $value = implode(',', array_filter($value, 'is_scalar'));
            } elseif ($value === '') {
                $value = null;
            }
            $values[$code] = $value !== null && $field->getType() === 'number' ? (float) $value : $value;
        }
        return $values;
    }

    /**
     * The values that really differ from the stored ones. 10 and 10.0 are
     * the same; so are a missing field and an empty one.
     *
     * @return array<string, mixed>
     */
    private static function differences(array $values, array $stored): array
    {
        return array_filter($values, function ($value, $code) use ($stored): bool {
            $other = $stored[$code] ?? null;
            $bothNumbers = (is_int($value) || is_float($value)) && (is_int($other) || is_float($other));
            return $bothNumbers ? (float) $value !== (float) $other : $value !== $other;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** @param Field[] $fields */
    private static function anySensitive(array $fields, array $changed): bool
    {
        foreach ($fields as $field) {
            if ($field->getSensitive() && array_key_exists((string) $field->getCode(), $changed)) {
                return true;
            }
        }
        return false;
    }
}
