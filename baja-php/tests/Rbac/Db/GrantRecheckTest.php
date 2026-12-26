<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Delegation\BatchRefused;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\RbacServices;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * A granter revoked by someone else WHILE their own request is running
 * (BAJAAPP-115).
 *
 * BACKGROUND
 *
 * Each web request reads a user's grants once and keeps them for the rest
 * of the request (Authorizer). That is fine for answering "may they open
 * this page?". It is not fine for the moment a grant is WRITTEN: if the
 * granter's own grant is revoked by another request in between, the
 * write must not go through on the strength of what was read earlier.
 *
 * HOW THE TEST STANDS IN FOR TWO REQUESTS
 *
 * Two separate sets of RBAC objects (RbacServices) play two web requests,
 * as on the server, where each request builds its own:
 *   - $mariaRequest is Maria's request, which has already read her grants;
 *   - $this->rbac is the platform admin's request, which revokes Maria.
 * They share the database, and run one after the other in this process.
 * (A real race between two PHP processes is not reproduced here: the fix
 * is that the check runs inside the writing transaction, on rows read
 * with FOR UPDATE, and that is what these tests exercise.)
 */
#[Group('rbac')]
final class GrantRecheckTest extends RbacDbTestCase
{
    private int $mariasGrant;
    private RbacServices $mariaRequest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        // Maria manages the BAJA program, given by the admin.
        $this->mariasGrant = $this->rbac->granting->grant($this->user('admin'), $this->user('maria'), 'program_manager', ScopeNode::programa('BAJA'));

        // Maria's request starts and reads her grants (any question does).
        $this->mariaRequest = RbacServices::create($this->con, $this->clock, fn() => null);
        $this->assertTrue($this->mariaRequest->authorizer->can($this->user('maria'), Permission::ROLE_GRANT, ScopeNode::programa('BAJA')));

        // Meanwhile, the admin's request revokes her, and commits.
        $this->newRequest();
        $this->rbac->granting->revoke($this->user('admin'), $this->mariasGrant);
    }

    /**
     * SITUATION: Maria's request, which still remembers her as program
     * manager, now gives Sergio a judge role.
     * USED TO: be written, because the check used the remembered grants.
     * EXPECTED: refused (she holds nothing now), and nothing written.
     */
    public function testARevokedGranterCannotGiveARoleOnWhatTheirRequestRemembered(): void
    {
        try {
            $this->mariaRequest->granting->grant($this->user('maria'), $this->user('sergio'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
            $this->fail('The revoked granter could still grant.');
        } catch (GrantRefused $refused) {
            $this->assertSame(GrantRefused::NO_ROLE_GRANT, $refused->reason);
        }
        $this->assertSame([], $this->grantRows('sergio'));
    }

    /** The same through grantOnMany (the role page's form). */
    public function testTheSameHoldsForSeveralPlacesAtOnce(): void
    {
        try {
            $this->mariaRequest->granting->grantOnMany($this->user('maria'), $this->user('sergio'), 'judge', [ScopeNode::prova('96BR', 'ZZA'), ScopeNode::prova('96BR', 'ZZB')]);
            $this->fail('The revoked granter could still grant.');
        } catch (BatchRefused $refused) {
            $this->assertCount(2, $refused->refusals, 'both places are refused');
        }
        $this->assertSame([], $this->grantRows('sergio'));
    }

    /**
     * SITUATION: before the revoke, Maria had made Sergio a judge. Her
     * request, still remembering her as program manager, tries to take
     * that judge role away.
     * EXPECTED: refused too: revoking is checked on fresh grants as well.
     */
    public function testARevokedGranterCannotRevokeEither(): void
    {
        // Made by the admin, so it is still there; Maria could have revoked it before.
        $sergiosGrant = $this->rbac->granting->grant($this->user('admin'), $this->user('sergio'), 'judge', ScopeNode::prova('96BR', 'ZZA'));

        try {
            $this->mariaRequest->granting->revoke($this->user('maria'), $sergiosGrant);
            $this->fail('The revoked granter could still revoke.');
        } catch (GrantRefused $refused) {
            $this->assertSame(GrantRefused::NO_ROLE_GRANT, $refused->reason);
        }
        $this->assertNull($this->grantRows('sergio')[0]['revoked_at']);
    }

    /**
     * SITUATION: the opposite case, to show the check is not just "always
     * refuse": a granter who is NOT revoked, in a request that read their
     * grants earlier.
     * EXPECTED: the grant is written as usual.
     */
    public function testAGranterStillHoldingTheirGrantGrantsAsUsual(): void
    {
        $this->giveDirectly($this->user('nina'), 'program_manager', ScopeNode::programa('BAJA'));
        $ninaRequest = RbacServices::create($this->con, $this->clock, fn() => null);
        $this->assertTrue($ninaRequest->authorizer->can($this->user('nina'), Permission::ROLE_GRANT, ScopeNode::programa('BAJA')));

        $ninaRequest->granting->grant($this->user('nina'), $this->user('sergio'), 'judge', ScopeNode::prova('96BR', 'ZZA'));

        $this->assertCount(1, $this->grantRows('sergio'));
    }
}
