<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Formula\SafeEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The resultado editor offers columns that are ready to use (BAJAAPP-35): the
 * attempts with the best one in bold, points, a sum. As with the ready-made
 * formulas (ReadyFormulasTest), the browser writes them and the server works
 * them out, from one shared list: tests/fixtures/ready-columns.json.
 *
 * A column has "val", the formula of what it shows, and may have "highlight":
 * the line with that same value is the bold one. In a repeated column {n} is
 * the number of the line; here it is always the first one.
 */
final class ReadyColumnsTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, mixed}> */
    public static function formulas(): iterable
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/ready-columns.json'), true, 512, JSON_THROW_ON_ERROR)['cases'];
        foreach ($cases as $case) {
            foreach ($case['cars'] as $car) {
                foreach (array_intersect(['val', 'highlight'], array_keys($car)) as $setting) {
                    yield "{$case['why']}, $setting: " . json_encode($car['values']) => [str_replace('{n}', '1', $case['column'][$setting]), $car['values'], $car[$setting]];
                }
            }
        }
    }

    #[DataProvider('formulas')]
    public function testEachCarShowsWhatItShould(string $formula, array $values, mixed $expected): void
    {
        $result = (new SafeEngine())->evaluate($values, $formula);

        is_string($expected) || $expected === null ? $this->assertSame($expected, $result) : $this->assertEqualsWithDelta($expected, $result, 1e-9);
    }
}
