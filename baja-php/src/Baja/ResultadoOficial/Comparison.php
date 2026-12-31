<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Premiacao\PlainText;
use Baja\Results\Rules\Numbers;

/**
 * What differs between the saved items of an event and those built now, read
 * with today's Reader on both sides, so that the formats may be different ones.
 *
 * Times of "changed at" are not compared: they say when, not what.
 */
final class Comparison
{
    /** Two calculations of the same number may end in another last digit. */
    public const DECIMALS = 9;

    /** The columns Premiacao\Resolver fills in with who the team is. */
    private const TEAM_HEADERS = ['#', 'Equipe', 'Escola', 'UF'];

    /** @var list<Difference> */
    private array $differences = [];
    private string $item = '';

    private function __construct()
    {
    }

    /**
     * @param array<string, Item> $saved
     * @param array<string, Item> $now
     * @param list<string> $lostRaces Picture::$lostRaces: nothing to compare them with
     * @return list<Difference> "saved -> now"
     */
    public static function of(array $saved, array $now, array $lostRaces = []): array
    {
        $comparison = new self();
        foreach ($saved as $key => $item) {
            $comparison->item = $key;
            if (isset($now[$key])) {
                $comparison->items($item, $now[$key]);
            } elseif ($item->kind !== ItemKind::Race || !in_array($item->id, $lostRaces, true)) {
                $comparison->add(DifferenceKind::Result, 'saved, and not in the event any more');
            }
        }
        foreach (array_diff_key($now, $saved) as $key => $item) {
            $comparison->item = $key;
            // The review page of a race that was never counted leaves an empty count.
            $isEmptyRace = $item->kind === ItemKind::Race && !self::wasCounted(Reader::race($item, 0));
            $comparison->add($isEmptyRace ? DifferenceKind::Text : DifferenceKind::Result, 'in the event, and not saved');
        }
        return $comparison->differences;
    }

    /**
     * Two answers of corrida.php, for a record that has the answer and not the feed.
     *
     * @return list<Difference>
     */
    public static function ofRaceAnswers(string $provaId, array $saved, array $now): array
    {
        $comparison = new self();
        $comparison->item = ItemKind::Race->value . '/' . $provaId;
        $comparison->races($saved, $now);
        return $comparison->differences;
    }

    /** Whether some car has a lap, in an answer of corrida.php. */
    public static function wasCounted(array $race): bool
    {
        return array_filter(array_column($race['cars'], 'laps')) !== [];
    }

    private function add(DifferenceKind $kind, string $what): void
    {
        $this->differences[] = new Difference($kind, $this->item, $what);
    }

    private function items(Item $saved, Item $now): void
    {
        if ($saved->text === $now->text && $saved->format === $now->format) {
            return;
        }
        match ($saved->kind) {
            ItemKind::Table => $this->tables(Reader::table($saved, true), Reader::table($now, true)),
            ItemKind::Bracket => $this->brackets(Reader::bracket($saved), Reader::bracket($now)),
            ItemKind::Awards => $this->awards(Reader::awards($saved), Reader::awards($now)),
            ItemKind::Race => $this->races(Reader::race($saved, 0), Reader::race($now, 0)),
        };
        if ($saved->name !== $now->name) {
            $this->same(DifferenceKind::Text, 'name', $saved->name, $now->name);
        }
    }

    // --- Tables ------------------------------------------------------------

    private function tables(array $saved, array $now): void
    {
        $this->same(DifferenceKind::Result, 'provas it is made of', $saved['provas'], $now['provas']);
        $this->same(DifferenceKind::Text, 'ranked by', $saved['ranking'], $now['ranking']);
        $this->same(DifferenceKind::Text, 'state of the prova', $saved['prova_state']['status'] ?? null, $now['prova_state']['status'] ?? null);

        $columns = $this->columns(array_column($saved['columns'], 'header'), array_column($now['columns'], 'header'));
        $this->eachPair(
            self::byKey($saved['rows'], static fn(array $row): string => 'car ' . $row['team']['number']),
            self::byKey($now['rows'], static fn(array $row): string => 'car ' . $row['team']['number']),
            function (string $car, array $before, array $after) use ($columns, $saved): void {
                $this->same(DifferenceKind::Result, "$car, position", $before['position'], $after['position']);
                $this->same(DifferenceKind::Result, "$car, disqualified", $before['team']['disqualified'], $after['team']['disqualified']);
                foreach (['name', 'school', 'state'] as $field) {
                    $this->same(DifferenceKind::Text, "$car, $field", $before['team'][$field], $after['team'][$field]);
                }
                foreach ($columns as [$i, $j]) {
                    // The team, again, and the position, again.
                    if (!in_array($saved['columns'][$i]['kind'], ['team', 'team_number', 'position'], true)) {
                        $this->cells("$car, " . Difference::show($saved['columns'][$i]['header']), $before['cells'][$i], $after['cells'][$j]);
                    }
                }
            }
        );
    }

    /**
     * Which column is which. The same number of them: by place, so that a new
     * header is only that. Otherwise by header.
     *
     * @return list<array{int, int}> place in the saved table, place now
     */
    private function columns(array $saved, array $now): array
    {
        if (count($saved) === count($now)) {
            foreach ($saved as $i => $header) {
                $this->same(DifferenceKind::Text, 'header of column ' . ($i + 1), $header, $now[$i]);
            }
            return array_map(static fn(int $i): array => [$i, $i], array_keys($saved));
        }
        $pairs = [];
        $name = static fn(mixed $header): string => 'column ' . Difference::show($header);
        $this->eachPair(
            self::byKey(self::withPlaces($saved), static fn(array $column): string => $name($column[0])),
            self::byKey(self::withPlaces($now), static fn(array $column): string => $name($column[0])),
            static function (string $_, array $before, array $after) use (&$pairs): void {
                $pairs[] = [$before[1], $after[1]];
            }
        );
        return $pairs;
    }

    /** @return list<array{mixed, int}> */
    private static function withPlaces(array $list): array
    {
        return array_map(null, $list, array_keys($list));
    }

    /**
     * @param array{raw: mixed, display: mixed} $saved
     * @param array{raw: mixed, display: mixed} $now
     */
    private function cells(string $where, array $saved, array $now): void
    {
        if (!$this->values($where, $saved['raw'], $now['raw'])) {
            $this->same(DifferenceKind::Text, "$where, as shown", $saved['display'], $now['display']);
        }
    }

    /** @return bool whether they differ */
    private function values(string $where, mixed $saved, mixed $now): bool
    {
        if (self::normal($saved) === self::normal($now)) {
            return false;
        }
        $kind = self::withoutZeros($saved) === self::withoutZeros($now) ? DifferenceKind::EmptyOrZero : DifferenceKind::Result;
        $this->add($kind, $where . ': ' . Difference::show($saved) . ' -> ' . Difference::show($now));
        return true;
    }

    /** What is left when a 0 and nothing are the same: also line by line, in a cell with a list. */
    private static function withoutZeros(mixed $value): mixed
    {
        $value = self::normal($value);
        if (is_float($value)) {
            return $value === 0.0 ? '' : $value;
        }
        if (is_string($value)) {
            $words = array_filter(explode(' ', $value), static fn(string $word): bool => preg_match('/^-?0+([.,]0+)?$/', $word) !== 1);
            return implode(' ', $words);
        }
        return $value;
    }

    /** The value as a reader sees it: without another last digit or another space. */
    public static function normal(mixed $value): mixed
    {
        return match (true) {
            is_int($value), is_float($value) => round((float) $value, self::DECIMALS) + 0.0, // never -0
            is_string($value) => trim((string) preg_replace('/\s+/u', ' ', $value)),
            $value === null => '',
            $value instanceof PlainText => self::normal((string) $value),
            is_array($value) => array_map(self::normal(...), $value),
            default => $value,
        };
    }

    // --- Brackets, awards, races -------------------------------------------

    private function brackets(array $saved, array $now): void
    {
        $matches = static fn(array $bracket): array => self::byKey(
            array_merge(...array_map(
                static fn(array $round): array => array_map(static fn(array $match): array => $match + ['round' => $round['round']], $round['matches']),
                $bracket['rounds']
            )),
            static fn(array $match): string => 'match ' . $match['match_id']
        );
        $this->eachPair($matches($saved), $matches($now), function (string $match, array $before, array $after): void {
            foreach (['round', 'best_of', 'winner'] as $field) {
                $this->same(DifferenceKind::Result, "$match, $field", $before[$field], $after[$field]);
            }
            foreach ([0, 1] as $slot) {
                $who = static fn(array $match): mixed => $match['slots'][$slot]['team']['number'] ?? array_values($match['slots'][$slot]);
                $this->same(DifferenceKind::Result, "$match, slot " . ($slot + 1), $who($before), $who($after));
                foreach (['seed', 'wins'] as $field) {
                    $this->same(DifferenceKind::Result, "$match, slot " . ($slot + 1) . ", $field", $before['slots'][$slot][$field] ?? null, $after['slots'][$slot][$field] ?? null);
                }
                foreach (['short_name', 'school_short'] as $field) {
                    $this->same(DifferenceKind::Text, "$match, slot " . ($slot + 1) . ", $field", $before['slots'][$slot]['team'][$field] ?? null, $after['slots'][$slot]['team'][$field] ?? null);
                }
            }
        });
    }

    private function awards(array $saved, array $now): void
    {
        $byPlace = static fn(array $categories): array => array_combine(array_map(static fn(int $i): string => 'category ' . ($i + 1), array_keys($categories)), $categories);
        $this->eachPair($byPlace($saved), $byPlace($now), function (string $category, array $before, array $after): void {
            $this->same(DifferenceKind::Result, "$category, error", $before['error'], $after['error']);
            $this->same(DifferenceKind::Text, "$category, headers", $before['headers'], $after['headers']);
            $this->same(DifferenceKind::Text, "$category, title", $before['config']['titulo'] ?? null, $after['config']['titulo'] ?? null);
            if ($this->same(DifferenceKind::Result, "$category, winners", $before['teams'], $after['teams'])) {
                return; // the lines are of other cars
            }
            $this->same(DifferenceKind::Text, "$category, columns of plain text", self::plainTextHeaders($before), self::plainTextHeaders($after));
            foreach ($before['rows'] as $i => $row) {
                foreach (array_intersect_key($row, $after['rows'][$i]) as $header => $cell) {
                    $where = "$category, car {$before['teams'][$i]}, " . Difference::show((string) $header);
                    $other = $after['rows'][$i][$header];
                    // What a team registered, under any header. A score that is
                    // only text is compared in its table.
                    $isText = $cell instanceof PlainText || $other instanceof PlainText || self::numbers($cell) === self::numbers($other);
                    if ($isText || in_array($header, self::TEAM_HEADERS, true)) {
                        $this->same(DifferenceKind::Text, $where, $cell, $other);
                    } else {
                        $this->values($where, Numbers::plainText($cell), Numbers::plainText($other));
                    }
                }
            }
        });
    }

    /** @return list<string> the columns that Renderer escapes: the same text is drawn in another way in the others */
    private static function plainTextHeaders(array $category): array
    {
        $plainText = array_map(static fn(array $row): array => array_filter($row, static fn(mixed $cell): bool => $cell instanceof PlainText), $category['rows']);
        return array_map('strval', array_keys(array_replace([], ...$plainText)));
    }

    /** @return list<float> every number in what a cell shows */
    private static function numbers(mixed $cell): array
    {
        preg_match_all('/-?\d+(?:[.,]\d+)?/', is_scalar($cell) ? Numbers::plainText($cell) : '', $found);
        return array_map(static fn(string $number): float => (float) str_replace(',', '.', $number), $found[0]);
    }

    private function races(array $saved, array $now): void
    {
        foreach (['start_ms', 'finish_ms', 'scoring_start_ms'] as $field) {
            $this->same(DifferenceKind::Result, $field, $saved['clock'][$field], $now['clock'][$field]);
        }
        $this->same(DifferenceKind::Result, 'simulation', $saved['simulation'], $now['simulation']);
        foreach (['number', 'lap', 'lap_time_ms'] as $field) {
            $this->same(DifferenceKind::Result, "best lap, $field", $saved['best_lap'][$field] ?? null, $now['best_lap'][$field] ?? null);
        }
        $cars = static fn(array $race): array => self::byKey($race['cars'], static fn(array $car): string => 'car ' . $car['number']);
        $this->eachPair($cars($saved), $cars($now), function (string $car, array $before, array $after): void {
            foreach (['position', 'laps', 'last_pass_ms', 'last_lap_ms', 'best_lap_ms'] as $field) {
                $this->same(DifferenceKind::Result, "$car, $field", $before[$field], $after[$field]);
            }
            foreach (['team', 'school'] as $field) {
                $this->same(DifferenceKind::Text, "$car, $field", $before[$field], $after[$field]);
            }
        });
    }

    // --- Helpers -----------------------------------------------------------

    /** @return bool whether they differ */
    private function same(DifferenceKind $kind, string $where, mixed $saved, mixed $now): bool
    {
        if (self::normal($saved) === self::normal($now)) {
            return false;
        }
        $this->add($kind, $where . ': ' . Difference::show($saved) . ' -> ' . Difference::show($now));
        return true;
    }

    /**
     * By name. A name that repeats (a car with several runs) gets a number.
     *
     * @return array<string, array>
     */
    private static function byKey(array $list, callable $name): array
    {
        $named = [];
        $times = [];
        foreach ($list as $entry) {
            $key = $name($entry);
            $times[$key] = ($times[$key] ?? 0) + 1;
            $named[$times[$key] === 1 ? $key : $key . ' (line ' . $times[$key] . ')'] = $entry;
        }
        return $named;
    }

    /** @param callable(string, array, array): void $compare for what is in both; the rest is a difference */
    private function eachPair(array $saved, array $now, callable $compare): void
    {
        foreach ($saved as $name => $entry) {
            isset($now[$name]) ? $compare($name, $entry, $now[$name]) : $this->add(DifferenceKind::Result, $name . ': not there any more');
        }
        foreach (array_keys(array_diff_key($now, $saved)) as $name) {
            $this->add(DifferenceKind::Result, $name . ': new');
        }
    }
}
