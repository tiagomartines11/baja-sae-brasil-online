<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

use Baja\Configuracao\EventEntries;
use Baja\Model\Input;
use Baja\Model\ProvaQuery;
use Baja\ResultadoOficial\Comparison;
use Baja\ResultadoOficial\Difference;
use Baja\ResultadoOficial\DifferenceKind;
use Baja\ResultadoOficial\EventComparison;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\Reader;

/**
 * What a new calculation of the event would change in its result, for a person
 * to choose: the published points, or those of now.
 *
 * It lists EVERY car and prova, however many. First the points, by prova, and
 * then what they change in each table and awards list, so that a car that only
 * loses a place because of another one is there too.
 */
final class Choices
{
    /** @var list<array{kind: string, id: string, name: string, rows: list<array{car: ?int, what: string, published: string, calculated: string}>}> */
    public readonly array $groups;

    /** @var list<string> the provas to work out again for the points of now */
    public readonly array $provas;

    /** @var list<Difference> all of them, for the version (KnownDifferences) */
    public readonly array $all;

    /** @var list<int> the cars that would be empty where they have a 0 */
    public readonly array $emptied;

    private function __construct(array $groups, array $provas, array $all, array $emptied)
    {
        [$this->groups, $this->provas, $this->all, $this->emptied] = [$groups, $provas, $all, $emptied];
    }

    /** Inside FrozenView. @param Picture $published the event with the points as stored */
    public static function of(string $eventId, Picture $published): self
    {
        $comparison = new EventComparison($eventId, $published->items, $published);
        // The count is the same in both: a race that goes on only moves with the clock.
        $all = array_values(array_filter($comparison->recalculate(), static fn(Difference $difference): bool => !str_starts_with($difference->item, ItemKind::Race->value . '/')));

        $emptied = [];
        foreach ($all as $difference) {
            if ($difference->kind === DifferenceKind::EmptyOrZero && preg_match('/^car (\d+),/', $difference->what, $car) === 1) {
                $emptied[(int) $car[1]] = true;
            }
        }
        ksort($emptied);
        if (!Difference::anyResult($all)) {
            return new self([], [], $all, array_keys($emptied));
        }

        $byProva = self::points($eventId, $comparison->workedOut());
        $groups = array_values($byProva);
        $again = Picture::of($eventId, $comparison->workedOut());
        foreach ($published->items as $key => $item) {
            $rows = match ($item->kind) {
                ItemKind::Table => self::table($item, $again->items[$key], $byProva),
                ItemKind::Awards => self::awards($item, $again->items[$key]),
                default => [],
            };
            if ($rows !== []) {
                $groups[] = ['kind' => $item->kind === ItemKind::Table ? 'table' : 'awards', 'id' => $item->id, 'name' => $item->name, 'rows' => $rows];
            }
        }
        // Never "choose" without saying between what.
        if ($groups === []) {
            foreach ($all as $difference) {
                if ($difference->kind === DifferenceKind::Result) {
                    [$before, $after] = [...explode(' -> ', $difference->what, 2), ''];
                    $groups[] = ['kind' => 'other', 'id' => $difference->item, 'name' => $published->items[$difference->item]->name ?? $difference->item, 'rows' => [['car' => null, 'what' => '', 'published' => $before, 'calculated' => $after]]];
                }
            }
        }
        // Without a car that changes (only a prova's totals do), all of them.
        $provas = array_map('strval', array_keys($byProva)) ?: EventEntries::provaIds($eventId);
        return new self($groups, $provas, $all, array_keys($emptied));
    }

    public function isNeeded(): bool
    {
        return $this->groups !== [];
    }

    /** @return list<int> */
    public function cars(): array
    {
        $cars = array_filter(array_unique(array_merge(...array_map(static fn(array $group): array => array_column($group['rows'], 'car'), $this->groups))), is_int(...));
        sort($cars);
        return array_values($cars);
    }

    /** Everything the choice covers, on one line for each prova, table and list: kept with the result. @return list<string> */
    public function lines(): array
    {
        return array_map(static function (array $group): string {
            $rows = array_map(
                static fn(array $row): string => trim(($row['car'] === null ? '' : 'carro ' . $row['car'] . ' ') . $row['what']) . ' ' . $row['published'] . ' (o cálculo dá ' . $row['calculated'] . ')',
                $group['rows']
            );
            return 'Ficaram os pontos publicados. ' . $group['name'] . ': ' . implode('; ', $rows) . '.';
        }, $this->groups);
    }

    /**
     * @param array<string, list<Input>> $workedOut
     * @return array<string, array{kind: string, id: string, name: string, rows: list<array<string, mixed>>}> by prova, only those that differ
     */
    private static function points(string $eventId, array $workedOut): array
    {
        $names = ProvaQuery::create()->filterByEventoId($eventId)->orderByNome()->find()->toKeyValue('ProvaId', 'Nome');
        $stored = EventEntries::of($eventId, array_map('strval', array_keys($names)));
        $groups = [];
        foreach ($names as $provaId => $name) {
            $now = self::byCar($workedOut[$provaId] ?? []);
            $rows = [];
            foreach (self::byCar($stored[$provaId] ?? []) + array_map(static fn(): array => [], $now) as $car => $before) {
                $after = $now[$car] ?? [];
                $keys = array_keys($before + $after);
                foreach ($keys as $key) {
                    if (self::differ($before[$key] ?? null, $after[$key] ?? null)) {
                        $rows[] = self::row($car, count($keys) === 1 ? 'pontos' : 'pontos (' . $key . ')', $before[$key] ?? null, $after[$key] ?? null);
                    }
                }
            }
            if ($rows !== []) {
                usort($rows, static fn(array $a, array $b): int => $a['car'] <=> $b['car']);
                $groups[(string) $provaId] = ['kind' => 'prova', 'id' => (string) $provaId, 'name' => (string) $name, 'rows' => $rows];
            }
        }
        return $groups;
    }

    /** @param list<Input> $entries @return array<int, array<string, mixed>> car => points */
    private static function byCar(array $entries): array
    {
        $points = [];
        foreach ($entries as $entry) {
            $points[(int) $entry->getEquipeId()] = (array) $entry->getPontos();
        }
        return $points;
    }

    /**
     * The positions that change. And any other cell, of a car whose points are
     * not listed in one of the table's provas: something else feeds that one.
     *
     * @param array<string, array<string, mixed>> $byProva
     * @return list<array<string, mixed>>
     */
    private static function table(Item $published, Item $calculated, array $byProva): array
    {
        [$before, $after] = [Reader::table($published, true), Reader::table($calculated, true)];
        $said = [];
        foreach ($before['provas'] as $provaId) {
            $said += array_fill_keys(array_column($byProva[$provaId]['rows'] ?? [], 'car'), true);
        }
        $now = array_column(array_map(static fn(array $row): array => ['car' => $row['team']['number'], 'row' => $row], $after['rows']), 'row', 'car');
        $rows = [];
        foreach ($before['rows'] as $row) {
            $car = $row['team']['number'];
            $other = $now[$car] ?? null;
            if ($other === null || !is_int($car)) {
                continue;
            }
            if ($row['position'] !== $other['position']) {
                $rows[] = ['car' => $car, 'what' => 'posição', 'published' => self::place($row['position']), 'calculated' => self::place($other['position'])];
            }
            foreach (isset($said[$car]) ? [] : $before['columns'] as $index => $column) {
                if (!in_array($column['kind'], ['team', 'team_number', 'position'], true) && self::differ($row['cells'][$index]['raw'], $other['cells'][$index]['raw'])) {
                    $rows[] = self::row($car, (string) $column['header'], $row['cells'][$index]['raw'], $other['cells'][$index]['raw']);
                }
            }
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private static function awards(Item $published, Item $calculated): array
    {
        $after = Reader::awards($calculated);
        $winners = static fn(array $category): string => $category['teams'] === [] ? 'ninguém' : 'carro ' . implode(', ', $category['teams']);
        $rows = [];
        foreach (Reader::awards($published) as $index => $category) {
            if ($category['teams'] !== $after[$index]['teams']) {
                $rows[] = ['car' => null, 'what' => (string) ($category['config']['titulo'] ?? 'categoria ' . ($index + 1)), 'published' => $winners($category), 'calculated' => $winners($after[$index])];
            }
        }
        return $rows;
    }

    /** Not only an empty cell where there is a 0: those are a warning ($emptied). */
    private static function differ(mixed $before, mixed $after): bool
    {
        $plain = static fn(mixed $value): mixed => match (true) {
            $value === null, $value === '', is_numeric($value) && round((float) $value, Comparison::DECIMALS) == 0 => 0.0,
            is_numeric($value) => round((float) $value, Comparison::DECIMALS),
            default => $value,
        };
        return $plain($before) !== $plain($after);
    }

    /** @return array{car: int, what: string, published: string, calculated: string} */
    private static function row(int $car, string $what, mixed $before, mixed $after): array
    {
        [$published, $calculated] = [self::show($before, 2), self::show($after, 2)];
        // Two decimals are how people read points, unless the difference is smaller.
        return ['car' => $car, 'what' => $what] + ($published === $calculated
            ? ['published' => self::show($before, Comparison::DECIMALS), 'calculated' => self::show($after, Comparison::DECIMALS)]
            : ['published' => $published, 'calculated' => $calculated]);
    }

    private static function show(mixed $value, int $decimals): string
    {
        return match (true) {
            $value === null, $value === '' => 'vazio',
            is_int($value) => (string) $value,
            is_numeric($value) => number_format((float) $value, $decimals, ',', ''),
            is_string($value) => trim(html_entity_decode(strip_tags($value))),
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        };
    }

    private static function place(?int $position): string
    {
        return $position === null ? 'sem posição' : $position . 'º';
    }
}
