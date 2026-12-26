<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac;

use Baja\Contagem\Access\ContagemAccess;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Role\Role;
use Baja\Rbac\Scope\ProvaTypes;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use PHPUnit\Framework\TestCase;

/**
 * Which roles fit which provas (BAJAAPP-116, found on staging).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * A prova has a "type", stored in its settings (prova.params): "laps" for
 * a prova with lap counting (the Enduro, usually), "normal" for a judged
 * one (AVF, Tração...), and a few others. A prova with no type written
 * down is "normal".
 *
 * A role that carries NOTHING but lap counting (counting laps, logging
 * pit stops, controlling the race) is a "lap-counting role": the lap
 * counter, the pit logger. It is only given on a "laps" prova. Any other
 * role (a judge, an event manager) fits every prova.
 *
 * These are the rules themselves; RoleGranting applies them when a role
 * is given (tests/Rbac/Db/LapCountingGrantTest.php) and the place picker
 * when it offers places (tests/Unit/Rbac/Picker/LapCountingPlacesTest.php).
 */
final class LapCountingRoleTest extends TestCase
{
    /** @param Permission[] $permissions */
    private static function role(array $permissions): Role
    {
        return new Role(1, 'zz', 'Papel', null, false, [ScopeType::PROVA], $permissions);
    }

    /** The lap counter and the pit logger are lap-counting roles. */
    public function testRolesWithOnlyLapCountingAreLapCountingRoles(): void
    {
        $this->assertTrue(self::role([Permission::CONTAGEM_COUNT])->isOnlyForLapCounting(), 'the lap counter');
        $this->assertTrue(self::role([Permission::CONTAGEM_PIT_LOG])->isOnlyForLapCounting(), 'the pit logger');
        $this->assertTrue(self::role([Permission::CONTAGEM_COUNT, Permission::CONTAGEM_PIT_LOG, Permission::CONTAGEM_CONTROL])->isOnlyForLapCounting(), 'all three');
    }

    /**
     * A role with ANYTHING else is not: a head judge carries lap counting
     * AND entering scores, so it still fits a judged prova. A role with no
     * permission at all is not one either (it fits anywhere, doing nothing).
     */
    public function testARoleWithAnythingElseIsNot(): void
    {
        $this->assertFalse(self::role([Permission::CONTAGEM_COUNT, Permission::PROVA_ENTER_SCORES])->isOnlyForLapCounting());
        $this->assertFalse(self::role([Permission::PROVA_ENTER_SCORES])->isOnlyForLapCounting());
        $this->assertFalse(self::role([])->isOnlyForLapCounting());
    }

    /** A lap counter fits a "laps" prova and nothing else; a judge fits everything. */
    public function testWhoFitsWhichProva(): void
    {
        $counter = self::role([Permission::CONTAGEM_COUNT]);
        $judge = self::role([Permission::PROVA_ENTER_SCORES]);

        $this->assertTrue($counter->fitsProvaOfType('laps'));
        $this->assertFalse($counter->fitsProvaOfType('normal'), 'AVF, say');
        $this->assertFalse($counter->fitsProvaOfType('tournament'));
        $this->assertFalse($counter->fitsProvaOfType(null), 'a prova that does not exist');

        $this->assertTrue($judge->fitsProvaOfType('normal'));
        $this->assertTrue($judge->fitsProvaOfType('laps'));
    }

    /**
     * The RBAC code and the lap-counting pages must call a lap-counted
     * prova by the same name. If one of them is renamed, this fails.
     */
    public function testTheTypeNameMatchesTheLapCountingPages(): void
    {
        $this->assertSame(ContagemAccess::PROVA_TYPE, Role::LAPS_PROVA_TYPE);
    }

    /** The type is read from the prova's settings the way the Prova model reads it. */
    public function testTheTypeIsReadFromTheSettings(): void
    {
        $this->assertSame('laps', ProvaTypes::typeFromParams('{"type": "laps", "inputs": []}'));
        $this->assertSame('normal', ProvaTypes::typeFromParams('{"inputs": []}'), 'no type written: normal');
        $this->assertSame('normal', ProvaTypes::typeFromParams('{"type": ""}'), 'an empty type: normal');
        $this->assertSame('normal', ProvaTypes::typeFromParams(null), 'no settings at all: normal');
        $this->assertSame('normal', ProvaTypes::typeFromParams('not json'), 'broken settings: normal');
    }

    /** ProvaTypes::of() answers for provas only; anything else (or a prova that is not there) gets null. */
    public function testOnlyProvasHaveATypes(): void
    {
        $types = new ProvaTypes(fn(string $evento, string $prova) => $evento === '26SU' && $prova === 'END' ? 'laps' : null);

        $this->assertSame('laps', $types->of(ScopeNode::prova('26SU', 'END')));
        $this->assertNull($types->of(ScopeNode::prova('26SU', 'XXX')), 'no such prova');
        $this->assertNull($types->of(ScopeNode::evento('26SU')), 'an event is not a prova');
    }
}
