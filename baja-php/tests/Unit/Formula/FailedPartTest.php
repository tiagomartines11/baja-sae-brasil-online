<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Formula;

use Baja\Formula\FailedPart;
use Baja\Formula\FailureEngine;
use Baja\Formula\SafeEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A formula can be written right and still fail when it runs: "$A / $B" for a
 * car whose $B is zero. The prova editor marks the part that failed
 * (BAJAAPP-35). These tests run a formula with the values of one car and ask
 * which part that was.
 *
 *     vendor/bin/phpunit tests/Unit/Formula/FailedPartTest.php
 */
final class FailedPartTest extends TestCase
{
    /** The formula, the car's values, and the part that should be marked. Null: nothing failed. */
    public static function formulas(): array
    {
        return [
            'the divisor, not all of the division' => ['10 + 60 * $A / ($B - $C)', ['A' => 1, 'B' => 2, 'C' => 2], '($B - $C)'],
            'the rest of a division' => ['$A % $B', ['A' => 1, 'B' => 0], '$B'],
            'the second of two divisions' => ['1 / $A + 1 / $B', ['A' => 1, 'B' => 0], '$B'],
            'inside functions' => ['ROUND(MAX(1, 5 / $B), 2)', ['B' => 0], '$B'],
            'a list with nothing in it' => ['1 + max([])', [], 'max([])'],
            'a text in a sum' => ['$A . (\'<b>\' + 1.5)', ['A' => 1], "('<b>' + 1.5)"],
            'a name without its $' => ['$A ? SPOILERS2 : 1', ['A' => 1], 'SPOILERS2'],
            'only the side that ran' => ['$A ? 1 / $B : 2 / $C', ['A' => 0, 'B' => 0, 'C' => 0], '$C'],
            'only what && needed' => ['$A && 1 / $B', ['A' => 1, 'B' => 0], '$B'],
            'after a ?? that found nothing' => ['$A ?? 1 / $B', ['B' => 0], '$B'],
            'with accents before it' => ['$Segurança + 1 / $B', ['Segurança' => 1, 'B' => 0], '$B'],
            'the side that did not run cannot fail' => ['$A ? 1 : 2 / $C', ['A' => 1, 'C' => 0], null],
            'it cannot be read, so it never ran' => ['1 / (', [], null],
        ];
    }

    #[DataProvider('formulas')]
    public function testThePartThatFailed(string $formula, array $values, ?string $expected): void
    {
        $part = FailedPart::of($values, $formula);

        $this->assertSame($expected, $part === null ? null : substr($formula, $part[0], $part[1] - $part[0]));
    }

    /** The notes are taken beside the calculation: the same values and the same errors come out of it. */
    public function testListeningChangesNothing(): void
    {
        $engine = new FailureEngine(new SafeEngine());

        $this->assertSame(2.5, $engine->evaluate(['A' => 5], '$A / 2'));
        try {
            $engine->evaluate(['A' => 0], '2 / $A');
            $this->fail('a division by zero must still fail');
        } catch (Throwable $error) {
            $this->assertSame('Division by zero', $error->getMessage());
        }
        $this->assertSame([4, 6], $engine->partOf('2 / $A', 'DivisionByZeroError: Division by zero'));
        $this->assertNull($engine->partOf('2 / $A', 'TypeError: another one'));
    }
}
