<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Finding and taking away the grants a user GAVE (BAJAAPP-115).
 *
 * BACKGROUND
 *
 * When someone loses a role, the roles they gave to others while they had
 * it stay. That is on purpose (docs/rbac.md, "Expiry"): a head judge who
 * leaves does not take their judges with them. But nothing showed those
 * grants, so a platform admin removing a program manager could not see,
 * let alone remove, the program managers that person had made.
 *
 * WHAT IS NEW, IN THE CORE (the role page uses these)
 *
 *   GrantRepository::activeGrantedBy()   the active grants a user gave
 *   RoleGranting::mayRevoke()            may this person take this one away?
 *   RoleGranting::revokeMany()           take several away, all or nothing
 *
 * There is still no automatic cascade: a person decides.
 */
#[Group('rbac')]
final class GrantsGivenByUserTest extends RbacDbTestCase
{
    private int $mariasGrant;
    private int $sergiosGrant;

    protected function setUp(): void
    {
        parent::setUp();
        // The review's story: the platform admin makes Maria program manager
        // of BAJA; Maria makes Sergio one too, with no end; then the admin
        // takes Maria's away.
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->newRequest();
        $this->mariasGrant = $this->rbac->granting->grant($this->user('admin'), $this->user('maria'), 'program_manager', ScopeNode::programa('BAJA'));
        $this->newRequest();
        $this->sergiosGrant = $this->rbac->granting->grant($this->user('maria'), $this->user('sergio'), 'program_manager', ScopeNode::programa('BAJA'));
        $this->newRequest();
        $this->rbac->granting->revoke($this->user('admin'), $this->mariasGrant);
        $this->newRequest();
    }

    /**
     * SITUATION: Maria is out. What did she give?
     * EXPECTED: Sergio's grant is listed as given by her, and it is still
     * active: Sergio still manages the program (that part is unchanged).
     */
    public function testTheGrantsAUserGaveAreListedAfterTheyLeave(): void
    {
        $given = $this->rbac->grants->activeGrantedBy($this->user('maria'), $this->clock->now());

        $this->assertSame([$this->sergiosGrant], array_map(fn($g) => $g->id, $given));
        $this->assertTrue($this->can('sergio', Permission::EVENTO_MANAGE, ScopeNode::evento('96BR')));
    }

    /**
     * SITUATION: who may take Sergio's grant away?
     * EXPECTED: the platform admin may. An event manager of 96BR may not:
     * the grant is on the whole program, above their event.
     */
    public function testMayRevokeAnswersAsRevokeWould(): void
    {
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->newRequest();
        $sergios = $this->rbac->grants->activeGrantedBy($this->user('maria'), $this->clock->now())[0];

        $this->assertTrue($this->rbac->granting->mayRevoke($this->user('admin'), $sergios));
        $this->assertFalse($this->rbac->granting->mayRevoke($this->user('evt'), $sergios));
    }

    /**
     * SITUATION: the admin removes everything Maria gave, in one go.
     * EXPECTED: Sergio loses the role; the revoke is in the audit trail.
     */
    public function testRemovingEverythingAUserGave(): void
    {
        $this->rbac->granting->revokeMany($this->user('admin'), [$this->sergiosGrant]);
        $this->newRequest();

        $this->assertFalse($this->can('sergio', Permission::EVENTO_MANAGE, ScopeNode::evento('96BR')));
        $this->assertSame([], $this->rbac->grants->activeGrantedBy($this->user('maria'), $this->clock->now()));
        $last = $this->auditRows()[count($this->auditRows()) - 1];
        $this->assertSame('revoke', $last['action']);
        $this->assertSame((string) $this->sergiosGrant, (string) $last['grant_id']);
    }

    /**
     * SITUATION: "remove all" asked for two grants, one of which the person
     * may not take away: Nina, program manager of BAJA, asks for Sergio's
     * (in BAJA) and Otto's (on the AERO program, outside her reach).
     * EXPECTED: refused, and NEITHER is taken away: all or nothing.
     */
    public function testRemovingSeveralIsAllOrNothing(): void
    {
        $this->giveDirectly($this->user('nina'), 'program_manager', ScopeNode::programa('BAJA'));
        $aeroGrant = $this->giveDirectly($this->user('otto'), 'certificate_manager', ScopeNode::programa('AERO'));
        $this->newRequest();

        try {
            $this->rbac->granting->revokeMany($this->user('nina'), [$this->sergiosGrant, $aeroGrant]);
            $this->fail('One of the grants could not be revoked, yet the call succeeded.');
        } catch (GrantRefused $refused) {
            $this->assertSame(GrantRefused::NO_ROLE_GRANT, $refused->reason);
        }
        $this->assertNull($this->grantRows('sergio')[0]['revoked_at'], "Sergio's grant is still there");
        $this->assertNull($this->grantRows('otto')[0]['revoked_at']);
    }
}
