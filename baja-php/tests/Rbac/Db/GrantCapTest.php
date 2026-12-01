<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * How long a grant may last, when the granter's own rights end at
 * different times (BAJAAPP-115).
 *
 * BACKGROUND
 *
 * A grant must never outlive the rights of the person who made it: a head
 * judge whose access ends on Friday cannot make a judge until next year.
 * Before this fix, "the rights" meant only the granter's right to GIVE
 * roles (role.grant). But a role carries other permissions too (enter
 * scores, manage the event...), and the granter may hold those through a
 * different grant, one that ends sooner.
 *
 * THE SITUATION THE REVIEW FOUND
 *
 * Ursula holds two grants:
 *   - a custom role "zz_grantor" (only role.grant) on the whole BAJA
 *     program, with NO end;
 *   - event_manager on the event 96BR, ending 20 March 2099.
 * She gives Vitor event_manager on 96BR "until 1 January 2100". That was
 * accepted: her role.grant never ends. But she only holds "manage 96BR"
 * until 20 March, and she handed it on for ten months longer.
 *
 * THE RULE NOW
 *
 * The cap is the EARLIEST, over every permission of the role being given
 * (and role.grant), of the latest end among the granter's grants that
 * give that permission at that place.
 *
 * The test's clock is stopped at 1 March 2099, 10:00 (RbacDbTestCase).
 */
#[Group('rbac')]
final class GrantCapTest extends RbacDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A role that may only give roles: no other permission.
        $this->createRole('zz_grantor', [ScopeType::PROGRAMA], [Permission::ROLE_GRANT]);
        $this->giveDirectly($this->user('ursula'), 'zz_grantor', ScopeNode::programa('BAJA'));
        $this->giveDirectly($this->user('ursula'), 'event_manager', ScopeNode::evento('96BR'), '2099-03-20 23:59:59');
        $this->newRequest();
    }

    /**
     * SITUATION: the review's reproduction. Ursula asks for an end after
     * her own event_manager grant ends.
     * USED TO: be accepted, because only her role.grant (no end) was looked at.
     * EXPECTED: refused, saying the date is after her own access; nothing written.
     */
    public function testAnEndAfterTheGrantersHoldOnTheRolesPermissionsIsRefused(): void
    {
        try {
            $this->rbac->granting->grant($this->user('ursula'), $this->user('vitor'), 'event_manager', ScopeNode::evento('96BR'), self::at('2100-01-01 00:00:00'));
            $this->fail('A grant lasting longer than the granter holds the event was accepted.');
        } catch (GrantRefused $refused) {
            $this->assertSame(GrantRefused::VALID_UNTIL_AFTER_GRANTER, $refused->reason);
        }
        $this->assertSame([], $this->grantRows('vitor'), 'nothing was given');
    }

    /**
     * SITUATION: Ursula gives the same role and lets the end be decided for
     * her (no date).
     * EXPECTED: the default (96BR's last day, 12 March, at 23:59:59) is
     * earlier than her 20 March: it stays 12 March.
     */
    public function testTheDefaultEndStaysWhenItIsEarlierThanTheCap(): void
    {
        $this->rbac->granting->grant($this->user('ursula'), $this->user('vitor'), 'event_manager', ScopeNode::evento('96BR'));

        $this->assertSame('2099-03-12 23:59:59', $this->grantRows('vitor')[0]['valid_until']);
    }

    /**
     * SITUATION: Ursula's event_manager grant ends on 11 March at 18:00
     * instead, so before the default (12 March, 23:59:59).
     * EXPECTED: with no date asked, the new grant is brought forward to
     * 11 March, 18:00: never past her own hold on what she hands out.
     */
    public function testTheDefaultEndIsBroughtForwardToTheEarliestPermission(): void
    {
        $this->con->prepare("UPDATE user_role SET valid_until = '2099-03-11 18:00:00' WHERE user_id = ? AND scope_type = 'evento'")
            ->execute([$this->user('ursula')]);
        $this->newRequest();

        $this->rbac->granting->grant($this->user('ursula'), $this->user('vitor'), 'event_manager', ScopeNode::evento('96BR'));

        $this->assertSame('2099-03-11 18:00:00', $this->grantRows('vitor')[0]['valid_until']);
    }

    /**
     * SITUATION: a role that needs only what Ursula holds forever: zz_grantor
     * itself, given on the program.
     * EXPECTED: no cap from her event grant, which that role does not need:
     * a grant on a program has no default end, so it has none.
     */
    public function testPermissionsTheRoleDoesNotCarryDoNotCapIt(): void
    {
        $this->rbac->granting->grant($this->user('ursula'), $this->user('vitor'), 'zz_grantor', ScopeNode::programa('BAJA'));

        $this->assertNull($this->grantRows('vitor')[0]['valid_until']);
    }

    /**
     * SITUATION: the same request through grantOnMany, which is what the
     * role page's form uses (several places at once; here one, 96BR).
     * EXPECTED: the batch is refused for that place, for the same reason.
     */
    public function testTheSameCapAppliesToSeveralPlacesAtOnce(): void
    {
        try {
            $this->rbac->granting->grantOnMany($this->user('ursula'), $this->user('vitor'), 'event_manager', [ScopeNode::evento('96BR')], self::at('2100-01-01 00:00:00'));
            $this->fail('The batch was accepted.');
        } catch (\Baja\Rbac\Delegation\BatchRefused $refused) {
            $this->assertSame(GrantRefused::VALID_UNTIL_AFTER_GRANTER, $refused->refusals[0]['refused']->reason);
        }
        $this->assertSame([], $this->grantRows('vitor'));
    }
}
