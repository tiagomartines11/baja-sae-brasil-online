<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\ResultadoOficial;

use Baja\Api\Resultados\Endpoint;
use Baja\Premiacao\PlainText;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every format a result was ever saved in still opens, and gives the same.
 *
 * In formats/, <format>.<kind>.<id>.saved.json is a text exactly as the
 * database has it, made from the dev seed (the race: from RaceTest's), and
 * .read.json is what Reader makes of it. If a test here fails, the results of
 * past years would change or not open: change Reader, NEVER these files.
 *
 * The one reason to touch a .read.json: the API gets a new field, which Reader
 * fills in for old texts. Then only that field may be new in it.
 *
 * A new Item::FORMAT needs its own files, of each kind; the old ones stay.
 */
final class FormatsTest extends TestCase
{
    private const NOW_MS = 1_800_000_000_000;

    /** @return array<string, array{Item, array<string, mixed>}> */
    public static function saved(): array
    {
        $samples = [];
        foreach (glob(__DIR__ . '/formats/*.saved.json') as $file) {
            [$format, $kind, $id] = explode('.', basename($file));
            $item = new Item(ItemKind::from($kind), $id, 'Nome', (int) $format, (string) file_get_contents($file));
            $samples[basename($file)] = [$item, json_decode((string) file_get_contents(str_replace('.saved.', '.read.', $file)), true, 512, JSON_THROW_ON_ERROR)];
        }
        return $samples;
    }

    /** @return array<string, mixed> every answer that is made from the text */
    public static function read(Item $item): array
    {
        return match ($item->kind) {
            ItemKind::Table => ['with display' => Reader::table($item, true), 'without display' => Reader::table($item, false)],
            ItemKind::Bracket => ['bracket' => Reader::bracket($item)],
            ItemKind::Awards => ['awards' => self::withMarks(Reader::awards($item))],
            ItemKind::Race => [
                'corrida.php' => Reader::race($item, self::NOW_MS),
                'contagem_feed.php' => Reader::raceFeed($item, self::NOW_MS),
                'contagem_feed.php, ritmo' => Reader::racePaceHistory($item, self::NOW_MS),
            ],
        };
    }

    /** JSON does not show which strings are PlainText: here each one is {"PlainText": "..."}. */
    private static function withMarks(array $awards): array
    {
        array_walk_recursive($awards, static function (mixed &$value): void {
            $value = $value instanceof PlainText ? ['PlainText' => (string) $value] : $value;
        });
        return $awards;
    }

    #[DataProvider('saved')]
    public function testASavedTextGivesTheSameAnswers(Item $item, array $expected): void
    {
        $this->assertSame($expected, json_decode(Endpoint::encode(self::read($item)), true));
    }

    public function testEveryFormatHasASampleOfEveryKind(): void
    {
        $have = array_map(static fn(array $sample): string => $sample[0]->format . ' ' . $sample[0]->kind->value, self::saved());
        for ($format = 1; $format <= Item::FORMAT; $format++) {
            foreach (ItemKind::cases() as $kind) {
                $this->assertContains($format . ' ' . $kind->value, $have);
            }
        }
    }

    public function testAFormatOfTheFutureIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        Reader::table(new Item(ItemKind::Table, '26BR_GER', 'Geral', Item::FORMAT + 1, '{}'), true);
    }

    public function testAwardsThatDoNotSayWhatIsPlainTextAreRefused(): void
    {
        $category = ['config' => [], 'headers' => ['Equipe'], 'rows' => [['Equipe' => '<b>']], 'teams' => [1], 'error' => null];
        $this->expectException(RuntimeException::class);
        Reader::awards(Item::of(ItemKind::Awards, '26BR_PRE', 'Premiação', ['categories' => [$category]]));
    }

    public function testATextIsReadOnlyAsWhatItIs(): void
    {
        $this->expectException(RuntimeException::class);
        Reader::bracket(new Item(ItemKind::Table, '26BR_GER', 'Geral', 1, '{}'));
    }
}
