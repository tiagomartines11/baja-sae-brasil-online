<?php
declare(strict_types=1);

namespace Baja\Equipes\Import;

use Baja\Equipes\CarLinks;
use Baja\Equipes\Change;
use Baja\Equipes\History;
use Baja\Equipes\Kind;
use Baja\Equipes\Records;

/** Does what a Plan says, all of it or nothing, and tells what it did. */
final class Importer
{
    /** Whose name the history shows. */
    public const USER = 'importação do CSV';

    private const MOST_LISTED = 40;

    /**
     * @return array{0: bool, 1: string} whether the list could be used, and the text for the person
     */
    public static function run(string $csv, bool $apply): array
    {
        $list = CarList::read($csv);
        $plan = $apply
            ? Change::run(static function () use ($list): Plan {
                $plan = Plan::make($list, Registry::read(toChange: true));
                if ($plan->problems === []) {
                    self::write($plan);
                }
                return $plan;
            })
            : Plan::make($list, Registry::read(toChange: false));
        return [$plan->problems === [], self::text($plan, count($list->lines), $apply)];
    }

    private static function write(Plan $plan): void
    {
        $ids = []; // the list's key of each new record => its id
        $create = static function (Kind $kind, array $fields): int {
            $id = Records::insert($kind, $fields);
            History::add($kind, $id, $kind === Kind::TEAM ? $id : null, History::IMPORTED, self::USER, null, $fields);
            return $id;
        };
        foreach ($plan->newSchools as $key => $fields) {
            $ids["school $key"] = $create(Kind::SCHOOL, $fields);
        }
        foreach ($plan->newCampuses as $key => ['school' => $school, 'fields' => $fields]) {
            $ids["campus $key"] = $create(Kind::CAMPUS, ['school_id' => is_int($school) ? $school : $ids["school $school"]] + $fields);
        }
        foreach ($plan->newTeams as $key => ['program' => $program, 'campus' => $campus, 'fields' => $fields]) {
            $ids["team $key"] = $create(Kind::TEAM, ['program' => $program, 'campus_id' => is_int($campus) ? $campus : $ids["campus $campus"]] + $fields);
        }
        foreach ($plan->links as ['team' => $team, 'name' => $name, 'cars' => $cars]) {
            $id = is_int($team) ? $team : $ids["team $team"];
            foreach ($cars as $line) {
                $linked = Records::rowsChanged(
                    'UPDATE equipe SET equipe_permanente_id = ? WHERE evento_id = ? AND equipe_id = ? AND equipe_permanente_id IS NULL',
                    [$id, $line->event, $line->car]
                );
                if ($linked !== 1) {
                    throw new \RuntimeException("The car {$line->carId()} changed during the import. Nothing was written: run it again.");
                }
                History::add(Kind::CAR, $line->carId(), $id, History::IMPORTED, self::USER, null, CarLinks::line($line->carName, $id, $name));
            }
        }
    }

    private static function text(Plan $plan, int $lines, bool $apply): string
    {
        if ($plan->problems !== []) {
            return self::section('The list has problems, and nothing was written. Correct them and run it again.', $plan->problems, all: true);
        }
        $text = $apply ? "Importing.\n" : "Trial: nothing is written. Use --apply to import.\n";

        $create = [];
        foreach ($plan->newSchools as $school) {
            $create[] = 'school  "' . $school['name'] . '"' . ($school['initials'] === null ? '' : " ({$school['initials']})");
        }
        foreach ($plan->newCampuses as ['fields' => $campus]) {
            $create[] = 'campus  "' . $campus['name'] . '", ' . implode(', ', array_filter([$campus['city'], $campus['state'], $campus['country']]));
        }
        foreach ($plan->newTeams as $key => $team) {
            $create[] = "team    \"{$team['fields']['name']}\" of {$team['program']}, key \"$key\"";
        }
        $links = array_map(static fn(array $link): string => "\"{$link['name']}\": " . implode(', ', array_map(static fn(ListLine $line): string => $line->carId(), $link['cars'])), array_values($plan->links));
        $text .= self::section($apply ? 'Created' : 'To create', $create, all: true);
        $text .= self::section($apply ? 'Linked, by team' : 'To link, by team', $links, all: true);

        $text .= self::section('Left alone', $plan->leftAlone, all: true);
        $text .= self::section('Different in the database, which stays as it is', $plan->keptDifferent, all: true);
        $text .= self::section('Look alike: the same thing typed twice?', $plan->lookAlike, all: true);
        if ($plan->missingEvents !== []) {
            ksort($plan->missingEvents);
            $text .= "\nThe database doesn't have " . self::count(count($plan->missingEvents), 'event') . ' of the list, with ' . self::count(array_sum($plan->missingEvents), 'car')
                . ":\n  " . wordwrap(implode(' ', array_keys($plan->missingEvents)), 75, "\n  ") . "\n";
        }
        $text .= self::section('Cars of the list that the database doesn\'t have', $plan->missingCars);
        $text .= self::section('Teams not created, because no car of theirs could be linked', $plan->withoutCars);
        $text .= self::section('Cars without a team that the list doesn\'t have', array_map(
            static fn(string $event, array $cars): string => "$event: " . (count($cars) > 10 ? count($cars) . ' cars' : implode(', ', array_map(static fn(string $id): string => explode('/', $id)[1], $cars))),
            array_keys($plan->notInList),
            $plan->notInList
        ));

        $made = [
            self::count(count($plan->newSchools), 'school'), self::count(count($plan->newCampuses), 'campus', 'campuses'),
            self::count(count($plan->newTeams), 'team'), self::count($plan->linksToMake(), 'link'),
        ];
        return $text . "\n" . self::count($lines, 'line') . ' read: ' . self::count($plan->alreadyLinked, 'car') . ' already linked, '
            . self::count($plan->testCars, 'test car') . " without a team.\n"
            . ($plan->changesNothing() ? "Nothing to change.\n" : ($apply ? 'Written: ' : 'Would write: ') . implode(', ', $made) . ".\n");
    }

    /** @param list<string> $items */
    private static function section(string $title, array $items, bool $all = false): string
    {
        if ($items === []) {
            return '';
        }
        $shown = $all ? $items : array_slice($items, 0, self::MOST_LISTED);
        $more = count($items) - count($shown);
        return "\n$title\n  " . implode("\n  ", $shown) . "\n" . ($more > 0 ? "  and $more more\n" : '');
    }

    private static function count(int $number, string $one, ?string $many = null): string
    {
        return "$number " . ($number === 1 ? $one : $many ?? $one . 's');
    }
}
