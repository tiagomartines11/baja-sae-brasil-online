<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Model\ProvaQuery;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Formulas calculated in the order they need each other (BAJAAPP-128), with
 * the real database: what a save stores, and what the staging command says
 * beforehand.
 *
 * BACKGROUND
 *
 * Inside "vars", "min_max" and "pontos", a formula that uses another one is
 * now calculated after it. Before, the names decided. The rule itself is
 * tested in tests/Unit/Formula/FormulaOrderTest.php and FormulaOrderPointsTest.
 *
 * Before this goes to production, João runs scripts/formula-order-compare.php
 * on a copy of it: it calculates the points both ways, saves nothing, and
 * lists each formula whose value would change. These tests check that the
 * command tells the truth: that what it announces is what a save then stores.
 *
 * WHAT IS TESTED
 *
 * A made-up event, 97FO, with three cars and three provas:
 *
 *   ORD  has formulas in the wrong order in each place. TOTAL needs SOMA,
 *        M needs N, and A_PTS needs B_PTS
 *   CIR  has a circle: A needs B, and B needs A
 *   BOA  was already right
 *
 * ORD, for car 1 (NOTA_1 = 4, NOTA_2 = 6, PENA = 2):
 *
 *            before                         now
 *   SOMA     4 + 6 = 10                     10
 *   TOTAL    (empty) - 2 = -2               10 - 2 = 8
 *   N        10 - 2 = 8, from the inputs    8
 *   M        (empty) + 0 = 0                8
 *   B_PTS    M = 0                          8
 *   A_PTS    (empty) * 10 = 0               8 * 10 = 80
 *
 * The command runs first, on the stored event; then the test saves the
 * provas the way a judge's save does (Prova::refreshVarsAndPontos()).
 *
 * HOW TO RUN
 *
 * This test WRITES: it inserts 97FO before and deletes it after. It runs only
 * when BAJA_TEST_DB=1 and is skipped otherwise. Never set that against
 * production. In the dev container:
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite prova-db
 */
final class FormulaOrderTest extends TestCase
{
    private const EVENT = '97FO';

    private const PROVAS = [
        'ORD' => ['Ordem', '{
            "inputs": [
                {"code": "NOTA_1", "name": "Nota 1", "type": "number"},
                {"code": "NOTA_2", "name": "Nota 2", "type": "number"},
                {"code": "PENA", "name": "Pena", "type": "number"}
            ],
            "vars": {"TOTAL": "$SOMA - $PENA", "SOMA": "$NOTA_1 + $NOTA_2"},
            "min_max": {"M": "$N + 0", "N": "$NOTA_1 + $NOTA_2 - $PENA"},
            "pontos": {"A_PTS": "$B_PTS * 10", "B_PTS": "$M"}
        }'],
        'CIR' => ['Círculo', '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number"}], "pontos": {"A": "$B + 1", "B": "$A + 1"}}'],
        'BOA' => ['Boa', '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number"}], "pontos": {"A": "$NOTA", "B": "$A"}}'],
    ];

    /** car => what the judges typed in ORD. Car 3's zeros give the same points either way. */
    private const ORD = [
        1 => ['NOTA_1' => 4, 'NOTA_2' => 6, 'PENA' => 2],
        2 => ['NOTA_1' => 5, 'NOTA_2' => 5, 'PENA' => 1],
        3 => ['NOTA_1' => 1, 'NOTA_2' => 1, 'PENA' => 2],
    ];

    private static ?PDO $database = null;

    private static ?string $skipped = null;

    /** @var array{exit: int, report: string} the command, before the save and after it */
    private static array $run = [];

    /** @var list<array<string, mixed>> the event's rows, before and after the command */
    private static array $rows = [];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('PHPBB_DB_HOST');
        if (getenv('BAJA_TEST_DB') !== '1' || $host === false || $host === '') {
            self::$skipped = 'Writes a test event: set BAJA_TEST_DB=1 and the database variables (see the class comment).';
            return;
        }
        // The app (through Propel) connects as PHPBB_DB_USER. Point it at the
        // test account too, when one is given, before Propel is set up.
        if (getenv('BAJA_TEST_DB_USER')) {
            putenv('PHPBB_DB_USER=' . getenv('BAJA_TEST_DB_USER'));
            putenv('PHPBB_DB_PASS=' . getenv('BAJA_TEST_DB_PASS'));
        }
        try {
            self::$database = new PDO(
                'mysql:host=' . $host . ';dbname=baja_resultados;charset=utf8mb4',
                (string)getenv('PHPBB_DB_USER'),
                (string)getenv('PHPBB_DB_PASS'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            self::$skipped = 'No database: ' . $e->getMessage();
            return;
        }
        require_once dirname(__DIR__, 3) . '/src/config.php';

        self::removeFixture();  // left over from a run that was interrupted
        self::insertFixture();

        self::$rows['before'] = self::storedRows();
        self::$run = self::compare();
        self::$rows['after'] = self::storedRows();

        foreach (array_keys(self::PROVAS) as $prova) {
            ProvaQuery::create()->filterByEventoId(self::EVENT)->findOneByProvaId($prova)->refreshVarsAndPontos();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$database !== null) {
            self::removeFixture();
        }
    }

    protected function setUp(): void
    {
        if (self::$skipped !== null) {
            $this->markTestSkipped(self::$skipped);
        }
    }

    // --- What a save stores ---------------------------------------------------

    /** Every formula found the values it needs, whatever the names are. */
    public function testASaveUsesTheNewOrder(): void
    {
        $this->assertEquals(['SOMA' => 10, 'TOTAL' => 8, 'N' => 8, 'M' => 8], self::stored('ORD', 1, 'vars'));
        $this->assertEquals(['A_PTS' => 80, 'B_PTS' => 8], self::stored('ORD', 1, 'pontos'));
    }

    /** The totals are made from the new values: the best M is car 2's 9. */
    public function testTheTotalsUseTheNewValues(): void
    {
        $totals = json_decode(self::column('SELECT totals FROM prova WHERE evento_id = ? AND prova_id = ?', [self::EVENT, 'ORD']), true);

        $this->assertSame(9, $totals['Mmax']);
    }

    /** A circle does not stop a save: A finds B empty, and B finds A ready, as before. */
    public function testACircleIsSavedAsBefore(): void
    {
        $this->assertSame(['A' => 1, 'B' => 2], self::stored('CIR', 1, 'pontos'));
    }

    // --- What the command says beforehand -------------------------------------

    /** It names each formula, how many cars change, and one car as an example. */
    public function testTheCommandListsWhatChanges(): void
    {
        $this->assertSame(1, self::$run['exit'], self::$run['report']);
        $this->assertSame(
            <<<'TXT'
            97FO_CIR (Círculo), 3 teams
              circle, keeps the old order: pontos: $A, $B need each other
            97FO_ORD (Ordem), 3 teams
              vars: TOTAL now sees $SOMA
              min_max: now M after N
              pontos: now A_PTS after B_PTS
              CHANGES vars.TOTAL: 3 of 3 teams, e.g. car 1: -2 -> 8
              CHANGES min_max.M: 2 of 3 teams, e.g. car 1: 0 -> 8
              CHANGES pontos.A_PTS: 2 of 3 teams, e.g. car 1: 0 -> 80
              CHANGES pontos.B_PTS: 2 of 3 teams, e.g. car 1: 0 -> 8
            97FO: 3 provas, 4 formulas change
            1 events, 3 provas. 1 provas calculated in another order.
            Result: 4 formulas CHANGE their value.
            TXT,
            self::$run['report'],
        );
    }

    /** It only looks: the event's scores and provas are the same after it. */
    public function testTheCommandWritesNothing(): void
    {
        $this->assertSame(self::$rows['before'], self::$rows['after']);
    }

    /** An event that does not exist is said to be so, with exit code 2, not "nothing changes". */
    public function testAnUnknownEvent(): void
    {
        $run = self::compare('96FO');

        $this->assertSame(['exit' => 2, 'report' => 'No such event: 96FO'], $run);
    }

    // --- The made-up event ------------------------------------------------------

    /** @return array{exit: int, report: string} */
    private static function compare(string $event = self::EVENT): array
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/formula-order-compare.php') . ' --events ' . $event . ' 2>&1', $output, $exitCode);
        return ['exit' => $exitCode, 'report' => implode("\n", $output)];
    }

    private static function insertFixture(): void
    {
        // Not finished and not active, so the results snapshots never see it.
        self::execute(
            "INSERT INTO evento (evento_id, titulo, nome, tipo, ano, ativo, finalizado, spoilers, programa_id) VALUES (?, 'Fixture BAJAAPP-128', 'Evento de teste (ordem das fórmulas)', 0, 2097, 0, 0, 0, 'BAJA')",
            [self::EVENT]
        );
        foreach (array_keys(self::ORD) as $car) {
            self::execute(
                "INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado) VALUES (?, ?, ?, ?, 'SP')",
                [self::EVENT, $car, 'ESCOLA DE TESTE ' . $car, 'EQUIPE TESTE ' . $car]
            );
        }
        foreach (self::PROVAS as $prova => [$name, $params]) {
            self::execute("INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES (?, ?, ?, 1, ?, '{}')", [self::EVENT, $prova, $name, $params]);
            foreach (self::ORD as $car => $dados) {
                self::execute(
                    "INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos) VALUES (?, ?, ?, ?, '{}', '{}')",
                    [self::EVENT, $prova, $car, json_encode($prova === 'ORD' ? $dados : ['NOTA' => $car])]
                );
            }
        }
    }

    private static function removeFixture(): void
    {
        // Every other row of the fixture hangs off the event, ON DELETE CASCADE.
        self::execute('DELETE FROM evento WHERE evento_id = ?', [self::EVENT]);
    }

    /** @return array<string, mixed> */
    private static function stored(string $prova, int $car, string $column): array
    {
        return json_decode(self::column("SELECT $column FROM input WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?", [self::EVENT, $prova, $car]), true);
    }

    /** @return list<array<string, mixed>> */
    private static function storedRows(): array
    {
        $rows = [];
        foreach (['input', 'prova'] as $table) {
            $statement = self::$database->prepare("SELECT * FROM $table WHERE evento_id = ? ORDER BY prova_id" . ($table === 'input' ? ', equipe_id' : ''));
            $statement->execute([self::EVENT]);
            array_push($rows, ...$statement->fetchAll(PDO::FETCH_ASSOC));
        }
        return $rows;
    }

    private static function execute(string $sql, array $params): void
    {
        self::$database->prepare($sql)->execute($params);
    }

    private static function column(string $sql, array $params): string
    {
        $statement = self::$database->prepare($sql);
        $statement->execute($params);
        return (string)$statement->fetchColumn();
    }
}
