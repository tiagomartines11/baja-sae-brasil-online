<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * RoleGranting::previewEnd() (BAJAAPP-116): the end a grant WOULD get,
 * for the note next to "Até" on the role page, without giving it.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * When a role is given with no end date, the RBAC core picks one: the
 * event's last day at 23:59:59, never later than the end of the giver's
 * own access (docs/rbac.md, "Expiry"). The page wants to SHOW that date
 * before the button is pressed. If it worked the date out with code of
 * its own, the two could drift apart; so it asks previewEnd(), which runs
 * the same checks as grant() and writes nothing.
 *
 * The test's clock is stopped at 1 March 2099, 10:00; 96BR runs 10 to 12
 * March 2099; 96SE has no end date (RbacDbTestCase).
 */
#[Group('rbac')]
final class PreviewEndTest extends RbacDbTestCase
{
    /** previewEnd() as $granter; the refusal's reason when it refuses. */
    private function preview(string $granter, string $role, ScopeNode $node, ?string $requested = null): string
    {
        try {
            $end = $this->rbac->granting->previewEnd($this->user($granter), $role, $node, $requested === null ? null : self::at($requested));
            return $end === null ? 'no end' : self::stored($end);
        } catch (GrantRefused $refused) {
            return 'refused: ' . $refused->reason;
        }
    }

    /**
     * The same end grant() then writes, and nothing written by the preview
     * itself (no grant, no audit row).
     */
    public function testThePreviewIsTheEndTheGrantGets(): void
    {
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));

        $preview = $this->preview('evt', 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->assertSame([], $this->grantRows('judge'), 'the preview gives nothing');
        $this->assertSame([], $this->auditRows(), 'and writes no audit row');

        $this->rbac->granting->grant($this->user('evt'), $this->user('judge'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->assertSame('2099-03-12 23:59:59', $preview);
        $this->assertSame($preview, $this->grantRows('judge')[0]['valid_until']);
    }

    /** The giver's own end brings it forward, as for grant(). */
    public function testThePreviewIsCappedByTheGiversEnd(): void
    {
        $this->giveDirectly($this->user('head'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'), '2099-03-05 18:00:00');

        $this->assertSame('2099-03-05 18:00:00', $this->preview('head', 'judge', ScopeNode::prova('96BR', 'ZZA')));
        $this->assertSame('refused: ' . GrantRefused::VALID_UNTIL_AFTER_GRANTER, $this->preview('head', 'judge', ScopeNode::prova('96BR', 'ZZA'), '2099-03-10 23:59:59'));
    }

    /** It refuses exactly when grant() would: no end date, an end gone, a place the giver does not cover. */
    public function testThePreviewRefusesAsTheGrantWould(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('head'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->con->exec("UPDATE evento SET data_inicio = '2099-02-01', data_fim = '2099-02-02' WHERE evento_id = '96SU'");
        $this->newRequest();

        $this->assertSame('refused: ' . GrantRefused::VALID_UNTIL_REQUIRED, $this->preview('admin', 'judge', ScopeNode::prova('96SE', 'ZZA')));
        $this->assertSame('refused: ' . GrantRefused::VALID_UNTIL_IN_PAST, $this->preview('admin', 'judge', ScopeNode::prova('96SU', 'ZZA')));
        $this->assertSame('refused: ' . GrantRefused::NO_ROLE_GRANT, $this->preview('head', 'judge', ScopeNode::prova('96BR', 'ZZB')));
        $this->assertSame('refused: ' . GrantRefused::UNKNOWN_ROLE, $this->preview('admin', 'no_such_role', ScopeNode::prova('96BR', 'ZZA')));
    }

    /** A program role from someone whose access never ends: no end. */
    public function testAProgramRoleHasNoEnd(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());

        $this->assertSame('no end', $this->preview('admin', 'program_manager', ScopeNode::programa('BAJA')));
    }
}
