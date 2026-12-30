<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\ResultadoOficial;

use Baja\ResultadoOficial\Comparison;
use Baja\ResultadoOficial\Difference;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\Placings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What counts as a difference between two pictures of an event, and of which kind. */
final class ComparisonTest extends TestCase
{
    private const TABLE = [
        'event_id' => '97AR', 'resultado_id' => '97AR_X', 'name' => 'Geral', 'provas' => ['X'], 'spoilers_active' => false,
        'prova_state' => ['prova_id' => 'X', 'status' => 'final', 'elapsed_ms' => null, 'updated_at_ms' => 1000],
        'ranking' => ['by' => 'Total', 'order' => 'desc'],
        'columns' => [
            ['header' => 'Equipe', 'kind' => 'team', 'ranking' => false],
            ['header' => 'Voltas', 'kind' => 'list', 'ranking' => false],
            ['header' => 'Total', 'kind' => 'formula', 'ranking' => true],
        ],
        'rows' => [
            ['position' => 1, 'team' => ['number' => 7, 'name' => 'Sete', 'school' => 'E7', 'state' => 'SP', 'disqualified' => false],
                'cells' => [['raw' => 'Sete', 'display' => 'Sete'], ['raw' => '3 0 0', 'display' => '3<br>0<br>0'], ['raw' => 10.5, 'display' => '<b>10.5</b>']]],
            ['position' => null, 'team' => ['number' => 8, 'name' => 'Oito', 'school' => 'E8', 'state' => 'RJ', 'disqualified' => true],
                'cells' => [['raw' => 'Oito', 'display' => 'Oito'], ['raw' => null, 'display' => null], ['raw' => 0, 'display' => '0']]],
        ],
    ];

    /**
     * @param array<string, Item> $saved
     * @param array<string, Item> $now
     * @return list<string> "kind: what"
     */
    private static function compare(array $saved, array $now, array $lost = []): array
    {
        return array_map(static fn(Difference $d): string => $d->kind->value . ': ' . $d->what, Comparison::of($saved, $now, $lost));
    }

    /** @return array<string, Item> */
    private static function one(ItemKind $kind, array $body): array
    {
        $item = Item::of($kind, 'X', 'Nome', $body);
        return [$item->key() => $item];
    }

    private static function sample(string $file): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/formats/1.' . $file . '.saved.json'), true);
    }

    /** @return array<string, array{callable(array): array, list<string>}> */
    public static function tables(): array
    {
        $set = static fn(string $path, mixed $value): callable => static function (array $table) use ($path, $value): array {
            $place = &$table;
            foreach (explode('.', $path) as $key) {
                $place = &$place[$key];
            }
            $place = $value;
            return $table;
        };
        return [
            'nothing' => [static fn(array $table): array => $table, []],
            'only when it was changed' => [$set('prova_state.updated_at_ms', 2000), []],
            'the last digit of a sum' => [$set('rows.0.cells.2.raw', 10.500000000000002), []],
            'a number' => [$set('rows.0.cells.2.raw', 10.51), ['result: car 7, "Total": 10.5 -> 10.51']],
            'a position' => [$set('rows.1.position', 2), ['result: car 8, position: empty -> 2']],
            'disqualified' => [$set('rows.1.team.disqualified', false), ['result: car 8, disqualified: true -> false']],
            '0 and nothing' => [$set('rows.1.cells.2.raw', null), ['empty or 0: car 8, "Total": 0 -> empty']],
            '0 and nothing, in a list' => [$set('rows.0.cells.1.raw', '3'), ['empty or 0: car 7, "Voltas": "3 0 0" -> "3"']],
            'another line in a list' => [$set('rows.0.cells.1.raw', '3 1 0'), ['result: car 7, "Voltas": "3 0 0" -> "3 1 0"']],
            'a word for a number' => [$set('rows.1.cells.2.raw', 'DNF'), ['result: car 8, "Total": 0 -> "DNF"']],
            'only how it is drawn' => [$set('rows.0.cells.2.display', '10.5'), ['text: car 7, "Total", as shown: "<b>10.5</b>" -> "10.5"']],
            'a name' => [static fn(array $table): array => $set('rows.0.team.name', '7 novo')($set('rows.0.cells.0.raw', '7 novo')($table)), ['text: car 7, name: "Sete" -> "7 novo"']],
            'a header' => [$set('columns.2.header', 'Soma'), ['text: header of column 3: "Total" -> "Soma"']],
            'a car less' => [static fn(array $table): array => ['rows' => [$table['rows'][0]]] + $table, ['result: car 8: not there any more']],
            'a second run of a car' => [static fn(array $table): array => ['rows' => [...$table['rows'], $table['rows'][0]]] + $table, ['result: car 7 (line 2): new']],
        ];
    }

    #[DataProvider('tables')]
    public function testTables(callable $change, array $expected): void
    {
        $this->assertSame($expected, self::compare(self::one(ItemKind::Table, self::TABLE), self::one(ItemKind::Table, $change(self::TABLE))));
    }

    public function testAColumnLessLeavesTheOthersCompared(): void
    {
        $now = self::TABLE;
        array_splice($now['columns'], 1, 1);
        foreach ($now['rows'] as &$row) {
            array_splice($row['cells'], 1, 1);
        }
        unset($row);
        $now['rows'][0]['cells'][1]['raw'] = 11;
        $this->assertSame(
            ['result: column "Voltas": not there any more', 'result: car 7, "Total": 10.5 -> 11'],
            self::compare(self::one(ItemKind::Table, self::TABLE), self::one(ItemKind::Table, $now))
        );
    }

    public function testATableMoreOrLess(): void
    {
        $table = self::one(ItemKind::Table, self::TABLE);
        $this->assertSame(['result: saved, and not in the event any more'], self::compare($table, []));
        $this->assertSame(['result: in the event, and not saved'], self::compare([], $table));
    }

    public function testBrackets(): void
    {
        $saved = self::sample('chave.23SU_SPR');
        $now = $saved;
        $match = &$now['rounds'][0]['matches'][0];
        [$id, $winner] = [$match['match_id'], $match['winner']];
        $match['winner'] = null;
        $this->assertSame(["result: match $id, winner: $winner -> empty"], self::compare(self::one(ItemKind::Bracket, $saved), self::one(ItemKind::Bracket, $now)));
        unset($match);
        $slot = array_search('team', array_column($saved['rounds'][0]['matches'][0]['slots'], 'type'), true);
        $now = $saved;
        $now['rounds'][0]['matches'][0]['slots'][$slot]['team']['short_name'] = 'Outro';
        $this->assertStringStartsWith("text: match $id, slot " . ($slot + 1) . ', short_name', self::compare(self::one(ItemKind::Bracket, $saved), self::one(ItemKind::Bracket, $now))[0]);
    }

    public function testAwards(): void
    {
        $category = ['config' => ['titulo' => 'Geral'], 'headers' => ['#', 'Nome', 'Pts'], 'rows' => [['#' => 7, 'Nome' => 'Sete', 'Pts' => '<b>10.5</b>']], 'teams' => [7], 'error' => null, 'plain_text' => ['Nome']];
        $compare = static fn(array $now): array => self::compare(self::one(ItemKind::Awards, ['categories' => [$category]]), self::one(ItemKind::Awards, ['categories' => [$now + $category]]));
        $this->assertSame([], $compare([]));
        $this->assertSame(['result: category 1, winners: [7] -> [8]'], $compare(['teams' => [8], 'rows' => [['#' => 8, 'Nome' => 'Oito', 'Pts' => '11']]]));
        $this->assertSame(['result: category 1, car 7, "Pts": "10.5" -> "11"'], $compare(['rows' => [['#' => 7, 'Nome' => 'Sete', 'Pts' => '11']]]));
        $this->assertSame(['text: category 1, car 7, "Nome": "Sete" -> "Novo"'], $compare(['rows' => [['#' => 7, 'Nome' => 'Novo', 'Pts' => '<b>10.5</b>']]]));
        $this->assertSame(['text: category 1, columns of plain text: ["Nome"] -> []'], $compare(['plain_text' => []]));
        // A number in a team's name is not a score.
        $this->assertSame(['text: category 1, car 7, "Nome": "Sete" -> "Sete 2"'], $compare(['rows' => [['#' => 7, 'Nome' => 'Sete 2', 'Pts' => '<b>10.5</b>']]]));
    }

    public function testRaces(): void
    {
        $saved = self::one(ItemKind::Race, self::sample('corrida.ZZL'));
        $body = self::sample('corrida.ZZL');
        $body['feed']['carros'][0]['voltas'] = 4;
        $this->assertSame(['result: car 11, laps: 3 -> 4'], self::compare($saved, self::one(ItemKind::Race, $body)));
        // Gone from Redis: nothing to compare. Deleted with its prova: a difference.
        $this->assertSame([], self::compare($saved, [], ['X']));
        $this->assertSame(['result: saved, and not in the event any more'], self::compare($saved, []));
        // The review page was opened, of a race that the counting did not run.
        $body['feed']['carros'] = [];
        $this->assertSame(['text: in the event, and not saved'], self::compare([], self::one(ItemKind::Race, $body)));
    }

    public function testThePlacingsOfATable(): void
    {
        $item = Item::of(ItemKind::Table, 'X', 'Nome', self::TABLE);
        $this->assertSame([
            ['linha' => 1, 'equipe_id' => 7, 'posicao' => 1, 'valor' => 10.5],
            ['linha' => 2, 'equipe_id' => 8, 'posicao' => null, 'valor' => 0.0],
        ], Placings::of($item));
        $this->assertSame([], Placings::of(Item::of(ItemKind::Bracket, 'X', 'Nome', [])));
    }
}
