<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The failures of a phone and the index of the last call of a queue
 * (PropelMigration_1799660000), there and back, and the same from the file
 * that makes a new developer's database (36-notificacoes-falhas.sql).
 *
 * In a database made here and deleted afterwards. The real one is only read.
 */
final class FailuresMigrationTest extends TestCase
{
    private const DATABASE = 'zz_push_falhas_migration_test';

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
        foreach (['push_aparelho', 'senha'] as $table) {
            $this->db->exec("CREATE TABLE $table LIKE `$real`.$table");
        }
        // As they were before.
        $this->db->exec('ALTER TABLE push_aparelho DROP falhas, DROP falha_desde, DROP recebeu_em');
        $this->db->exec('ALTER TABLE senha DROP KEY senha_chamada');
        $this->db->exec("INSERT INTO push_aparelho (programa_id, endereco_hash, endereco, p256dh, auth, servico, par, criado_em, visto_em) VALUES ('BAJA', 'x', 'https://a.invalid/', 'k', 'a', 'teste', 'p', 1, 1)");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        }
    }

    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799660000.php';
        $migration = new \PropelMigration_1799660000();
        $this->runAll(($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados']);
    }

    private function runAll(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->exec($statement);
        }
    }

    private function tables(): string
    {
        return implode("\n", array_map(fn(string $table): string => (string) $this->db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1], ['push_aparelho', 'senha']));
    }

    /** @return list<array<string, mixed>> */
    private function phones(): array
    {
        return $this->db->query('SELECT * FROM push_aparelho')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testThereAndBackAndThereAgain(): void
    {
        [$before, $phones] = [$this->tables(), $this->phones()];
        $this->migrate('up');
        $after = $this->tables();
        $this->assertNotSame($before, $after);
        $this->assertEquals([$phones[0] + ['falhas' => 0, 'falha_desde' => null, 'recebeu_em' => null]], $this->phones(), 'no phone of before has failed');
        $this->migrate('down');
        $this->assertSame([$before, $phones], [$this->tables(), $this->phones()]);
        $this->migrate('up');
        $this->assertSame($after, $this->tables());
    }

    public function testTheDevelopmentDatabaseIsTheSame(): void
    {
        $file = dirname(__DIR__, 4) . '/baja-infra/mysql/init/36-notificacoes-falhas.sql';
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
