<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Equipes\Manager;
use Baja\Equipes\Records;
use Baja\Equipes\Refused;
use Baja\Equipes\Schools;
use Baja\Equipes\Teams;
use Baja\Tests\Rbac\Db\RbacDbTestCase;

/**
 * Base of the tests of the permanent teams that need a database (BAJAAPP-13).
 *
 * FOR SOMEONE NEW TO THIS
 *
 * A "car" is a row of the table `equipe`: number 25 of the event 26BR. A
 * "permanent team" is who brings a car every year. The registry says which team
 * each car is of (docs/equipes.md).
 *
 * THE MADE-UP WORLD
 *
 * RbacDbTestCase makes the events, all in the year 2099: 96BR (of BAJA), 96SU
 * and 96SE (of its regions), 96AR (of AERO) and 96FA (of AERO_FORUM). This adds
 * a few cars to them:
 *
 *     96BR  1 "Baja Lá", 2 "Baja Lá 2", 3 "Baja Cá"
 *     96SU  1 "Baja Lá"
 *     96AR  1 "Aero Lá"
 *
 * There is no school and no team until a test creates one. Everything created
 * is removed afterwards: whatever the registry had before stays.
 *
 * HOW TO RUN
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite equipes-db
 */
abstract class EquipesDbTestCase extends RbacDbTestCase
{
    /** The last id of each table before the test: what comes after is the test's. */
    private array $lastIds = [];
    private const TABLES = ['equipe_historico', 'equipe_permanente', 'campus', 'instituicao'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->lastIds[$table] = (int) $this->rows("SELECT COALESCE(MAX(" . self::idOf($table) . "), 0) AS last FROM $table")[0]['last'];
        }
        $car = $this->con->prepare("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, cidade, estado) VALUES (?, ?, 'Escola do evento', ?, 'Cidade', 'S')");
        foreach ([['96BR', 1, 'Baja Lá'], ['96BR', 2, 'Baja Lá 2'], ['96BR', 3, 'Baja Cá'], ['96SU', 1, 'Baja Lá'], ['96AR', 1, 'Aero Lá']] as $row) {
            $car->execute($row);
        }
    }

    protected function tearDown(): void
    {
        // First the cars and events, so that no car holds a team.
        parent::tearDown();
        foreach ($this->lastIds as $table => $last) {
            $this->con->exec("DELETE FROM $table WHERE " . self::idOf($table) . " > $last");
        }
    }

    private static function idOf(string $table): string
    {
        return $table === 'equipe_historico' ? 'historico_id' : $table . '_id';
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql, array $values = []): array
    {
        return Records::rows($sql, $values);
    }

    /** Somebody who manages the teams of these programs. */
    protected static function manager(string ...$programs): Manager
    {
        return new Manager('zz_' . strtolower(implode('_', $programs)), static fn(string $program): bool => in_array($program, $programs, true));
    }

    /** What the form of a school sends, with only what matters to the test changed. */
    protected static function school(array $changes = []): array
    {
        return $changes + ['name' => 'Universidade de Lá', 'short_name' => null, 'initials' => 'ULA', 'site' => null, 'active' => true];
    }

    protected static function campus(array $changes = []): array
    {
        return $changes + ['name' => 'Centro', 'short_name' => null, 'city' => 'Lá', 'state' => 'SP', 'country' => 'BR', 'active' => true];
    }

    protected static function team(int $campus, array $changes = []): array
    {
        return $changes + ['campus_id' => $campus, 'name' => 'Baja Lá', 'short_name' => null, 'founded' => null, 'text' => null, 'site' => null, 'social' => [], 'active' => true];
    }

    /** A new school. @return array{0: int, 1: int} its id and its first campus's */
    protected function newSchool(array $changes = []): array
    {
        $id = Schools::create(self::school($changes), self::campus(), self::manager('BAJA'));
        return [$id, (int) $this->rows('SELECT campus_id FROM campus WHERE instituicao_id = ?', [$id])[0]['campus_id']];
    }

    protected function newTeam(int $campus, array $changes = [], string $program = 'BAJA'): int
    {
        return Teams::create($program, self::team($campus, $changes), self::manager($program));
    }

    protected function teamOfCar(string $event, int $car): ?int
    {
        $team = $this->rows('SELECT equipe_permanente_id AS team FROM equipe WHERE evento_id = ? AND equipe_id = ?', [$event, $car])[0]['team'];
        return $team === null ? null : (int) $team;
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string}> kind, id, action and who, the oldest first, of this test only */
    protected function history(): array
    {
        return array_map(array_values(...), $this->rows('SELECT tipo, registro_id, acao, user FROM equipe_historico WHERE historico_id > ? ORDER BY historico_id', [$this->lastIds['equipe_historico']]));
    }

    /** Asserts that it is refused for this reason, and that nothing at all was written. */
    protected function assertRefused(string $reason, callable $attempt): Refused
    {
        $everything = fn(): array => array_map(fn(string $table): array => $this->rows("SELECT * FROM $table"), [...self::TABLES, 'equipe']);
        $before = $everything();
        try {
            $attempt();
        } catch (Refused $refused) {
            $this->assertSame($reason, $refused->reason, $refused->getMessage());
            $this->assertEquals($before, $everything(), 'a refusal wrote something');
            return $refused;
        }
        $this->fail("Expected a refusal ($reason), but it was allowed.");
    }
}
