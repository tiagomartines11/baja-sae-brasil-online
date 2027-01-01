<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The three tables of the official results (PropelMigration_1799800000), there
 * and back, and the same from the file that makes a new developer's database
 * (39-resultado-oficial.sql), and in this database.
 *
 * In a database made here and deleted afterwards. The real one is only read.
 */
final class OfficialResultMigrationTest extends TestCase
{
    private const DATABASE = 'zz_resultado_oficial_migration_test';
    private const TABLES = ['resultado_oficial', 'resultado_oficial_item', 'resultado_oficial_linha'];

    private PDO $db;
    private string $real;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        $this->db = WritableTestDatabase::separatePdo();
        $this->real = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        $this->db->exec('CREATE DATABASE ' . self::DATABASE);
        $this->db->exec('USE ' . self::DATABASE);
        $this->db->exec("CREATE TABLE evento LIKE `{$this->real}`.evento");
        $this->db->exec("INSERT INTO evento SELECT * FROM `{$this->real}`.evento WHERE evento_id = '26BR'");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        }
    }

    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799800000.php';
        $migration = new \PropelMigration_1799800000();
        $this->runAll(($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados']);
    }

    private function runAll(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->exec($statement);
        }
    }

    /** @return array<string, string> */
    private function tables(string $database = self::DATABASE): array
    {
        $tables = [];
        foreach (self::TABLES as $table) {
            $create = (string) $this->db->query("SHOW CREATE TABLE `$database`.`$table`")->fetch(PDO::FETCH_NUM)[1];
            $tables[$table] = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
        }
        return $tables;
    }

    public function testThereAndBackAndThereAgain(): void
    {
        $this->migrate('up');
        $after = $this->tables();
        $this->migrate('down');
        $this->assertSame(['evento'], $this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM evento')->fetchColumn());
        $this->migrate('up');
        $this->assertSame($after, $this->tables());
        $this->assertSame($after, $this->tables($this->real), 'this database is another');
    }

    public function testAnEventWithAVersionCannotBeDeletedByAccident(): void
    {
        $this->migrate('up');
        $this->db->exec("INSERT INTO resultado_oficial (evento_id, versao, tipo, usuario, criado_em_ms, origem, assinatura) VALUES ('26BR', 1, 'carga', 'x', 1, 'x', 'x')");
        $this->expectException(\PDOException::class);
        $this->db->exec("DELETE FROM evento WHERE evento_id = '26BR'");
    }

    public function testTheDevelopmentDatabaseIsTheSame(): void
    {
        $file = dirname(__DIR__, 4) . '/baja-infra/mysql/init/39-resultado-oficial.sql';
        if (!is_file($file)) {
            // The container only has baja-php; CI has the whole repository.
            $this->markTestSkipped('baja-infra is not here');
        }
        $this->migrate('up');
        $migrated = $this->tables();
        $this->migrate('down');
        preg_match('/^-- >>> DDL$(.*)^-- <<< DDL$/ms', (string) file_get_contents($file), $found);
        $this->runAll($found[1]);
        $this->assertSame($migrated, $this->tables());
    }
}
