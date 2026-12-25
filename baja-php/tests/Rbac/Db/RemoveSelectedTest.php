<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Removing several roles at once on a user's page, juiz/admin_usuario.php
 * (BAJAAPP-116, asked for on staging), through the real page.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * The page lists a user's roles, each with a "Remover" button. Now each
 * row the viewer may remove also has a checkbox, and "Remover selecionados"
 * under the table removes every ticked one in one go. It is all or nothing
 * (RoleGranting::revokeMany): if one of them cannot be removed, none is.
 *
 * The second table ("Papéis dados por ...") has the same: checkboxes and
 * "Remover selecionados", next to its "Remover todos".
 *
 * What a page sends cannot be trusted: a crafted request could tick a role
 * the viewer may not remove, or another user's. Those ids are left out
 * before anything is removed.
 */
#[Group('rbac')]
final class RemoveSelectedTest extends RbacPageTestCase
{
    /** The ids of the checkboxes of a table ("remover-selecionados" or "remover-dados-selecionados"). @return int[] */
    private static function ticks(string $html, string $form): array
    {
        preg_match_all('#<input type="checkbox" name="grant_ids\[\]" value="(\d+)" form="' . preg_quote($form, '#') . '"#', $html, $m);
        return array_map('intval', $m[1]);
    }

    private function removeSelected(string $viewer, int $userId, array $grantIds): array
    {
        return $this->submitAs($viewer, '96BR', 'admin_usuario.php', ['id' => (string) $userId, 'act' => 'revoke_selected'], ['grant_ids' => array_map('strval', $grantIds)]);
    }

    /**
     * SITUATION: Joana judges ZZA and ZZB of 96BR and runs a queue. The admin
     * ticks ZZA and the queue and presses "Remover selecionados".
     * EXPECTED: those two are removed, ZZB stays, and the page says
     * "2 papéis removidos."
     */
    public function testTheTickedRolesAreRemovedAndTheOthersStay(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $zza = $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $zzb = $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZB'));
        $fila = $this->giveDirectly($this->user('joana'), 'queue_manager', ScopeNode::fila('96BR', '1'));
        $joana = $this->user('joana');

        $page = $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => (string) $joana]);
        $this->assertEqualsCanonicalizing([$zza, $zzb, $fila], self::ticks($page['body'], 'remover-selecionados'), 'a box on every role');
        $this->assertStringContainsString('id="remover-selecionados-botao"', $page['body']);

        $sent = $this->removeSelected('admin', $joana, [$zza, $fila]);
        $this->assertSame(302, $sent['status']);

        $revoked = [];
        foreach ($this->grantRows('joana') as $row) {
            $revoked[(int) $row['grant_id']] = $row['revoked_at'] !== null;
        }
        $this->assertSame([$zza => true, $zzb => false, $fila => true], $revoked);

        $after = $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => (string) $joana, 'ok' => 'removido', 'n' => '2']);
        $this->assertStringContainsString('2 papéis removidos.', $after['body']);
    }

    /**
     * SITUATION: an event manager of 96BR opens Maria's page. Maria is
     * judge of 96BR/ZZA and program manager of BAJA.
     * EXPECTED: only ZZA has a box: the event manager cannot take away a
     * role on the program above their event. A crafted request that ticks
     * the program role too, and Lia's role (another user), removes ZZA
     * only: the others are left out before anything is removed.
     */
    public function testOnlyWhatTheViewerMayRemoveIsRemoved(): void
    {
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $zza = $this->giveDirectly($this->user('maria'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $programa = $this->giveDirectly($this->user('maria'), 'program_manager', ScopeNode::programa('BAJA'));
        $outro = $this->giveDirectly($this->user('lia'), 'judge', ScopeNode::prova('96BR', 'ZZB'));
        $maria = $this->user('maria');

        $page = $this->openAs('evt', '96BR', 'admin_usuario.php', ['id' => (string) $maria]);
        $this->assertSame([$zza], self::ticks($page['body'], 'remover-selecionados'), 'no box on the program role');

        $this->assertSame(302, $this->removeSelected('evt', $maria, [$zza, $programa, $outro])['status']);

        // grant id => removed?
        $removed = [];
        foreach ([...$this->grantRows('maria'), ...$this->grantRows('lia')] as $row) {
            $removed[(int) $row['grant_id']] = $row['revoked_at'] !== null;
        }
        $this->assertTrue($removed[$zza], 'ZZA removed');
        $this->assertFalse($removed[$programa], 'the program role stays');
        $this->assertFalse($removed[$outro], "Lia's role (another user) stays");
    }

    /** Nothing ticked: nothing removed, and the page asks to tick something. */
    public function testNothingTickedSaysSo(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZA'));

        $sent = $this->removeSelected('admin', $this->user('joana'), []);

        $this->assertSame(200, $sent['status']);
        $this->assertStringContainsString('Marque pelo menos um papel para remover.', $sent['body']);
        $this->assertNull($this->grantRows('joana')[0]['revoked_at']);
    }

    /**
     * SITUATION: the admin removes Maria's program role. Maria had given
     * Sergio and Lia roles; they now appear under "Papéis dados por maria",
     * each with a box. The admin ticks Lia's only.
     * EXPECTED: Lia's is removed, Sergio's stays.
     */
    public function testTheRolesAUserGaveCanBeRemovedSelectively(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $maria = $this->user('maria');
        $sergios = $this->givenAs('maria', 'sergio', 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $lias = $this->givenAs('maria', 'lia', 'judge', ScopeNode::prova('96BR', 'ZZB'));

        $page = $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => (string) $maria]);
        $this->assertEqualsCanonicalizing([$sergios, $lias], self::ticks($page['body'], 'remover-dados-selecionados'));

        $sent = $this->submitAs('admin', '96BR', 'admin_usuario.php', ['id' => (string) $maria, 'act' => 'revoke_given'], ['grant_ids' => [(string) $lias]]);
        $this->assertSame(302, $sent['status']);
        $this->assertNotNull($this->grantRows('lia')[0]['revoked_at'], "Lia's removed");
        $this->assertNull($this->grantRows('sergio')[0]['revoked_at'], "Sergio's stays");
    }

    /** A grant written straight to the table as given by $granter. */
    private function givenAs(string $granter, string $user, string $role, ScopeNode $node): int
    {
        $this->con->prepare(
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
             SELECT ?, role_id, ?, ?, ?, '2099-01-01 00:00:00', NULL FROM role WHERE code = ?"
        )->execute([$this->user($user), $node->type->value, $node->id, $this->user($granter), $role]);
        return (int) $this->con->lastInsertId();
    }
}
