<?php
declare(strict_types=1);

namespace Baja\Equipes\Import;

use Baja\Equipes\History;
use Baja\Equipes\SameName;

/**
 * What an import would do: which schools, campuses and teams to create, and
 * which cars to link. It is worked out from the list and from what the database
 * has, and writes nothing, so a trial and a real run say the same thing.
 *
 * TWO RULES. The import only adds: it never renames, moves or unlinks. And what
 * a person did on the screens wins over the list: such a car is left alone and
 * pointed out.
 *
 * WHICH TEAM IS "equipe_chave"? The database doesn't store that key. In this
 * order, the team that:
 *   1. an import gave to these cars before (the history says it);
 *   2. these cars are linked to now;
 *   3. has the same name, in the same campus and program;
 * and otherwise it is a new team. Because of 1, a team renamed on the screens
 * is still found, and a second run creates nothing.
 */
final class Plan
{
    /** @var list<string> when there is any, nothing may be written */
    public array $problems = [];

    // What to create. A new record has its key of the list in place of an id.
    /** @var array<string, array<string, mixed>> */
    public array $newSchools = [];
    /** @var array<string, array{school: int|string, fields: array<string, mixed>}> */
    public array $newCampuses = [];
    /** @var array<string, array{program: string, campus: int|string, fields: array<string, mixed>}> */
    public array $newTeams = [];
    /** @var array<string, array{team: int|string, name: string, cars: list<ListLine>}> key of the list => its team, and the cars to link to it */
    public array $links = [];

    // What to tell the person.
    /** @var list<string> cars not touched, and why */
    public array $leftAlone = [];
    /** @var list<string> */
    public array $keptDifferent = [];
    /** @var list<string> */
    public array $lookAlike = [];
    /** @var array<string, int> events of the list that the database doesn't have => how many cars */
    public array $missingEvents = [];
    /** @var list<string> cars of the list that the database doesn't have, in events that it has */
    public array $missingCars = [];
    /** @var array<string, list<string>> event => its cars without a team that the list doesn't have */
    public array $notInList = [];
    public int $testCars = 0;
    public int $alreadyLinked = 0;
    /** @var list<string> keys of teams that would have no car, so were not created */
    public array $withoutCars = [];

    /** @var array<string, array<int, true>> school or campus of the list => the ones its teams are in, in the database */
    private array $placesOfTeams = [];

    private function __construct(private readonly Registry $registry)
    {
    }

    public static function make(CarList $list, Registry $registry): self
    {
        $plan = new self($registry);
        $plan->problems = $list->problems;
        if ($plan->problems !== []) {
            return $plan;
        }
        /** @var array<string, non-empty-list<ListLine>> $teams key => its cars */
        $teams = [];
        foreach ($list->lines as $line) {
            if ($line->key === '') {
                $plan->testCars++;
            } else {
                $teams[$line->key][] = $line;
            }
        }
        $found = [];
        foreach ($teams as $key => $cars) {
            $found[$key] = $plan->teamOfCars((string) $key, $cars);
        }
        $names = [];
        foreach ($teams as $key => $cars) {
            $program = $plan->programOf((string) $key, $cars);
            if ($program !== null) {
                // Two keys for one team would make the second one's name clash with the first's.
                $name = "$program|" . CarList::campusKey($cars[0]) . '|' . SameName::key($cars[0]->team['name']);
                if (isset($names[$name])) {
                    $plan->problems[] = "\"{$names[$name]}\" and \"$key\": two keys for the team \"{$cars[0]->team['name']}\" of the same campus.";
                }
                $names[$name] = $key;
            }
            $toLink = $plan->carsToLink($cars, $found[$key]);
            if ($found[$key] === false) {
                continue; // its cars are in several teams: said already
            }
            if ($program !== null) {
                $plan->link((string) $key, $program, $toLink, $found[$key], $cars[0]);
            }
        }
        $plan->compareWithDatabase($teams);
        $plan->findLookAlikes($teams);
        $plan->findCarsNotInList($list);
        return $plan;
    }

    public function linksToMake(): int
    {
        return array_sum(array_map(static fn(array $link): int => count($link['cars']), $this->links));
    }

    public function changesNothing(): bool
    {
        return $this->newSchools === [] && $this->newCampuses === [] && $this->newTeams === [] && $this->links === [];
    }

    /**
     * Rules 1 and 2 of the class.
     *
     * @param non-empty-list<ListLine> $cars
     * @return int|null|false its id; null when no car says; false when they say several
     */
    private function teamOfCars(string $key, array $cars): int|null|false
    {
        $given = $linked = [];
        foreach ($cars as $line) {
            $team = $this->registry->imported[$line->carId()] ?? null;
            if ($team !== null && isset($this->registry->teams[$team])) {
                $given[$team] = true;
            }
            $team = $this->registry->cars[$line->carId()]['team'] ?? null;
            if ($team !== null) {
                $linked[$team] = true;
            }
        }
        $teams = array_keys($given !== [] ? $given : $linked);
        if (count($teams) > 1) {
            $names = implode(' and ', array_map(fn(int $team): string => "\"{$this->registry->teams[$team]['name']}\" ($team)", $teams));
            $this->leftAlone[] = "all of \"$key\": its cars are in different teams, $names";
            return false;
        }
        if ($teams === []) {
            return null;
        }
        $campus = $this->registry->teams[$teams[0]]['campus_id'];
        $this->placesOfTeams['campus ' . CarList::campusKey($cars[0])][$campus] = true;
        $this->placesOfTeams['school ' . SameName::key($cars[0]->school['name'])][$this->registry->campuses[$campus]['school_id']] = true;
        return $teams[0];
    }

    /**
     * The list doesn't say the program: the events do.
     *
     * @param non-empty-list<ListLine> $cars
     */
    private function programOf(string $key, array $cars): ?string
    {
        $programs = [];
        foreach ($cars as $line) {
            $program = $this->registry->programs[$line->event] ?? null;
            if ($program !== null) {
                $programs[$program] ??= $line;
            }
        }
        if (count($programs) > 1) {
            [$one, $other] = array_values($programs);
            $this->problems[] = "lines $one->number and $other->number: the team \"$key\" has cars in two programs, " . implode(' and ', array_keys($programs)) . '. Use a key for each.';
        }
        return array_key_first($programs);
    }

    /**
     * The cars without a team that may get this one. The others are counted, or
     * pointed out.
     *
     * @param non-empty-list<ListLine> $cars
     * @return list<ListLine>
     */
    private function carsToLink(array $cars, int|null|false $team): array
    {
        $toLink = [];
        foreach ($cars as $line) {
            $id = $line->carId();
            $car = $this->registry->cars[$id] ?? null;
            if (!isset($this->registry->programs[$line->event])) {
                $this->missingEvents[$line->event] = ($this->missingEvents[$line->event] ?? 0) + 1;
            } elseif ($car === null) {
                $this->missingCars[] = $id;
            } elseif (trim($car['name']) !== $line->carName) {
                $this->leftAlone[] = "$id: the list calls it \"$line->carName\" and the database \"{$car['name']}\"";
            } elseif ($team === false) {
                continue;
            } elseif ($car['team'] !== null && $car['team'] === $team) {
                $this->alreadyLinked++;
            } elseif ($car['team'] !== null) {
                $this->leftAlone[] = "$id: somebody linked it to \"{$this->registry->teams[$car['team']]['name']}\" ({$car['team']}), and the list says \"$line->key\"";
            } elseif (($this->registry->lastActions[$id] ?? null) === History::UNLINKED) {
                $this->leftAlone[] = "$id: somebody took its team away, and the list says \"$line->key\"";
            } else {
                $toLink[] = $line;
            }
        }
        return $toLink;
    }

    /** @param list<ListLine> $cars */
    private function link(string $key, string $program, array $cars, ?int $team, ListLine $line): void
    {
        if ($cars === []) {
            if ($team === null) {
                $this->withoutCars[] = $key;
            }
            return;
        }
        if ($team === null) {
            $campus = $this->campusFor($line);
            if ($campus === null) {
                return; // a problem, said already
            }
            $sameCampus = array_filter($this->registry->teams, static fn(array $known): bool => $known['campus_id'] === $campus && $known['program'] === $program);
            $team = $this->sameNamed($sameCampus, $line->team['name'], $line);
            if ($team === false) {
                return;
            }
            if ($team === null) {
                $this->newTeams[$key] = ['program' => $program, 'campus' => $campus, 'fields' => $line->team];
            }
        }
        $this->links[$key] = ['team' => $team ?? $key, 'name' => $team === null ? $line->team['name'] : $this->registry->teams[$team]['name'], 'cars' => $cars];
    }

    /** @return int|string|null the campus of a new team, to be created when it is a key; null when it can't be decided */
    private function campusFor(ListLine $line): int|string|null
    {
        $schoolKey = SameName::key($line->school['name']);
        $campusKey = CarList::campusKey($line);
        $school = $this->sameNamed($this->registry->schools, $line->school['name'], $line, "school $schoolKey");
        if ($school === false) {
            return null;
        }
        if ($school === null) {
            $this->newSchools[$schoolKey] = $line->school;
            $school = $schoolKey;
        }
        $ofSchool = array_filter($this->registry->campuses, static fn(array $campus): bool => $campus['school_id'] === $school);
        $campus = $this->sameNamed($ofSchool, $line->campus['name'], $line, "campus $campusKey");
        if ($campus === false) {
            return null;
        }
        if ($campus === null) {
            $this->newCampuses[$campusKey] = ['school' => $school, 'fields' => $line->campus];
            return $campusKey;
        }
        return $campus;
    }

    /**
     * The one of these with this name. Not exactly this name: then it may be the
     * one where teams of the list already are, renamed on the screens since.
     *
     * @param array<int, array<string, mixed>> $known id => fields
     * @return int|null|false null for none; false for a name that the database has in another spelling, which is a problem
     */
    private function sameNamed(array $known, string $name, ListLine $line, string $place = ''): int|null|false
    {
        $names = array_column(array_map(static fn(int $id, array $fields): array => [$id, $fields['name']], array_keys($known), $known), 1, 0);
        $exact = array_search($name, $names, true);
        if ($exact !== false) {
            return $exact;
        }
        $byTeams = array_keys(array_intersect_key($this->placesOfTeams[$place] ?? [], $known));
        if (count($byTeams) === 1) {
            return $byTeams[0];
        }
        foreach ($names as $other) {
            if (SameName::key($other) === SameName::key($name)) {
                $problem = "line $line->number: \"$name\" is \"$other\" in the database. Write it the same way in both.";
                if (!in_array($problem, $this->problems, true)) {
                    $this->problems[] = $problem;
                }
                return false;
            }
        }
        return null;
    }

    /**
     * What the list and the database call differently. The database's stays.
     *
     * @param array<string, non-empty-list<ListLine>> $teams
     */
    private function compareWithDatabase(array $teams): void
    {
        $compare = function (string $what, array $list, array $stored): void {
            foreach ($list as $field => $value) {
                if ($field !== 'active' && $value !== null && $stored[$field] !== $value) {
                    $this->keptDifferent["$what|$field|$value"] = "$what \"{$stored['name']}\": the list has $field \"$value\" and the database \"{$stored[$field]}\"";
                }
            }
        };
        foreach ($teams as $cars) {
            $team = null;
            foreach ($cars as $line) {
                $team ??= $this->registry->cars[$line->carId()]['team'] ?? null;
                if ($team !== null && ($this->registry->imported[$line->carId()] ?? $team) !== $team) {
                    $team = null; // moved by hand: this team is not the list's
                }
            }
            if ($team === null) {
                continue;
            }
            $stored = $this->registry->teams[$team];
            $campus = $this->registry->campuses[$stored['campus_id']];
            $compare('team', array_intersect_key($cars[0]->team, ['name' => 0, 'short_name' => 0]), $stored);
            $compare('campus', $cars[0]->campus, $campus);
            $compare('school', array_intersect_key($cars[0]->school, ['name' => 0, 'short_name' => 0, 'initials' => 0]), $this->registry->schools[$campus['school_id']]);
        }
        $this->keptDifferent = array_values($this->keptDifferent);
    }

    /**
     * Different names that may be one school typed twice, in the list and the
     * database together. Nothing is done about them: a person decides.
     *
     * @param array<string, non-empty-list<ListLine>> $teams
     */
    private function findLookAlikes(array $teams): void
    {
        $schools = array_column($this->registry->schools, 'name');
        $inSchool = [];
        foreach ($this->registry->teams as $team) {
            $inSchool[SameName::key($this->registry->schools[$this->registry->campuses[$team['campus_id']]['school_id']]['name'])][] = $team['name'];
        }
        foreach ($teams as $cars) {
            $schools[] = $cars[0]->school['name'];
            $inSchool[SameName::key($cars[0]->school['name'])][] = $cars[0]->team['name'];
        }
        $this->lookAlike = self::pairs('schools', $schools);
        foreach ($inSchool as $names) {
            array_push($this->lookAlike, ...self::pairs('teams of one school', $names));
        }
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function pairs(string $what, array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);
        $pairs = [];
        foreach ($names as $place => $one) {
            foreach (array_slice($names, $place + 1) as $other) {
                if (SameName::looksLike($one, $other)) {
                    $pairs[] = "$what: \"$one\" and \"$other\"";
                }
            }
        }
        return $pairs;
    }

    private function findCarsNotInList(CarList $list): void
    {
        $listed = array_flip(array_map(static fn(ListLine $line): string => $line->carId(), $list->lines));
        foreach ($this->registry->cars as $id => $car) {
            if ($car['team'] === null && !isset($listed[$id])) {
                $this->notInList[explode('/', $id)[0]][] = $id;
            }
        }
    }
}
