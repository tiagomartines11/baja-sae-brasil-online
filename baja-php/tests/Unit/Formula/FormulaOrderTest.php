<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Formula;

use Baja\Formula\FormulaOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The order in which the formulas of one stage are calculated (BAJAAPP-128).
 *
 * BACKGROUND
 *
 * A prova has formulas in three places: "vars", "min_max" and "pontos". Each
 * formula has a name, and other formulas can use its value by writing "$"
 * and the name: "TOTAL": "$SOMA - 5" uses the formula SOMA.
 *
 * For that to work, SOMA has to be calculated before TOTAL. The site used to
 * go by the names (alphabetical order), so this only worked by luck. Now
 * FormulaOrder reads the formulas first, sees who uses whom, and gives an
 * order in which it always works.
 *
 * HOW TO READ THESE TESTS
 *
 * Each test gives a few formulas, in their old order, and checks the new
 * order of their names. assertSame(expected, actual) fails, showing both,
 * when they differ. Nothing is calculated here, and no database is needed.
 * What the points become is tested in FormulaOrderPointsTest, next to this
 * file.
 *
 * Run only this file with:
 *     vendor/bin/phpunit tests/Unit/Formula/FormulaOrderTest.php
 */
final class FormulaOrderTest extends TestCase
{
    /**
     * @param array<string, mixed> $formulas in the old order
     * @param list<string>         $expected the names, in the new order
     */
    #[DataProvider('orders')]
    public function testTheOrder(array $formulas, array $expected): void
    {
        $this->assertSame($expected, FormulaOrder::of($formulas)->names);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function orders(): iterable
    {
        yield 'no formulas at all' => [[], []];

        yield 'nobody uses anybody: the old order stays' => [
            ['C' => '1', 'A' => '$NOTA', 'B' => '3'],
            ['C', 'A', 'B'],
        ];

        yield 'already right: nothing moves' => [
            ['A' => '1', 'B' => '$A', 'C' => '$B'],
            ['A', 'B', 'C'],
        ];

        yield 'A uses B: B comes first' => [
            ['A' => '$B + 1', 'B' => '2'],
            ['B', 'A'],
        ];

        yield 'a chain of three, written in the worst order' => [
            ['A' => '$B', 'B' => '$C', 'C' => '1'],
            ['C', 'B', 'A'],
        ];

        yield 'only what is needed moves: M, N and Z stay in place' => [
            ['M' => '1', 'A' => '$X', 'N' => '1', 'X' => '1', 'Z' => '1'],
            ['M', 'X', 'A', 'N', 'Z'],
        ];

        yield 'two formulas use the same one: it is calculated once, before both' => [
            ['A' => '$C', 'B' => '$C', 'C' => '1'],
            ['C', 'A', 'B'],
        ];

        yield 'its own name is not waited for' => [
            ['PEN' => '$PEN * 2', 'B' => '1'],
            ['PEN', 'B'],
        ];

        yield 'a circle keeps the old order' => [
            ['A' => '$B', 'B' => '$A'],
            ['A', 'B'],
        ];

        // A, B and C go round in a circle. A also uses X, which comes first;
        // and D uses A, so D comes after.
        yield 'around a circle, the rule still works' => [
            ['D' => '$A', 'A' => '$B + $X', 'B' => '$C', 'C' => '$A', 'X' => '1'],
            ['X', 'A', 'B', 'C', 'D'],
        ];

        // Z uses B, which is in a circle with A and C. The whole circle goes
        // before Z, and inside it A is still before B, as it was.
        yield 'a circle is moved whole' => [
            ['Z' => '$B', 'A' => '$B', 'B' => '$C', 'C' => '$A'],
            ['A', 'B', 'C', 'Z'],
        ];

        // Nobody knows what B uses: it may use A. So it is not brought
        // forward, even though A uses it.
        yield 'a formula that cannot be read stays where it is' => [
            ['A' => '$B', 'B' => 'ROUND($A', 'C' => '1'],
            ['A', 'B', 'C'],
        ];

        // A tournament's prova has an object where a formula goes.
        yield 'something that is not even text stays where it is' => [
            ['A' => '1', 'SPR_PTS' => (object)['x' => 1], 'B' => '$SPR_PTS'],
            ['A', 'SPR_PTS', 'B'],
        ];

        yield 'numbers can be formulas, and be used' => [
            ['A' => '$MAXIMO', 'MAXIMO' => 30],
            ['MAXIMO', 'A'],
        ];
    }

    /** "pontos" start from the alphabetical order, whatever order they are written in. */
    public function testPontosStartFromTheAlphabeticalOrder(): void
    {
        $this->assertSame(['A', 'B', 'C'], FormulaOrder::ofPontos(['C' => '1', 'A' => '1', 'B' => '1'])->names);
        $this->assertSame(['C', 'A', 'B'], FormulaOrder::ofPontos(['C' => '1', 'B' => '1', 'A' => '$C'])->names);
    }

    /** The circles are named, for the messages. Its own name is not a circle. */
    public function testTheCirclesAreNamed(): void
    {
        $order = FormulaOrder::of(['A' => '$C', 'B' => '$A', 'C' => '$B', 'D' => '$A', 'P' => '$Q', 'Q' => '$P', 'S' => '$S']);

        $this->assertSame([['A', 'B', 'C'], ['P', 'Q']], $order->circles);
        $this->assertSame(['A', 'B', 'C'], $order->circleOf('B'));
        $this->assertNull($order->circleOf('D'), 'D uses the circle, but nobody in the circle uses D.');
        $this->assertNull($order->circleOf('S'));
    }

    /** uses(): the others it can read, which leaves out itself and its circle. */
    public function testWhatAFormulaCanUse(): void
    {
        $order = FormulaOrder::of(['A' => '$B + $C + $A + $NOTA', 'B' => '$A', 'C' => '1']);

        $this->assertSame(['C'], $order->uses('A'));
        $this->assertSame([], $order->uses('B'));
    }

    /** The ones that cannot be read are listed, and are not called a circle. */
    public function testUnreadableFormulasAreListed(): void
    {
        $order = FormulaOrder::of(['A' => '$B', 'B' => 'ROUND(']);

        $this->assertSame(['B'], $order->unreadable);
        $this->assertSame([], $order->circles);
    }
}
