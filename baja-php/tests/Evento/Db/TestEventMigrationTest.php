<?php
declare(strict_types=1);

namespace Baja\Tests\Evento\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The column evento.teste (PropelMigration_1799700000), there and back, and the
 * same from the file that makes a new developer's database (35-evento-teste.sql).
 *
 * In a database made here and deleted afterwards. The real one is only read.
 */
final class TestEventMigrationTest extends TestCase
{
    private const DATABASE = 'zz_evento_teste_migration_test';

    private PDO $db;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        $this->db = WritableTestDatabase::separatePdo();
        $real = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        $this->db->exec('CREATE DATABASE ' . self::DATABASE);
        $this->db->exec('USE ' . self::DATABASE);
        $this->db->exec("CREATE TABLE evento LIKE `$real`.evento");
        $this->db->exec("INSERT INTO evento SELECT * FROM `$real`.evento WHERE evento_id = '26BR'");
        $this->db->exec('ALTER TABLE evento DROP teste'); // as it was before
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        }
    }

    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799700000.php';
        $migration = new \PropelMigration_1799700000();
        $this->runAll(($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados']);
    }

    private function runAll(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->exec($statement);
        }
    }

    private function table(): string
    {
        return (string) $this->db->query('SHOW CREATE TABLE evento')->fetch(PDO::FETCH_NUM)[1];
    }

    /** @return list<array<string, mixed>> */
    private function event(): array
    {
        return $this->db->query('SELECT * FROM evento')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testThereAndBackAndThereAgain(): void
    {
        [$before, $event] = [$this->table(), $this->event()];
        $this->assertCount(1, $event);
        $this->migrate('up');
        $after = $this->table();
        $this->assertEquals([$event[0] + ['teste' => 0]], $this->event(), 'no event of before is a test');
        $this->migrate('down');
        $this->assertSame([$before, $event], [$this->table(), $this->event()]);
        $this->migrate('up');
        $this->assertSame($after, $this->table());
    }

    public function testTheDevelopmentDatabaseIsTheSame(): void
    {
        $file = dirname(__DIR__, 4) . '/baja-infra/mysql/init/35-evento-teste.sql';
        if (!is_file($file)) {
            // The container only has baja-php; CI has the whole repository.
            $this->markTestSkipped('baja-infra is not here');
        }
        $this->migrate('up');
        $migrated = $this->table();
        $this->migrate('down');
        preg_match('/^-- >>> DDL$(.*)^-- <<< DDL$/ms', (string) file_get_contents($file), $found);
        $this->runAll($found[1]);
        $this->assertSame($migrated, $this->table());
    }
}
