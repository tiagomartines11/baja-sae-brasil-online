<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The change of the tables (PropelMigration_1799200000), there and back.
 *
 * WHY IT MATTERS
 *
 * The numbers given so far, also during an event, must survive the change.
 * And if the new code has to be taken back in the middle of an event, the old
 * code must go on giving numbers from where the new one stopped. The old code
 * does not ask for a number: it writes a row without one and the table fills
 * it in. So going back has to give the table that ability again.
 *
 * HOW
 *
 * The migration's own SQL runs on copies of the two tables, named zz_senha
 * and zz_fila, made here with the old definition and dropped afterwards. The
 * real tables are not touched.
 */
final class FilaMigrationTest extends TestCase
{
    private const TABLES = ['fila_aviso', 'fila_historico', 'senha', 'fila'];

    private PDO $db;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        $this->db = WritableTestDatabase::separatePdo();
        $this->dropCopies();
        $this->db->exec("CREATE TABLE zz_fila (
            evento_id char(16) NOT NULL, fila_id int NOT NULL, nome varchar(45) NOT NULL,
            status tinyint(1) NOT NULL DEFAULT '0', tempo_espera int DEFAULT NULL,
            PRIMARY KEY (evento_id, fila_id)) ENGINE=InnoDB DEFAULT CHARSET=latin1");
        // As it was created years ago, and is in production.
        $this->db->exec("CREATE TABLE zz_senha (
            evento_id char(16) NOT NULL, fila_id int NOT NULL, senha int NOT NULL AUTO_INCREMENT, equipe_id int NOT NULL,
            status int NOT NULL DEFAULT '0', ts_requisicao bigint DEFAULT NULL, ts_status bigint DEFAULT NULL, detalhes json DEFAULT NULL,
            PRIMARY KEY (evento_id, fila_id, senha, equipe_id), KEY fi_ha_equipe_id (equipe_id, evento_id)) ENGINE=MyISAM DEFAULT CHARSET=latin1");
        $this->db->exec("INSERT INTO zz_fila VALUES ('26BR', 1, 'Teste', 1, 60), ('26BR', 2, 'ICTS', 1, 120)");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->dropCopies();
        }
    }

    private function dropCopies(): void
    {
        foreach (self::TABLES as $table) {
            $this->db->exec("DROP TABLE IF EXISTS zz_$table");
        }
    }

    /** Runs the migration's SQL with every name of ours changed to the copy's. */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799200000.php';
        $migration = new \PropelMigration_1799200000();
        $sql = ($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados'];
        // `senha` and `fila` are also names of columns, but only these places name a table.
        $sql = (string) preg_replace('/(ALTER TABLE|UPDATE|JOIN|IF NOT EXISTS) `/', '$1 `zz_', $sql);
        $sql = (string) preg_replace('/`(senha|fila)`\./', '`zz_$1`.', $sql);
        // The names of foreign keys are unique in a database.
        $sql = (string) preg_replace('/(CONSTRAINT|FOREIGN KEY) `(?=\w+`(?! *\)))/', '$1 `zz_', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->exec($statement);
        }
    }

    /** What the old code does to give a number (Fila::geraSenha, until this package). */
    private function oldCodeGives(int $queue, int $car): int
    {
        $this->db->prepare('INSERT INTO zz_senha (evento_id, fila_id, equipe_id, status, ts_requisicao, ts_status) VALUES (?, ?, ?, 0, 1, 1)')
            ->execute(['26BR', $queue, $car]);
        return (int) $this->db->query("SELECT MAX(senha) FROM zz_senha WHERE evento_id = '26BR' AND fila_id = $queue")->fetchColumn();
    }

    private function engine(): string
    {
        return (string) $this->db->query("SELECT engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'zz_senha'")->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    private function numbers(): array
    {
        return $this->db->query('SELECT evento_id, fila_id, senha, equipe_id, status, ts_requisicao, ts_status FROM zz_senha ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * SITUATION: two queues with numbers given by the old code; one car was
     * attended, one is at the door, one gave up.
     * EXPECTED: after the change, every number, car, status and time is the
     * same; and the called ones have the time they were called.
     */
    public function testNothingIsLostGoingForward(): void
    {
        foreach ([[1, 10], [1, 20], [2, 10], [2, 20], [2, 30]] as [$queue, $car]) {
            $this->oldCodeGives($queue, $car);
        }
        $this->db->exec('UPDATE zz_senha SET status = 1, ts_status = 5000 WHERE fila_id = 2 AND senha = 1');
        $this->db->exec('UPDATE zz_senha SET status = 2, ts_status = 6000 WHERE fila_id = 2 AND senha = 2');
        $this->db->exec('UPDATE zz_senha SET status = 4, ts_status = 7000 WHERE fila_id = 2 AND senha = 3');
        $before = $this->numbers();

        $this->migrate('up');

        $this->assertSame($before, $this->numbers());
        $this->assertSame('InnoDB', $this->engine());
        $this->assertEquals([[5000, null], [6000, 126000], [null, null]],
            $this->db->query('SELECT chamada_em, espera_ate FROM zz_senha WHERE fila_id = 2 ORDER BY senha')->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * SITUATION: the change is made with 3 numbers given; the new code gives 4
     * and 5; then everything is taken back, and the old code gives one more.
     * EXPECTED: all five are kept as they are, and the next one is 6. In the
     * other queue, which has none, it is 1.
     */
    public function testGoingBackKeepsTheNumbersAndTheOldCodeGoesOn(): void
    {
        foreach ([10, 20, 30] as $car) {
            $this->oldCodeGives(2, $car);
        }
        $this->migrate('up');
        $this->db->exec("INSERT INTO zz_senha (evento_id, fila_id, senha, equipe_id, status, ts_requisicao, ts_status) VALUES ('26BR', 2, 4, 40, 0, 8, 8), ('26BR', 2, 5, 50, 1, 9, 9)");
        $before = $this->numbers();

        $this->migrate('down');

        $this->assertSame($before, $this->numbers());
        $this->assertSame('MyISAM', $this->engine());
        $this->assertSame(6, $this->oldCodeGives(2, 60));
        $this->assertSame(1, $this->oldCodeGives(1, 60));

        // And forward again, when the problem is solved.
        $this->migrate('up');
        $this->assertCount(7, $this->numbers());
    }
}
