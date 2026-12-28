<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Formula\Allowlist;
use Baja\Formula\SafeEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The prova editor offers formulas that are ready to use (BAJAAPP-35): the
 * best attempt, points in proportion to the best car, and so on. The browser
 * writes them; what they are worth is worked out by the server.
 *
 * tests/fixtures/ready-formulas.json has each formula and some cars. A car is
 * a list of values: T is its time, and Tmin and Tmax are the lowest and the
 * highest time of all cars. Here the server's own engine works each one out.
 * That the browser writes exactly these formulas is tested in
 * baja-web/src/lib/screens/configurar/readyFormulas.spec.ts.
 *
 * The promises: a car without a value gets no points, 9999 ("did not
 * finish") gets none either, and nothing is divided by zero, which would
 * leave the car without a result.
 */
final class ReadyFormulasTest extends TestCase
{
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/ready-formulas.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string|int|float|null}> */
    public static function cars(): iterable
    {
        foreach (self::fixture()['cases'] as $case) {
            foreach ($case['cars'] as $car) {
                yield $case['why'] . ': ' . json_encode($car['values'], JSON_UNESCAPED_UNICODE) => [$case['formula'], $car['values'], $car['result']];
            }
        }
    }

    #[DataProvider('cars')]
    public function testEachCarGetsWhatItShould(string $formula, array $values, string|int|float|null $expected): void
    {
        // Every value is there, as in a real car: an empty field is null.
        $result = (new SafeEngine())->evaluate($values, $formula);

        if (is_string($expected) || $expected === null) {
            $this->assertSame($expected, $result);
        } else {
            $this->assertIsNumeric($result);
            $this->assertEqualsWithDelta($expected, $result, 1e-9);
        }
    }

    /** The buttons under a formula insert these functions. One the server refuses would be a trap. */
    public function testTheServerKnowsEveryFunctionTheEditorOffers(): void
    {
        foreach (self::fixture()['functions'] as $function) {
            $this->assertTrue(Allowlist::isFunction($function), $function);
        }
    }
}
