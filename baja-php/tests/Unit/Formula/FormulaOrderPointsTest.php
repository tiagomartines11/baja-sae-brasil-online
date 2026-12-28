<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Formula;

use Baja\Formula\EvalEngine;
use Baja\Formula\FormulaEngine;
use Baja\Formula\SafeEngine;
use Baja\Model\Equipe;
use Baja\Model\Input;
use Baja\Model\Prova;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a car gets when one formula uses another (BAJAAPP-128).
 *
 * BACKGROUND
 *
 * What the judges type for a car ("dados") goes through the prova's
 * formulas: first the "vars", then the "min_max", and at the end the
 * "pontos". Inside each of these, a formula that uses another one is now
 * calculated after it. Before, the names decided, and a formula that came
 * too early read an empty value, with no error: the points were just wrong.
 *
 * HOW THESE TESTS WORK
 *
 * One car and one prova are made in memory, as PHP objects that are never
 * saved: no database is needed. Each test runs the site's own calculation
 * (Input::updateVars() and updatePontos()) and looks at the values. Each one
 * runs twice, once per formula engine: "eval", which the site uses today,
 * and "safe", which will replace it.
 *
 * In every "wrong order" test the names are chosen so that the old order,
 * alphabetical, would calculate them the wrong way round.
 *
 * Run only this file with:
 *     vendor/bin/phpunit tests/Unit/Formula/FormulaOrderPointsTest.php
 */
final class FormulaOrderPointsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Linking objects (an input to its prova) needs Propel's description
        // of the tables. Loading it reads PHP files only; it does not connect.
        require_once dirname(__DIR__, 3) . '/src/loadDatabase.php';
    }

    protected function tearDown(): void
    {
        Input::setFormulaEngine(null);  // back to the configured engine
    }

    /** @return iterable<string, array{FormulaEngine}> */
    public static function engines(): iterable
    {
        yield 'eval' => [new EvalEngine()];
        yield 'safe' => [new SafeEngine()];
    }

    /** vars: A needs B. Before, no var could use another one. */
    #[DataProvider('engines')]
    public function testVarsCanUseEachOther(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"vars": {"A": "$B * 10", "B": "$NOTA + 1"}}', ['NOTA' => 4]);

        $this->assertSame(['A' => 50, 'B' => 5], (array)$car->getVars());
    }

    /** min_max: A needs B. They also still see the vars. */
    #[DataProvider('engines')]
    public function testMinMaxInTheWrongOrder(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"vars": {"V": "$NOTA"}, "min_max": {"A": "$B * 10", "B": "$V + 1"}}', ['NOTA' => 4]);

        $this->assertSame(['V' => 4, 'A' => 50, 'B' => 5], (array)$car->getVars());
    }

    /** pontos: A_PTS needs B_PTS. */
    #[DataProvider('engines')]
    public function testPontosInTheWrongOrder(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"pontos": {"A_PTS": "$B_PTS * 10", "B_PTS": "$NOTA + 1"}}', ['NOTA' => 4]);

        $this->assertSame(['A_PTS' => 50, 'B_PTS' => 5], (array)$car->getPontos());
    }

    /** A chain of three, in each of the three places: A needs B, which needs C. */
    #[DataProvider('engines')]
    public function testAChainOfThree(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{
            "vars":    {"VA": "$VB + 1", "VB": "$VC + 1", "VC": "$NOTA"},
            "min_max": {"MA": "$MB + 1", "MB": "$MC + 1", "MC": "$VA"},
            "pontos":  {"PA": "$PB + 1", "PB": "$PC + 1", "PC": "$MA"}
        }', ['NOTA' => 10]);

        $this->assertSame(['VA' => 12, 'VB' => 11, 'VC' => 10, 'MA' => 14, 'MB' => 13, 'MC' => 12], (array)$car->getVars());
        $this->assertSame(['PA' => 16, 'PB' => 15, 'PC' => 14], (array)$car->getPontos());
    }

    /**
     * A circle: A needs B and B needs A. Nothing stops, and each reads what
     * it read before. In pontos, A comes first and finds B empty (empty + 1
     * is 1), then B finds A ready. The rest of the prova is not affected.
     */
    #[DataProvider('engines')]
    public function testACircleGivesWhatItGaveBefore(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"pontos": {"A": "$B + 1", "B": "$A + 1", "C": "$D", "D": "$NOTA"}}', ['NOTA' => 4]);

        $this->assertSame(['A' => 1, 'B' => 2, 'C' => 4, 'D' => 4], (array)$car->getPontos());
    }

    /** A circle in vars: these never saw each other, and still do not. */
    #[DataProvider('engines')]
    public function testACircleInVars(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"vars": {"A": "$B + 1", "B": "$A + 1"}}', []);

        $this->assertSame(['A' => 1, 'B' => 1], (array)$car->getVars());
    }

    /**
     * A formula that uses its own name reads the input field, or the value
     * from an earlier stage, with that name. The penalty provas of 24NE and
     * 25NE do this. Nothing changes for them.
     */
    #[DataProvider('engines')]
    public function testItsOwnNameIsTheInputField(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{
            "vars":    {"T": "$T * 2"},
            "min_max": {"T": "$T + 1"},
            "pontos":  {"PEN": "0 - $PEN", "T": "$T"}
        }', ['T' => 5, 'PEN' => 30]);

        $this->assertSame(['T' => 11], (array)$car->getVars(), 'the var gives 10, then the min_max of the same name 11');
        $this->assertSame(['PEN' => -30, 'T' => 11], (array)$car->getPontos());
    }

    /** With no input field of that name, its own name is empty: empty + 1 is 1. */
    #[DataProvider('engines')]
    public function testItsOwnNameWithNothingBehindIt(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"pontos": {"N": "$N + 1"}}', []);

        $this->assertSame(['N' => 1], (array)$car->getPontos());
    }

    /** One formula with a typing error gives empty, and the others are still calculated. */
    #[DataProvider('engines')]
    public function testAFormulaThatCannotBeReadStopsNothing(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"pontos": {"A": "$Z", "ERRO": "ROUND($A", "Z": "$NOTA"}}', ['NOTA' => 4]);

        $this->assertSame(['A' => 4, 'ERRO' => null, 'Z' => 4], (array)$car->getPontos());
    }

    /**
     * The notification "Pontuação Publicada" shows the FIRST value of the
     * pontos. That is still the first in alphabetical order, A_PTS, even
     * though B_PTS is now calculated before it.
     */
    #[DataProvider('engines')]
    public function testTheNotificationStillShowsTheFirstInAlphabeticalOrder(FormulaEngine $engine): void
    {
        $car = self::calculate($engine, '{"pontos": {"B_PTS": "$NOTA", "A_PTS": "$B_PTS * 10"}}', ['NOTA' => 4]);

        // As juiz/save_entry.php takes it.
        $this->assertSame(40, array_values((array)$car->getPontos())[0]);
    }

    /** A disqualified car's points are not calculated: they stay as they were. */
    public function testADisqualifiedCarKeepsItsPoints(): void
    {
        $car = self::calculate(new SafeEngine(), '{"pontos": {"A": "$B", "B": "1"}}', [], disqualified: true);

        $this->assertSame(['A' => 7], (array)$car->getPontos());
    }

    private static function calculate(FormulaEngine $engine, string $params, array $dados, bool $disqualified = false): Input
    {
        Input::setFormulaEngine($engine);
        $prova = new Prova();
        $prova->setEventoId('99TS');
        $prova->setProvaId('ORD');
        $prova->setParams(json_decode($params, flags: JSON_THROW_ON_ERROR));
        $prova->setTotals((object)[]);
        $team = new Equipe();
        $team->setEventoId('99TS');
        $team->setEquipeId(1);
        $team->setDesclassificado($disqualified);
        $car = new Input();
        $car->setEquipe($team);
        $car->setProva($prova);
        $car->setDados((object)$dados);
        $car->setPontos(['A' => 7]);

        $car->updateVars();
        $car->updatePontos();
        return $car;
    }
}
