<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\ResultsCheck;

use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\ResultsCheck\Finding;
use Baja\ResultsCheck\UnknownVariables;
use Baja\Tests\Unit\Results\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The config check's "Unknown variables": a formula that reads a variable
 * nothing gives it, which is almost always a typo.
 *
 * HOW TO READ THESE TESTS
 *
 * Each method whose name starts with "test" is one small experiment: a
 * made-up config and teams, then the list of what the check says, one
 * line per variable as "where | what". assertSame(expected, actual) fails,
 * showing both, when they differ.
 *
 * BACKGROUND
 *
 * A formula reads variables: "$P1 + $P2". When a name is wrong ($ACEmin
 * for $ACE_MIN), PHP does not complain: the variable is just empty, the
 * cell shows nothing or the points come out wrong. The new formula engine
 * reads a formula without running it, and so can list its variables
 * (Formula\Syntax\ParsedFormula). This check compares that list with what
 * exists at that place in the config. Nothing is run, nothing is fixed.
 *
 * Run only this file with:
 *     vendor/bin/phpunit tests/Unit/ResultsCheck/UnknownVariablesTest.php
 */
final class UnknownVariablesTest extends TestCase
{
    // ---- Resultados ----

    /** A name no team has and no prova names is reported, with a hint when only its case differs. */
    public function testATypoInAResultado(): void
    {
        $this->assertSame(
            [
                'column "Total" val | $Ace_pts is given by nothing here, so it is empty for every team (there is $ACE_PTS; names care about case)',
                'column "Total" val | $VELPTS is given by nothing here, so it is empty for every team',
            ],
            self::resultado('{"colunas": [{"header": "Total", "val": "$ACE_PTS + $Ace_pts + $VELPTS"}]}', [Fixtures::team(1, ['ACE_PTS' => 10])]),
        );
    }

    /** Team variables (R7), the inputs' fields, a run's fields, and the columns to the left are all known. */
    public function testWhatAResultadoKnows(): void
    {
        $colunas = '{"colunas": [
            {"header": "Pontos", "val": "$P"},
            {"header": "Total", "val": "$Pontos + $NUM . $EQUIPE . $ESCOLA . $ESTADO . $TEAM_ID . $DESCLASSIFICADO + $T"}
        ], "tiebreak": "$Total"}';
        $teams = [Fixtures::team(1, ['P' => 1, 'entries' => [['T' => 5]]])];

        $this->assertSame([], self::resultado($colunas, $teams));
    }

    /** A column to the right is still empty when this one is worked out (R1). */
    public function testAColumnToTheRight(): void
    {
        $this->assertSame(
            ['column "Pontos" val | $Bonus is a column at or to the right of this one: columns are worked out left to right, so here it is still empty'],
            self::resultado('{"colunas": [{"header": "Pontos", "val": "$P + $Bonus"}, {"header": "Bonus", "val": "1"}]}', [Fixtures::team(1, ['P' => 1])]),
        );
    }

    /**
     * A prova that names a variable gives it, even when no team has it: a
     * penalty prova where nobody got a penalty has no row at all.
     */
    public function testAVariableAProvaNamesIsKnown(): void
    {
        $this->assertSame([], self::resultado('{"colunas": [{"header": "Pen", "val": "ROUND($PENPTS, 2)"}]}', [Fixtures::team(1, ['P' => 1])], ['PENPTS' => true]));
    }

    /** A formula that cannot be read is left out: its error is reported elsewhere. */
    public function testAnUnreadableFormulaIsLeftOut(): void
    {
        $this->assertSame([], self::resultado('{"colunas": [{"header": "X", "val": "ROUND($TYPO"}]}', [Fixtures::team(1, [])]));
    }

    // ---- Provas ----

    /**
     * vars see the input fields and other vars; min_max also the vars; pontos
     * also the totals. The order of the names does not matter (BAJAAPP-128):
     * A_PTS uses B_PTS, and that is fine.
     */
    public function testWhatAProvaKnowsAtEachStep(): void
    {
        $params = [
            'inputs' => [['code' => 'T1', 'name' => 'T1', 'type' => 'number'], ['code' => 'T2', 'name' => 'T2', 'type' => 'number']],
            'vars' => ['A' => '$T + 1', 'T' => 'min($T1, $T2)', 'BAD' => '$TF + $A_PTS'],
            'min_max' => ['A2' => '$TF', 'TF' => '$T < 9999 ? $T : null', 'BAD2' => '$TFmin'],
            'pontos' => ['A_PTS' => '$TFmin / $TF * 100 + $Tavg + $B_PTS', 'B_PTS' => '$TFcount + $T1'],
        ];

        $this->assertSame([
            'vars.BAD | $TF is a min_max: they are worked out after the vars, so here it is empty',
            'vars.BAD | $A_PTS is given by nothing here, so it is empty for every team',
            'min_max.BAD2 | $TFmin is given by nothing here, so it is empty for every team',
            'pontos.A_PTS | $Tavg is given by nothing here, so it is empty for every team',
        ], self::prova($params, [['T1' => 10, 'T2' => 12]]));
    }

    /**
     * The name that was probably meant, for the editor to offer: a few letters
     * apart, and only one of them. $T_7 could be $T_1 or $T_2; it gets none.
     */
    public function testTheClosestName(): void
    {
        $prova = new Prova();
        $prova->setParams(json_decode(json_encode([
            'inputs' => array_map(static fn(string $code): array => ['code' => $code, 'name' => $code, 'type' => 'number'], ['VEL', 'T_1', 'T_2', 'D']),
            'min_max' => ['VEL_MIN' => '$VEL'],
            'pontos' => ['P' => '$VELL + $vel + $T_7 + $E + $VEL_MNmax + $NADA'],
        ])));

        $closest = [];
        foreach (UnknownVariables::ofProva($prova, []) as $finding) {
            $closest[$finding->facts['variable']] = $finding->facts['closest'];
        }

        $this->assertSame(['VELL' => 'VEL', 'vel' => 'VEL', 'T_7' => null, 'E' => null, 'VEL_MNmax' => 'VEL_MINmax', 'NADA' => null], $closest);
    }

    /**
     * Formulas that need each other cannot both be first. In pontos, A is
     * worked out before B, as always, so only A finds the other one empty.
     * In vars neither sees the other. The message names the whole circle.
     */
    public function testACircleIsReported(): void
    {
        $this->assertSame([
            'pontos.A | $B and this formula need each other ($A, $B go round in a circle), so neither can be first, and here it is empty',
        ], self::prova(['pontos' => ['A' => '$B', 'B' => '$A']], []));

        $this->assertSame([
            'vars.A | $B and this formula need each other ($A, $B, $C go round in a circle), so neither can be first, and here it is empty',
            'vars.B | $C and this formula need each other ($A, $B, $C go round in a circle), so neither can be first, and here it is empty',
            'vars.C | $A and this formula need each other ($A, $B, $C go round in a circle), so neither can be first, and here it is empty',
        ], self::prova(['vars' => ['A' => '$B', 'B' => '$C', 'C' => '$A']], []));
    }

    /** Its own name is the input field of that name (nothing to report), or else empty. */
    public function testAFormulaThatUsesItsOwnName(): void
    {
        $params = ['inputs' => [['code' => 'PEN', 'name' => 'Pen', 'type' => 'number']], 'pontos' => ['PEN' => '0 - $PEN', 'X' => '$X']];

        $this->assertSame([
            'pontos.X | $X is this formula itself: it has no value yet while it is worked out, so here it is empty',
        ], self::prova($params, []));
    }

    /** B has a typing error, so nobody knows what it uses, and it is not brought before A. */
    public function testAFormulaThatCannotBeReadIsNotBroughtForward(): void
    {
        $this->assertSame([
            'pontos.A | $B is worked out after this one: a pontos formula that cannot be read keeps its old place, since nothing is known about what it uses, so here it is empty',
        ], self::prova(['pontos' => ['A' => '$B', 'B' => 'ROUND(']], []));
    }

    /** A rolling prova's entries carry their time ($ts), written by the site, not by an input. */
    public function testRollingEntriesHaveATime(): void
    {
        $params = ['type' => 'rolling', 'inputs' => [['code' => 'PENA', 'name' => 'Pena', 'type' => 'number']], 'vars' => ['H' => 'date("H:i", $ts) . $PENA']];

        $this->assertSame([], self::prova($params, []));
    }

    /**
     * "posicoes" (BAJAAPP-102) names are variables: the pontos can read
     * them ($COL, $P_TRA). The "valor" of a position sees the input fields,
     * the vars and the min_max, but not the Totais, nor another position.
     */
    public function testPositionsAreVariablesForThePontos(): void
    {
        $params = [
            'inputs' => [['code' => 'NOTA', 'name' => 'Nota', 'type' => 'number']],
            'min_max' => ['M' => '$NOTA'],
            'posicoes' => [
                'COL' => ['valor' => '$M', 'desempate' => '$NOTA'],
                'P_TRA' => ['resultado' => '26SU_TRA'],
                'BAD' => ['valor' => '$Mmax + $COL'],
            ],
            'pontos' => ['PTS' => '$COL == 1 && $P_TRA <= 5 ? $Mmax : 0'],
        ];

        $this->assertSame([
            'posicoes.BAD.valor | $Mmax is a Total or a posicoes: a posicoes formula only sees the input fields, the vars and the min_max, so here it is empty',
            'posicoes.BAD.valor | $COL is a Total or a posicoes: a posicoes formula only sees the input fields, the vars and the min_max, so here it is empty',
        ], self::prova($params, []));
    }

    /** A resultado can show a prova's positions: they are stored with its vars. */
    public function testAPositionIsKnownInTheResultadosOfItsProva(): void
    {
        $prova = new Prova();
        $prova->setParams(json_decode('{"posicoes": {"P_TRA": {"resultado": "26SU_TRA"}}}'));

        $this->assertArrayHasKey('P_TRA', UnknownVariables::declaredBy($prova));
    }

    /**
     * The same knowledge the other way round: the names each formula CAN use.
     * The prova editor offers them to whoever is writing the formula. X comes
     * after A, which it uses; A does not get X.
     */
    public function testTheNamesEachFormulaCanUse(): void
    {
        $prova = new Prova();
        $prova->setParams(json_decode('{"inputs": [{"code": "T", "name": "T", "type": "time"}], "vars": {"X": "$A", "A": "$T"}, "min_max": {"M": "$X"}, "pontos": {"P": "$Mmin"}}'));

        $formulas = UnknownVariables::namesInProva($prova, []);
        $paths = array_map(static fn(array $path): string => implode('.', $path), array_column($formulas, 'path'));
        $names = array_column($formulas, 'names');

        $this->assertSame(['vars.X', 'vars.A', 'min_max.M', 'pontos.P'], $paths);
        $this->assertSame([['T', 'A'], ['T'], ['T', 'X', 'A'], ['T', 'X', 'A', 'M', 'Mmax', 'Mmin', 'Mcom', 'Mcount', 'Msum', 'Mavg']], $names);
    }

    /** @return list<string> */
    private static function resultado(string $colunas, array $teams, array $declared = []): array
    {
        return self::lines(UnknownVariables::ofResultado(json_decode($colunas), $teams, $declared));
    }

    /** @return list<string> */
    private static function prova(array $params, array $dados): array
    {
        $prova = new Prova();
        $prova->setParams(json_decode((string)json_encode($params)));
        $inputs = array_map(function (array $one): Input {
            $input = new Input();
            $input->setDados($one);
            return $input;
        }, $dados);
        return self::lines(UnknownVariables::ofProva($prova, $inputs));
    }

    /**
     * @param list<Finding> $findings
     * @return list<string>
     */
    private static function lines(array $findings): array
    {
        return array_map(function (Finding $finding): string {
            self::assertSame(Finding::UNKNOWN_VARIABLE, $finding->problem);
            return $finding->where . ' | ' . $finding->detail;
        }, $findings);
    }
}
