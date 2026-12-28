<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The change of the tables (PropelMigration_1799400000), there and back.
 *
 * WHY IT MATTERS. On the day of the change it may have to be undone in a
 * hurry, in the middle of an event. The queues' notices must survive that.
 * And a new developer's database is made by another file, 32-notificacoes.sql,
 * which must give exactly the same tables.
 *
 * HOW. In a database made here and deleted afterwards. The real one is only
 * read, for the tables that the new ones refer to.
 */
final class PushMigrationTest extends TestCase
{
    private const DATABASE = 'zz_push_migration_test';
    private const NEW = ['push_aparelho', 'push_segue', 'push_mensagem', 'push_envio', 'push_processo'];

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
        $this->db->exec("CREATE TABLE fila_aviso LIKE `$real`.fila_aviso");
        $this->db->exec('ALTER TABLE fila_aviso DROP mensagem_id');  // as it was before
        $this->db->exec("INSERT INTO evento SELECT * FROM `$real`.evento WHERE evento_id = '26BR'");
        $this->db->exec("INSERT INTO fila_aviso (evento_id, fila_id, senha, equipe_id, tipo, titulo, texto, estado, criado_em) VALUES ('26BR', 1, 1, 7, 'vez', 'T', 'T', 'enviado', 5)");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        }
    }

    private function runAll(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->db->exec($statement);
        }
    }

    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799400000.php';
        $migration = new \PropelMigration_1799400000();
        $this->runAll(($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados']);
    }

    /** @return array<string, string> table => the way MySQL would write it */
    private function tables(): array
    {
        $tables = [];
        foreach ($this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
            // Where the numbering goes on from is not part of the table's shape.
            $tables[$name] = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $this->db->query("SHOW CREATE TABLE `$name`")->fetch(PDO::FETCH_NUM)[1]);
        }
        return $tables;
    }

    public function testThereAndBackAndThereAgain(): void
    {
        $before = $this->tables();
        $notice = $this->db->query('SELECT * FROM fila_aviso')->fetchAll(PDO::FETCH_ASSOC);

        $this->migrate('up');
        $after = $this->tables();
        $this->assertEqualsCanonicalizing([...array_keys($before), ...self::NEW], array_keys($after));
        $this->assertSame([...$notice[0], 'mensagem_id' => null], $this->db->query('SELECT * FROM fila_aviso')->fetch(PDO::FETCH_ASSOC));

        // In use: a phone that follows a team, and a message half sent.
        $this->db->exec("INSERT INTO push_aparelho VALUES (1, 'BAJA', REPEAT('h', 32), 'https://example.com/a', 'p', 'a', 'teste', 'par', 1, 1, 0)");
        $this->db->exec("INSERT INTO push_segue VALUES ('26BR', 7, 1)");
        $this->db->exec("INSERT INTO push_mensagem (id, programa_id, evento_id, tipo, prioridade, titulo, texto, link, criada_em, vale_ate) VALUES (1, 'BAJA', '26BR', 'geral', 3, 'T', 'T', 'L', 1, 2)");
        $this->db->exec("INSERT INTO push_envio VALUES (1, 1, 3, 'teste', 1, 0)");
        $this->db->exec('UPDATE fila_aviso SET mensagem_id = 1');

        $this->migrate('down');
        $this->assertSame($before, $this->tables());
        $this->assertSame($notice, $this->db->query('SELECT * FROM fila_aviso')->fetchAll(PDO::FETCH_ASSOC));

        $this->migrate('up');
        $this->assertSame($after, $this->tables());
    }

    /** A fresh development database gets the same tables from another file. */
    public function testTheDevelopmentDatabaseIsTheSame(): void
    {
        $file = dirname(__DIR__, 4) . '/baja-infra/mysql/init/32-notificacoes.sql';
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
