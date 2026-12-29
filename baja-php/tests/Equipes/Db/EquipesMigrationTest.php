<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The changes of the database (PropelMigration_1799600000, the tables, and
 * 1799600100, the permission), there and back.
 *
 * WHY IT MATTERS. On the day it may have to be undone in a hurry, and the cars
 * of every past event are in one of these tables. And a new developer's
 * database is made by another file, 33-equipes.sql, which must give exactly the
 * same tables.
 *
 * HOW. In a database made here and deleted afterwards. The real one is only
 * read, for the tables that the new ones refer to.
 */
final class EquipesMigrationTest extends TestCase
{
    private const DATABASE = 'zz_equipes_migration_test';
    private const NEW = ['instituicao', 'campus', 'equipe_permanente', 'equipe_historico'];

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
        foreach (['programa', 'evento', 'equipe', 'role', 'role_permission', 'role_audit'] as $table) {
            $this->db->exec("CREATE TABLE $table LIKE `$real`.$table"); // without the foreign keys
        }
        $this->db->exec('ALTER TABLE equipe DROP equipe_permanente_id');  // as it was before
        $this->db->exec("INSERT INTO programa SELECT * FROM `$real`.programa WHERE parent_id IS NULL");
        $this->db->exec("INSERT INTO role SELECT * FROM `$real`.role WHERE code IN ('platform_admin', 'program_manager', 'judge')");
        $this->db->exec("INSERT INTO equipe SELECT evento_id, equipe_id, escola, escola_curto, cidade, equipe, equipe_curto, estado, presente, desclassificado FROM `$real`.equipe WHERE evento_id = '26BR'");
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

    private function migrate(int $version, string $direction): void
    {
        $class = "PropelMigration_$version";
        require_once dirname(__DIR__, 3) . "/generated-migrations/$class.php";
        $migration = new $class();
        $this->runAll(($direction === 'up' ? $migration->getUpSQL() : $migration->getDownSQL())['resultados']);
    }

    /** @return array<string, string> table => the way MySQL would write it */
    private function tables(): array
    {
        $tables = [];
        foreach ($this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $tables[$name] = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $this->db->query("SHOW CREATE TABLE `$name`")->fetch(PDO::FETCH_NUM)[1]);
        }
        return $tables;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testTheTablesThereAndBackAndThereAgain(): void
    {
        $before = $this->tables();
        $cars = $this->rows('SELECT * FROM equipe ORDER BY equipe_id');
        $this->assertNotSame([], $cars);

        $this->migrate(1799600000, 'up');
        $after = $this->tables();
        $this->assertEqualsCanonicalizing([...array_keys($before), ...self::NEW], array_keys($after));
        $this->assertSame(
            array_map(static fn(array $car): array => $car + ['equipe_permanente_id' => null], $cars),
            $this->rows('SELECT * FROM equipe ORDER BY equipe_id'),
            'every car is as it was, without a team'
        );

        // In use, and then back: the teams go, the cars stay.
        $this->db->exec("INSERT INTO instituicao (nome) VALUES ('Escola')");
        $this->db->exec("INSERT INTO campus (instituicao_id, nome) VALUES (1, 'Centro')");
        $this->db->exec("INSERT INTO equipe_permanente (programa_id, campus_id, nome) VALUES ('BAJA', 1, 'Equipe')");
        $this->db->exec('UPDATE equipe SET equipe_permanente_id = 1');
        $this->migrate(1799600000, 'down');
        $this->assertSame($before, $this->tables());
        $this->assertSame($cars, $this->rows('SELECT * FROM equipe ORDER BY equipe_id'));

        $this->migrate(1799600000, 'up');
        $this->assertSame($after, $this->tables());
    }

    /** What the database refuses by itself, whatever a program does. */
    public function testWhatTheTablesRefuse(): void
    {
        $this->migrate(1799600000, 'up');
        $this->db->exec("INSERT INTO instituicao (nome) VALUES ('Itajubá')");
        $this->db->exec("INSERT INTO campus (instituicao_id, nome) VALUES (1, 'Centro')");
        $this->db->exec("INSERT INTO equipe_permanente (programa_id, campus_id, nome) VALUES ('BAJA', 1, 'Equipe')");
        $this->db->exec('UPDATE equipe SET equipe_permanente_id = 1 LIMIT 1');
        foreach ([
            'the same school without the accent' => "INSERT INTO instituicao (nome) VALUES ('ITAJUBA')",
            'a state outside Brazil' => "INSERT INTO campus (instituicao_id, nome, pais, estado) VALUES (1, 'X', 'AR', 'SP')",
            'a team of no program' => "INSERT INTO equipe_permanente (programa_id, campus_id, nome) VALUES ('NADA', 1, 'X')",
            'deleting a team that has a car' => 'DELETE FROM equipe_permanente',
            'deleting a campus that has a team' => 'DELETE FROM campus',
            'deleting a school that has a campus' => 'DELETE FROM instituicao',
            'deleting a program that has a team' => "DELETE FROM programa WHERE programa_id = 'BAJA'",
        ] as $what => $sql) {
            try {
                $this->db->exec($sql);
                $this->fail("MySQL allowed $what.");
            } catch (\PDOException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Only the two roles that manage programs get the permission, and each change leaves its line in the audit. */
    public function testThePermissionThereAndBack(): void
    {
        $holders = fn(): array => array_column($this->rows("SELECT r.code FROM role_permission p JOIN role r ON r.role_id = p.role_id WHERE p.permission = 'equipe_permanente.manage' ORDER BY 1"), 'code');
        $this->migrate(1799600100, 'up');
        $this->assertSame(['platform_admin', 'program_manager'], $holders());
        $this->migrate(1799600100, 'down');
        $this->assertSame([], $holders());
        $this->assertCount(4, $this->rows("SELECT * FROM role_audit WHERE action = 'role_update'"), 'two roles, there and back');
        $this->migrate(1799600100, 'up');
        $this->assertSame(['platform_admin', 'program_manager'], $holders());
    }

    /** A fresh development database gets the same from another file. */
    public function testTheDevelopmentDatabaseIsTheSame(): void
    {
        $file = dirname(__DIR__, 4) . '/baja-infra/mysql/init/33-equipes.sql';
        if (!is_file($file)) {
            // The container only has baja-php; CI has the whole repository.
            $this->markTestSkipped('baja-infra is not here');
        }
        $this->migrate(1799600000, 'up');
        $migrated = $this->tables();
        $this->migrate(1799600000, 'down');
        $sql = (string) file_get_contents($file);
        preg_match('/^-- >>> DDL$(.*)^-- <<< DDL$/ms', $sql, $found);
        $this->runAll($found[1]);
        $this->assertSame($migrated, $this->tables());

        // And the same rows of the permission.
        $this->assertTrue(class_exists('PropelMigration_1799600100') || (require_once dirname(__DIR__, 3) . '/generated-migrations/PropelMigration_1799600100.php'));
        $this->assertStringContainsString((new \PropelMigration_1799600100())->getUpSQL()['resultados'], $sql);
    }
}
