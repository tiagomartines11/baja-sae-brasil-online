<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Loading;

use Baja\ResultadoOficial\Comparison;
use Baja\ResultadoOficial\Difference;
use Baja\ResultadoOficial\DifferenceKind;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\Reader;
use Baja\Results\Column;
use RuntimeException;

/**
 * The record's texts of one event as items to save. What v6.1 showed is taken
 * as it is; what it did not say, and format 1 has, comes from the app now:
 *
 *   table    the state of its prova ("prova_state")
 *   awards   whether it is published, when it changed, and the car of each
 *            line, which the lines do not always show. Which columns are plain
 *            text comes from the record itself: see plainText()
 *   race     all of it, when the record's answer says the same: the record has
 *            the answer of corrida.php, and what is saved is the feed it is made of
 */
final class Texts
{
    /** @var array<string, Item> by key(); without the races */
    public readonly array $items;

    /** @var array<string, Item> the races, from the app */
    public readonly array $races;

    /** @var list<Difference> of the races, record -> now */
    public readonly array $raceDifferences;

    /** What an awards list shows of a team when the table has no column of that name. */
    private const TEAM_HEADERS = ['Equipe', 'Escola', 'UF'];

    /** @param array{tables: array, brackets: array, awards: array, races: array} $texts Record::texts() */
    public function __construct(array $texts, Picture $now)
    {
        $items = [];
        foreach ($texts['tables'] as $id => $body) {
            $key = ItemKind::Table->value . '/' . $id;
            $state = isset($now->items[$key]) ? Reader::table($now->items[$key], true)['prova_state'] : null;
            $body += ['prova_state' => $state];
            // In the API's order.
            $body = array_replace(array_fill_keys(FormatOne::TABLE, null), $body);
            $items[$key] = Item::of(ItemKind::Table, (string) $id, (string) $body['name'], $body);
        }
        foreach ($texts['brackets'] as $id => $body) {
            $items[ItemKind::Bracket->value . '/' . $id] = Item::of(ItemKind::Bracket, (string) $id, (string) $body['name'], $body);
        }
        $cars = self::carsByName($texts['tables']);
        foreach ($texts['awards'] as $id => $awards) {
            $key = ItemKind::Awards->value . '/' . $id;
            $items[$key] = self::awards((string) $id, $awards, $now->items[$key] ?? null, $cars, $texts['tables']);
        }
        $this->items = $items;
        [$this->races, $this->raceDifferences] = self::races($texts['races'], $now);
    }

    /**
     * @param array<string, ?int> $cars carsByName()
     * @param array<string, array<string, mixed>> $tables of the record
     */
    private static function awards(string $id, array $awards, ?Item $now, array $cars, array $tables): Item
    {
        if ($now === null) {
            throw new RuntimeException("The awards list $id of the record is not in the app any more.");
        }
        $body = $now->body();
        $categories = [];
        foreach ($awards['categories'] as $i => $category) {
            $plainText = self::plainText($category, $tables)
                ?? throw new RuntimeException("The awards list $id, category " . ($i + 1) . ': its table is not in the record, so nothing says which columns are HTML.');
            $teams = self::teams($category, $body['categories'][$i] ?? null, $cars)
                ?? throw new RuntimeException("The awards list $id, category " . ($i + 1) . ': the record does not say which cars these are, and the app shows others.');
            $categories[] = ['config' => $category['config'], 'headers' => $category['headers'], 'rows' => $category['rows'], 'teams' => $teams, 'error' => $category['error'], 'plain_text' => $plainText];
        }
        return Item::of(ItemKind::Awards, $id, $awards['name'], array_replace($body, ['name' => $awards['name'], 'categories' => $categories]));
    }

    /**
     * The columns with what a team registered, which are text; in the others
     * v6.1 drew HTML on purpose. v6.1 did not say which, but its table did,
     * and this is the rule of Premiacao\Resolver:
     *
     *   - a column that its table says is the team's ("kind"), under any header;
     *   - Equipe, Escola and UF, when its table has no column of that name:
     *     then they come from the team's registration. A list typed by hand
     *     has no table.
     *
     * So a formula under the header "Equipe" stays HTML.
     *
     * @param array<string, array<string, mixed>> $tables of the record
     * @return ?list<string> null when its table is not there to say it
     */
    private static function plainText(array $category, array $tables): ?array
    {
        if ($category['rows'] === []) {
            return [];
        }
        $kinds = [];
        if (strtolower(trim((string) ($category['config']['modo'] ?? ''))) !== 'manual') {
            // MySQL finds 26br_ger too.
            $table = array_change_key_case($tables, CASE_UPPER)[strtoupper(trim((string) ($category['config']['resultado_id'] ?? '')))] ?? null;
            if ($table === null) {
                return null;
            }
            // Of two columns with the same header the later one is shown.
            foreach ($table['columns'] as $column) {
                $kinds[$column['header'] ?? ''] = $column['kind'];
            }
        }
        return array_values(array_filter($category['headers'], static fn(string|int $header): bool =>
            ($kinds[$header] ?? (in_array($header, self::TEAM_HEADERS, true) ? Column::KIND_TEAM : null)) === Column::KIND_TEAM
            && array_filter(array_column($category['rows'], $header), is_string(...)) !== []));
    }

    /**
     * The car of each line: from its number when it is shown, from the app when
     * it shows the same lines, or from the name of the team.
     *
     * @param array<string, ?int> $cars
     * @return ?list<int> null when nothing says it
     */
    private static function teams(array $category, ?array $now, array $cars): ?array
    {
        $isTheSame = $now !== null && $now['rows'] === $category['rows'];
        $teams = [];
        foreach ($category['rows'] as $i => $row) {
            $number = filter_var($row['#'] ?? null, FILTER_VALIDATE_INT);
            $car = $number !== false ? $number : ($isTheSame ? $now['teams'][$i] : $cars[$row['Equipe'] ?? ''] ?? null);
            if ($car === null) {
                return null;
            }
            $teams[] = $car;
        }
        return $teams;
    }

    /** @return array<string, ?int> team => car, in the record's tables; null for a name that two cars have */
    private static function carsByName(array $tables): array
    {
        $cars = [];
        foreach ($tables as $table) {
            foreach (array_column($table['rows'], 'team') as $team) {
                $name = (string) $team['name'];
                $cars[$name] = !array_key_exists($name, $cars) || $cars[$name] === $team['number'] ? $team['number'] : null;
            }
        }
        return $cars;
    }

    /** @return array{array<string, Item>, list<Difference>} */
    private static function races(array $answers, Picture $now): array
    {
        $items = [];
        $differences = [];
        foreach ($now->items as $key => $item) {
            if ($item->kind !== ItemKind::Race) {
                continue;
            }
            $answer = Reader::race($item, 0);
            $items[$key] = $item;
            if (isset($answers[$item->id])) {
                array_push($differences, ...Comparison::ofRaceAnswers($item->id, $answers[$item->id], $answer));
            } elseif (Comparison::wasCounted($answer)) {
                $differences[] = new Difference(DifferenceKind::Result, $key, 'counted, and not in the record');
            }
        }
        foreach ($answers as $id => $answer) {
            $key = ItemKind::Race->value . '/' . $id;
            if (!isset($items[$key]) && Comparison::wasCounted($answer)) {
                throw new RuntimeException("The lap count of $id is in the record, and is not in Redis now. Opening its review page brings it back.");
            }
        }
        return [$items, $differences];
    }
}
