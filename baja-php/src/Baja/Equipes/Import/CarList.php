<?php
declare(strict_types=1);

namespace Baja\Equipes\Import;

use Baja\Equipes\Fields;
use Baja\Equipes\Kind;
use Baja\Equipes\Refused;
use Baja\Equipes\SameName;

/**
 * The list of every car and its team, read from a CSV file: UTF-8, separated
 * by commas, with a first line of names. docs/equipes.md explains the columns.
 *
 * This class only looks at the list. What the database says comes in Plan. A
 * list with any problem is refused whole: half a list would create teams that
 * somebody has to undo by hand.
 */
final class CarList
{
    public const COLUMNS = ['evento', 'carro', 'nome_do_carro', 'equipe_chave', 'equipe', 'equipe_curto', 'escola', 'escola_curto', 'sigla', 'campus', 'campus_curto', 'cidade', 'estado', 'pais'];

    /** Each field's column, to name it in a message. */
    private const TEAM = ['name' => 'equipe', 'short_name' => 'equipe_curto'];
    private const SCHOOL = ['name' => 'escola', 'short_name' => 'escola_curto', 'initials' => 'sigla'];
    private const CAMPUS = ['name' => 'campus', 'short_name' => 'campus_curto', 'city' => 'cidade', 'state' => 'estado', 'country' => 'pais'];

    /**
     * @param list<ListLine> $lines
     * @param list<string> $problems when there is any, the list can't be used
     */
    private function __construct(public readonly array $lines, public readonly array $problems)
    {
    }

    public static function read(string $csv): self
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv); // the mark that Excel puts at the start
        if (trim($csv) === '') {
            return new self([], ['The list is empty. Give it on standard input: ... < lista.csv']);
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            return new self([], ['The list is not in UTF-8. Export it again as "CSV UTF-8".']);
        }
        $file = fopen('php://temp', 'r+');
        fwrite($file, $csv);
        rewind($file);
        $header = array_map(trim(...), fgetcsv($file, escape: '') ?: []);
        if ($header !== self::COLUMNS) {
            return new self([], ["The first line must be exactly:\n  " . implode(',', self::COLUMNS) . "\nand it is:\n  " . implode(',', $header)]);
        }
        $lines = $problems = [];
        // A name may hold a line break inside quotes, so this counts records, as a spreadsheet does.
        for ($number = 2; ($cells = fgetcsv($file, escape: '')) !== false; $number++) {
            if ($cells === [null]) {
                continue; // an empty line
            }
            if (count($cells) !== count(self::COLUMNS)) {
                $problems[] = "line $number: has " . count($cells) . ' columns, not ' . count(self::COLUMNS) . '.';
                continue;
            }
            try {
                $lines[] = self::line($number, array_combine(self::COLUMNS, $cells));
            } catch (Refused $problem) {
                foreach ($problem->fields as $column => $message) {
                    $problems[] = "line $number, $column: $message";
                }
            }
        }
        return new self($lines, [...$problems, ...self::contradictions($lines)]);
    }

    /** @param array<string, string> $cells */
    private static function line(int $number, array $cells): ListLine
    {
        $event = trim($cells['evento']);
        $car = trim($cells['carro']);
        $wrong = [];
        if (preg_match('/^[0-9A-Z]{4}$/D', $event) !== 1) {
            $wrong['evento'] = "\"$event\" is not the code of an event, like 26BR.";
        }
        if (preg_match('/^\d{1,6}$/D', $car) !== 1) {
            $wrong['carro'] = "\"$car\" is not a number.";
        }
        $key = trim($cells['equipe_chave']);
        $records = [];
        if ($key !== '') {
            // What the list doesn't have is as in a new record.
            foreach ([
                [Kind::TEAM, self::TEAM, ['campus_id' => 1, 'founded' => null, 'text' => null, 'site' => null, 'social' => [], 'active' => true]],
                [Kind::SCHOOL, self::SCHOOL, ['site' => null, 'active' => true]],
                [Kind::CAMPUS, self::CAMPUS, ['active' => true]],
            ] as [$kind, $columns, $rest]) {
                try {
                    $records[] = Fields::check($kind, array_map(static fn(string $column): string => $cells[$column], $columns) + $rest);
                } catch (Refused $problem) {
                    foreach ($problem->fields as $field => $message) {
                        $wrong[$columns[$field]] = $message;
                    }
                }
            }
        }
        if ($wrong !== []) {
            throw Refused::invalid($wrong);
        }
        if ($key === '') {
            return new ListLine($number, $event, (int) $car, trim($cells['nome_do_carro']), '');
        }
        [$team, $school, $campus] = $records;
        unset($team['campus_id']); // only there to pass the check
        return new ListLine($number, $event, (int) $car, trim($cells['nome_do_carro']), $key, $team, $school, $campus);
    }

    /**
     * Lines that can't all be true.
     *
     * @param list<ListLine> $lines
     * @return list<string>
     */
    private static function contradictions(array $lines): array
    {
        $problems = [];
        /** @var array<string, array{ListLine, mixed}> $first what each thing was the first time, and where */
        $first = [];
        $same = static function (string $what, string $id, mixed $value, ListLine $line, string $problem) use (&$first, &$problems): void {
            $first[$what . $id] ??= [$line, $value];
            [$before, $was] = $first[$what . $id];
            if ($was !== $value) {
                $problems[] = "lines {$before->number} and {$line->number}: $problem";
            }
        };
        foreach ($lines as $line) {
            $carBefore = $first['car ' . $line->carId()][0] ?? null;
            $first['car ' . $line->carId()] ??= [$line, null];
            if ($carBefore !== null) {
                $problems[] = "lines {$carBefore->number} and {$line->number}: " . ($carBefore->key === $line->key
                    ? "the car {$line->carId()} is there twice."
                    : "the car {$line->carId()} has two teams, \"{$carBefore->key}\" and \"{$line->key}\".");
            }
            if ($line->key === '') {
                continue;
            }
            $school = SameName::key($line->school['name']);
            $campus = self::campusKey($line);
            $same('team ', $line->key, [$line->team, $school, $campus], $line, "the team \"{$line->key}\" has two names, schools or campuses.");
            $same('school ', $school, $line->school, $line, "\"{$line->school['name']}\" is written in two ways, or has two short names or initials.");
            $same('campus ', $campus, $line->campus, $line, "the campus \"{$line->campus['name']}\" of \"{$line->school['name']}\" is written in two ways, or has two cities.");
        }
        return $problems;
    }

    /** Equal for two lines of the same campus of the same school. */
    public static function campusKey(ListLine $line): string
    {
        return SameName::key($line->school['name']) . '|' . SameName::key($line->campus['name']);
    }
}
