<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Delegation\BatchRefused;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Lap-counting roles only on provas with lap counting (BAJAAPP-116, found
 * on staging), as RoleGranting enforces it with the real database.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * The lap counter and the pit logger only do lap counting. Given on a
 * judged prova (AVF, Tração), they would open nothing. The place picker
 * no longer offers such provas for them (tests/Unit/Rbac/Picker
 * /LapCountingPlacesTest.php), but the picker only OFFERS: a crafted
 * request could still ask. So RoleGranting refuses it too, by both of its
 * doors: the role page (grant, grantOnMany) and the lap counting's own
 * "Usuários" page (grantByAuthority).
 *
 * The made-up world is RbacDbTestCase's: in 96BR, ZZA has lap counting
 * (type "laps") and ZZB is judged. The clock is stopped on 1 March 2099.
 */
#[Group('rbac')]
final class LapCountingGrantTest extends RbacDbTestCase
{
    private function refusalOf(callable $attempt): ?string
    {
        try {
            $attempt();
        } catch (GrantRefused $refused) {
            return $refused->reason;
        }
        return null;
    }

    /**
     * SITUATION: a platform admin gives Davi "lap_counter" on the judged
     * prova ZZB.
     * EXPECTED: refused, saying why (ROLE_NOT_FOR_THIS_PROVA), and nothing
     * written.
     */
    public function testALapCounterIsRefusedOnAJudgedProva(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->newRequest();

        $refusal = $this->refusalOf(fn() => $this->rbac->granting->grant($this->user('admin'), $this->user('davi'), 'lap_counter', ScopeNode::prova('96BR', 'ZZB')));

        $this->assertSame(GrantRefused::ROLE_NOT_FOR_THIS_PROVA, $refusal);
        $this->assertSame([], $this->grantRows('davi'));
    }

    /**
     * SITUATION: the same admin gives Davi "lap_counter" on ZZA, which has
     * lap counting, and gives Eli "judge" on the judged ZZB.
     * EXPECTED: both given. Only the lap-counting roles are limited.
     */
    public function testTheRightProvasStillWork(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->newRequest();

        $this->rbac->granting->grant($this->user('admin'), $this->user('davi'), 'lap_counter', ScopeNode::prova('96BR', 'ZZA'));
        $this->rbac->granting->grant($this->user('admin'), $this->user('eli'), 'judge', ScopeNode::prova('96BR', 'ZZB'));
        $this->newRequest();

        $this->assertTrue($this->can('davi', Permission::CONTAGEM_COUNT, ScopeNode::prova('96BR', 'ZZA')));
        $this->assertTrue($this->can('eli', Permission::PROVA_ENTER_SCORES, ScopeNode::prova('96BR', 'ZZB')));
    }

    /**
     * SITUATION: several places at once (the role page's way): ZZA and ZZB
     * for a pit logger.
     * EXPECTED: all or nothing, as always with grantOnMany: ZZB is refused,
     * so nothing is given, not even ZZA.
     */
    public function testSeveralPlacesAtOnceAreAllOrNothing(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->newRequest();

        $refusals = null;
        try {
            $this->rbac->granting->grantOnMany($this->user('admin'), $this->user('davi'), 'pit_logger', [ScopeNode::prova('96BR', 'ZZA'), ScopeNode::prova('96BR', 'ZZB')]);
        } catch (BatchRefused $batch) {
            // Which place was refused, and why: "prova:96BR/ZZB" => reason.
            $refusals = [];
            foreach ($batch->refusals as $r) {
                $refusals[$r['node']->key()] = $r['refused']->reason;
            }
        }

        $this->assertSame(['prova:96BR/ZZB' => GrantRefused::ROLE_NOT_FOR_THIS_PROVA], $refusals, 'only ZZB, and why');
        $this->assertSame([], $this->grantRows('davi'), 'nothing given, not even ZZA');
    }

    /**
     * SITUATION: Carla controls the race of the JUDGED prova ZZB (she is
     * its judge, which carries contagem.control) and, through the lap
     * counting's "Usuários" page, adds Davi as a counter there.
     * EXPECTED: refused for the same reason. That door hands out counters
     * only where there are laps to count.
     */
    public function testTheLapCountingPageCannotGiveACounterOnAJudgedProva(): void
    {
        $this->giveDirectly($this->user('carla'), 'judge', ScopeNode::prova('96BR', 'ZZB'));
        $this->newRequest();

        $refusal = $this->refusalOf(fn() => $this->rbac->granting->grantByAuthority(
            Permission::CONTAGEM_CONTROL, $this->user('carla'), $this->user('davi'), 'lap_counter', ScopeNode::prova('96BR', 'ZZB')
        ));

        $this->assertSame(GrantRefused::ROLE_NOT_FOR_THIS_PROVA, $refusal);
        $this->assertSame([], $this->grantRows('davi'));
    }
}
