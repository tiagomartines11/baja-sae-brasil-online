<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Contagem\Review\ManualScoreFields;
use Baja\Evento\EventLock;
use Baja\Juiz\EntryValidator;
use Baja\Model\EventoQuery;
use Baja\Model\JSON\Field;
use Baja\Model\Prova;
use Baja\Url;
use Propel\Runtime\Propel;

/**
 * Everything the app's score screens show of one prova: its fields and their
 * rules, the cars that are present and what is stored for each
 * (BAJAAPP-136). One call loads it all, so any car opens without signal.
 *
 * Values go out as text, as the old form shows them: 10.0 is "10".
 */
final class ScoreSheet
{
    public const NORMAL = 'normal';
    public const ROLLING = 'rolling';
    public const LAPS = 'laps';

    /**
     * What kind of form the prova has; null when the app has none for it: a
     * tournament, or nothing to type.
     */
    public static function kind(Prova $prova): ?string
    {
        if ($prova->getType() === 'tournament' || self::typedFields($prova) === []) {
            return null;
        }
        return match (true) {
            ManualScoreFields::isLapsProva($prova) => self::LAPS,
            $prova->isRolling() => self::ROLLING,
            default => self::NORMAL,
        };
    }

    /** @return array<string, mixed> as in the contract, docs/app-api.yaml, schema ScoreSheet */
    public static function of(Prova $prova): array
    {
        $eventId = (string) $prova->getEventoId();
        $provaId = (string) $prova->getProvaId();
        $kind = self::kind($prova);
        $fields = $prova->getParamsInputs();
        $counted = ManualScoreFields::engineOwnedFields($prova);

        $cars = [];
        foreach (self::rows($eventId, $provaId, null) as $row) {
            $cars[] = ['number' => (int) $row['equipe_id'], 'team' => (string) $row['equipe'], 'school' => (string) $row['escola']]
                + self::stored($kind, $fields, $row);
        }
        $page = $kind === self::ROLLING ? 'rolling_entry.php' : 'dashboard.php';
        $sheet = [
            'name' => (string) $prova->getNome(),
            'old_page_url' => Url::subdomain('juiz', "/$eventId/$page?p=" . rawurlencode($provaId)),
            'form' => ScoreSaver::fieldsMark($fields),
            // Nothing can be saved then. In the state too: an open screen finds out by itself.
            'finished' => EventLock::isLocked($eventId),
            'test' => (bool) EventoQuery::create()->findPk($eventId)?->isTeste(),
        ] + self::form($prova, $counted) + ['cars' => $cars];
        // What the app sends back to ask "did anything change?".
        return ['state' => substr(hash('sha256', serialize($sheet)), 0, 16)] + $sheet;
    }

    /**
     * The form and its rules, as the app's scoreForm.ts reads them.
     *
     * @param list<string> $counted the fields the lap counting writes
     * @return array{kind: string, fields: list<array<string, mixed>>, passes: list<string>}
     */
    public static function form(Prova $prova, array $counted): array
    {
        $fields = $prova->getParamsInputs();
        $kind = ManualScoreFields::isLapsProva($prova) ? self::LAPS : ($prova->isRolling() ? self::ROLLING : self::NORMAL);
        return [
            'kind' => $kind,
            'fields' => array_map(static fn(Field $field): array => self::field($field, in_array($field->getCode(), $counted, true)), $fields),
            'passes' => $kind === self::ROLLING ? ['1', '2'] : EntryValidator::entryPasses($fields),
        ];
    }

    /** One car's part of the sheet, as it is stored now. @return array<string, mixed> schema StoredScore */
    public static function car(Prova $prova, int $car): array
    {
        $row = self::rows((string) $prova->getEventoId(), (string) $prova->getProvaId(), $car)[0] ?? ['dados' => null, 'versao' => 0];
        return self::stored(self::kind($prova), $prova->getParamsInputs(), $row);
    }

    /** A stored value as text; null when there is none. */
    public static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /** @return Field[] the fields people type */
    private static function typedFields(Prova $prova): array
    {
        $fields = $prova->getParamsInputs();
        $counted = $fields === [] ? [] : ManualScoreFields::engineOwnedFields($prova);
        return array_filter($fields, static fn(Field $field): bool => !in_array($field->getCode(), $counted, true));
    }

    /**
     * The cars that are present, as the old list (juiz/dashboard.php) has
     * them; or one car, present or not. The version as ScoreRows::read()
     * gives it.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(string $eventId, string $provaId, ?int $car): array
    {
        $statement = Propel::getWriteConnection('resultados')->prepare(
            'SELECT e.equipe_id, e.equipe, e.escola, i.dados, IF(COALESCE(i.versao, 0) > 0, i.versao, COALESCE(a.versao, 0)) AS versao
               FROM equipe e
               LEFT JOIN input i ON i.evento_id = e.evento_id AND i.equipe_id = e.equipe_id AND i.prova_id = ?
               LEFT JOIN nota_apagada a ON a.evento_id = e.evento_id AND a.equipe_id = e.equipe_id AND a.prova_id = ?
              WHERE e.evento_id = ? AND ' . ($car === null ? 'e.presente = 1' : 'e.equipe_id = ?') . ' ORDER BY e.equipe_id'
        );
        $statement->execute([$provaId, $provaId, $eventId, ...($car === null ? [] : [$car])]);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * A row of `input` as the form shows it.
     *
     * @param Field[] $fields
     * @param array{dados: ?string, versao: int|string} $row
     * @return array<string, mixed>
     */
    public static function stored(?string $kind, array $fields, array $row): array
    {
        $values = (array) json_decode((string) ($row['dados'] ?? ''), true);
        $entries = [];
        if ($kind === self::ROLLING) {
            foreach (RollingEntries::of($values) as $id => $entry) {
                $time = $entry[RollingEntries::TIME] ?? null;
                $entries[] = [
                    'id' => $id,
                    'at' => is_numeric($time) ? date('Y-m-d H:i:s', (int) $time) : null,
                    'values' => self::values($fields, $entry),
                ];
            }
            $values = [];
        }
        return ['version' => (int) $row['versao'], 'exists' => $row['dados'] !== null, 'values' => self::values($fields, $values), 'entries' => $entries];
    }

    /** Only the prova's fields, and only those with a value. @param Field[] $fields */
    private static function values(array $fields, array $stored): object
    {
        $values = [];
        foreach ($fields as $field) {
            $text = self::text($stored[$field->getCode()] ?? null);
            if ($text !== null) {
                $values[(string) $field->getCode()] = $text;
            }
        }
        return (object) $values;
    }

    /** @return array<string, mixed> schema ScoreField */
    private static function field(Field $field, bool $counted): array
    {
        $type = in_array($field->getType(), ['enum', 'enum-assoc', 'time'], true) ? $field->getType() : 'number';
        $options = [];
        foreach (str_starts_with($type, 'enum') ? (array) $field->getOptions() : [] as $option) {
            [$label, $value] = $type === 'enum-assoc' ? [((array) $option)[0] ?? '', ((array) $option)[1] ?? ''] : [$option, $option];
            $options[] = ['label' => (string) $label, 'value' => (string) $value];
        }
        $repetition = $field->getRepetition();
        return [
            'code' => (string) $field->getCode(),
            'name' => (string) $field->getName(),
            'type' => $type === 'enum-assoc' ? 'enum' : $type,
            'options' => $options,
            'multiple' => $type === 'enum' && (bool) $field->getMultiple(),
            'negative' => (bool) $field->getNegative(),
            'precision' => (int) ($field->getPrecision() ?? 0),
            'pass' => (string) $field->getPass(),
            'xor' => $field->hasActiveXor() ? (string) $field->getXor() : null,
            'counted' => $counted,
            'repetition' => $repetition === null ? null
                : ['group' => $repetition->group, 'number' => $repetition->number, 'total' => $repetition->total, 'title' => $repetition->title()],
        ];
    }
}
