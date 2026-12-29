<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\CarSteps;
use Baja\Model\Equipe;
use Baja\Model\Input;
use Baja\Model\Prova;
use PHPUnit\Framework\TestCase;

/**
 * One car's calculation, step by step (BAJAAPP-35).
 *
 * The prova editor shows how a car gets its points: each formula, the numbers
 * it used and what it gave. The example here is a small prova:
 *
 *     the judge types   T1 and T2 (two times) and PEN (penalties)
 *     vars              FINAL  = MELHOR + PEN      MELHOR = the lower time
 *     min_max           F      = FINAL
 *     pontos            PTS    = 100 * Fmin / F
 *
 * MELHOR is written after FINAL on purpose. FINAL needs it, so the site works
 * MELHOR out first, and the steps must be in that order.
 *
 * No database is used:
 *     vendor/bin/phpunit tests/Unit/Configuracao/CarStepsTest.php
 */
final class CarStepsTest extends TestCase
{
    private const PARAMS = [
        'inputs' => [
            ['code' => 'T1', 'name' => 'Tempo 1', 'type' => 'number'],
            ['code' => 'T2', 'name' => 'Tempo 2', 'type' => 'number'],
            ['code' => 'PEN', 'name' => 'Penalidades', 'type' => 'number'],
        ],
        'vars' => ['FINAL' => '$MELHOR + $PEN', 'MELHOR' => 'MIN($T1, $T2)'],
        'min_max' => ['F' => '$FINAL'],
        'pontos' => ['PTS' => '100 * $Fmin / $F'],
    ];

    /** The model classes need the names of the tables. No connection is made. */
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/src/loadDatabase.php';
    }

    /** Each step has the numbers it read, and a step can read what an earlier one gave. */
    public function testEachStepSaysWhatItReadAndWhatItGave(): void
    {
        $car = self::car(['T1' => 12, 'T2' => 10, 'PEN' => 6]);

        $this->assertSame([
            ['group' => 'vars', 'name' => 'MELHOR', 'formula' => 'MIN($T1, $T2)', 'values' => ['T1' => 12, 'T2' => 10], 'result' => 10, 'failed' => false],
            ['group' => 'vars', 'name' => 'FINAL', 'formula' => '$MELHOR + $PEN', 'values' => ['MELHOR' => 10, 'PEN' => 6], 'result' => 16, 'failed' => false],
            ['group' => 'min_max', 'name' => 'F', 'formula' => '$FINAL', 'values' => ['FINAL' => 16], 'result' => 16, 'failed' => false],
        ], self::without('given', CarSteps::vars($car)));

        // The best car of the event took 8.
        $car->getProva()->setTotals((object) ['Fmin' => 8]);

        $this->assertSame([
            ['group' => 'pontos', 'name' => 'PTS', 'formula' => '100 * $Fmin / $F', 'values' => ['Fmin' => 8, 'F' => 16], 'result' => 50, 'failed' => false],
        ], self::without('given', $points = CarSteps::points($car)));
        $this->assertSame(['T1' => 12, 'T2' => 10, 'PEN' => 6, 'FINAL' => 16, 'MELHOR' => 10, 'F' => 16, 'Fmin' => 8], $points[0]['given'], 'everything it could have read');
    }

    /** For the other cars only what came out matters. */
    public function testWithoutTheValues(): void
    {
        [$full, $short] = [CarSteps::vars(self::car(['T1' => 12, 'T2' => 10, 'PEN' => 6])), CarSteps::vars(self::car(['T1' => 12, 'T2' => 10, 'PEN' => 6]), withValues: false)];

        $this->assertSame(array_column($full, 'result', 'name'), array_column($short, 'result', 'name'));
        $this->assertSame([[], [], []], array_column($short, 'values'));
    }

    private static function without(string $key, array $steps): array
    {
        return array_map(static fn(array $step): array => array_diff_key($step, [$key => true]), $steps);
    }

    /** The steps are the real calculation: the car ends with the same values as after a save. */
    public function testTheCarEndsAsAfterASave(): void
    {
        $dados = ['T1' => 12.5, 'T2' => 10, 'PEN' => 3];
        [$steps, $save] = [self::car($dados), self::car($dados)];
        foreach ([$steps, $save] as $car) {
            $car->getProva()->setTotals((object) ['Fmin' => 8]);
        }

        CarSteps::vars($steps);
        CarSteps::points($steps);
        $save->updateVars();
        $save->updatePontos();

        $this->assertEquals($save->getVars(), $steps->getVars());
        $this->assertEquals($save->getPontos(), $steps->getPontos());
    }

    /** A formula that breaks (here, a division by zero) is marked, and the others go on. */
    public function testAFormulaThatBreaksIsMarked(): void
    {
        $car = self::car(['T1' => 0, 'T2' => 0, 'PEN' => 0]);
        CarSteps::vars($car);
        $car->getProva()->setTotals((object) ['Fmin' => 8]);

        $step = CarSteps::points($car)[0];

        $this->assertTrue($step['failed']);
        $this->assertNull($step['result']);
        $this->assertSame(['Fmin' => 8, 'F' => 0], $step['values'], 'the numbers show why');
    }

    /** A name that nothing gives is shown as empty, not left out. */
    public function testAMissingValueIsEmpty(): void
    {
        $steps = CarSteps::vars(self::car(['T1' => 12, 'T2' => 10]));

        $this->assertSame(['MELHOR' => 10, 'PEN' => null], $steps[1]['values']);
    }

    /** A disqualified car gets no points, so there are no steps to show for them. */
    public function testADisqualifiedCarHasNoPointsToWorkOut(): void
    {
        $car = self::car(['T1' => 12, 'T2' => 10, 'PEN' => 0], isDisqualified: true);

        $this->assertCount(3, CarSteps::vars($car));
        $this->assertSame([], CarSteps::points($car));
    }

    private static function car(array $dados, bool $isDisqualified = false): Input
    {
        $prova = new Prova();
        $prova->setEventoId('99TS');
        $prova->setProvaId('PAS');
        $prova->setParams(self::PARAMS);
        $team = new Equipe();
        $team->setEventoId('99TS');
        $team->setEquipeId(12);
        $team->setDesclassificado($isDisqualified);
        $car = new Input();
        $car->setEventoId('99TS');
        $car->setEquipeId(12);
        $car->setProva($prova);
        $car->setEquipe($team);
        $car->setDados($dados);
        return $car;
    }
}
