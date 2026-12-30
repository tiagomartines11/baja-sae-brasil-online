<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * user.forum_user_id (PropelMigration_1799650000), there and back.
 *
 * WHY IT MATTERS. It runs while the release before is still serving, and that
 * release has to go on working beside it, also if we have to go back to it. So
 * it may only add. It runs here in a database of the test's own.
 */
#[Group('rbac')]
final class ForumNumberMigrationTest extends TestCase
{
    private const DATABASE = 'zz_forum_number_migration_test';

    private PDO $db;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799650000.php';
        $this->db = WritableTestDatabase::separatePdo();
        $real = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        $this->db->exec('CREATE DATABASE ' . self::DATABASE);
        $this->db->exec('USE ' . self::DATABASE);
        $this->db->exec("CREATE TABLE user LIKE `$real`.user");
        $this->db->exec('ALTER TABLE user DROP forum_user_id'); // as it was before
        $this->db->exec("INSERT INTO user VALUES (1, 'ana', '| index |', NULL), (2, 'bia', '| index | 26BR_FILA_1_7 |', NULL)");
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        }
    }

    private function migrate(string $direction): void
    {
        $migration = new \PropelMigration_1799650000();
        $this->db->exec(($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados']);
    }

    private function rows(string $columns = '*'): array
    {
        return $this->db->query("SELECT $columns FROM user ORDER BY user_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function table(): string
    {
        return $this->db->query('SHOW CREATE TABLE user')->fetch(PDO::FETCH_NUM)[1];
    }

    public function testThereAndBack(): void
    {
        [$table, $rows] = [$this->table(), $this->rows()];
        $this->migrate('up');
        $this->assertSame([null, null], array_column($this->rows(), 'forum_user_id'), 'it ties nobody');
        $this->assertSame($rows, $this->rows('user_id, username, permissions, last_login'));
        $this->migrate('down');
        $this->assertSame([$table, $rows], [$this->table(), $this->rows()]);
        $this->migrate('up');
        $this->assertArrayHasKey('forum_user_id', $this->rows()[0]);
    }

    /** What the release before does with the table: Propel names the columns, in reading and in writing. */
    public function testTheReleaseBeforeWorksWithTheColumnThere(): void
    {
        $this->migrate('up');
        $this->db->exec("INSERT INTO user (username, permissions) VALUES ('caio', NULL)");
        $this->db->exec("INSERT INTO user (username, permissions) VALUES ('davi', NULL)");
        $this->db->exec("UPDATE user SET permissions = '| index |' WHERE user_id = 3");
        $this->assertSame(['ana', 'bia', 'caio', 'davi'], array_column($this->rows('user_id, username, permissions, last_login'), 'username'));
        $this->assertSame([null, null, null, null], array_column($this->rows(), 'forum_user_id'), 'many rows may be nobody\'s');
    }

    public function testAnAccountHasOneRowOnly(): void
    {
        $this->migrate('up');
        $this->db->exec('UPDATE user SET forum_user_id = 4000000000 WHERE user_id = 1');
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('user_forum_user_unique');
        $this->db->exec('UPDATE user SET forum_user_id = 4000000000 WHERE user_id = 2');
    }

    /** A fresh development database gets the same from another file, which also ties every user of the seed. */
    public function testTheDevelopmentDatabaseIsTheSame(): void
    {
        $file = dirname(__DIR__, 4) . '/baja-infra/mysql/init/34-user-conta-forum.sql';
        if (!is_file($file)) {
            // The container only has baja-php; CI has the whole repository.
            $this->markTestSkipped('baja-infra is not here');
        }
        $sql = (string) file_get_contents($file);
        $this->assertStringContainsString((new \PropelMigration_1799650000())->getUpSQL()['resultados'], $sql);
        $this->assertStringContainsString('(NULL, 1799650000)', $sql);
        $seed = "'superadmin', 'juiz1', 'juiz2', 'capitao1', 'capitao2', 'equipe1', 'equipe2'";
        $real = WritableTestDatabase::separatePdo();
        $this->assertSame([], $real->query("SELECT username FROM user WHERE username IN ($seed) AND forum_user_id IS NULL")->fetchAll(PDO::FETCH_COLUMN));
    }
}
