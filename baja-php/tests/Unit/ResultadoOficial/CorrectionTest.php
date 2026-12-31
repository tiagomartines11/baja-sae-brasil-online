<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\ResultadoOficial;

use Baja\ResultadoOficial\Correction;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The date of "corrigido em", and how many texts are opened to find it. */
final class CorrectionTest extends TestCase
{
    /** A bracket's text: its winner, and something that is only a time. */
    private static function item(int $winner, int $changedAt): Item
    {
        return Item::of(ItemKind::Bracket, '26BR_SPR', 'Chave', ['updated_at_ms' => $changedAt, 'rounds' => [['winner' => $winner]]]);
    }

    /** @return array<string, array{list<?array{int, int}>, ?int, int}> each version's winner and time; the version of the date; texts opened */
    public static function histories(): array
    {
        return [
            'one version' => [[[7, 1]], null, 0],
            'the same text' => [[[7, 1], [7, 1]], null, 0],
            'only a time' => [[[7, 1], [7, 2]], null, 2],
            'corrected' => [[[7, 1], [5, 2]], 2, 2],
            'corrected, and then the same' => [[[7, 1], [5, 2], [5, 2], [5, 3]], 2, 5],
            'back to the first' => [[[7, 1], [5, 1], [7, 1]], 3, 2],
            'new in the second version' => [[null, [7, 1]], 2, 0],
        ];
    }

    #[DataProvider('histories')]
    public function testTheLastVersionThatChangedWhatIsRead(array $saved, ?int $expected, int $texts): void
    {
        $items = array_map(static fn(?array $text): ?Item => $text === null ? null : self::item(...$text), $saved);
        $versions = array_map(static fn(?Item $item, int $i): array => [
            'versao' => $i + 1, 'criado_em_ms' => $i + 1, 'formato' => $item?->format, 'sha256' => $item?->sha256(),
        ], $items, array_keys($items));
        $asked = [];
        $found = Correction::lastAtMs($versions, static function (array $version) use ($items, &$asked): Item {
            $asked[] = $version['versao'];
            return $items[$version['versao'] - 1];
        });
        $this->assertSame($expected, $found);
        // SavedResult opens a text only once.
        $this->assertLessThanOrEqual($texts, count(array_unique($asked)));
    }

    public function testAnotherLastDigitIsNotACorrectionAndAnEmptyCellIs(): void
    {
        $with = static fn(mixed $value): Item => Item::of(ItemKind::Bracket, '26BR_SPR', 'Chave', ['value' => $value]);
        $this->assertTrue(Correction::readTheSame($with(252.4), $with(252.39999999999998)));
        $this->assertTrue(Correction::readTheSame($with(10), $with(10.0)));
        $this->assertFalse(Correction::readTheSame($with(0), $with(null)));
        $this->assertFalse(Correction::readTheSame($with(252.4), $with(252.41)));
    }
}
