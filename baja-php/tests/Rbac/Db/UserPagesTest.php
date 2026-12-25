<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * The user pages, through the real pages (BAJAAPP-115):
 *
 *   juiz/admin_usuarios.php   every user, with how many roles they hold
 *   juiz/admin_usuario.php    one user's roles; give and take them
 *   juiz/user.php             one user's score entries in this event
 *
 * Before the RBAC switch-over these were for the global admin only. Now
 * anyone who may give roles somewhere (role.grant) opens them, so they must
 * show only what that person's reach covers. Two stories:
 *
 *   SEEING TOO MUCH. A head judge of ONE prova saw every grant of every
 *   user (the platform admins included, and who gave them), and an event
 *   manager read a judge's typed scores from every other event, spoilers
 *   and all.
 *
 *   GRANTS LEFT BEHIND. When someone's role is taken away, the roles they
 *   gave to others stay (on purpose), and no page showed them. Now
 *   admin_usuario.php lists the grants a user gave that the viewer may
 *   take away, with "remove all", and points at them right after the
 *   giver's own role.grant is taken away.
 */
#[Group('rbac')]
final class UserPagesTest extends RbacPageTestCase
{
    protected function tearDown(): void
    {
        $this->con->exec("DELETE FROM log WHERE user LIKE 'zzrbac\\_%'");
        parent::tearDown();
    }

    /** A grant written straight to the table as given by $granter (giveDirectly() writes "the migration"). */
    private function givenBy(string $granter, string $user, string $role, ScopeNode $node): int
    {
        $this->con->prepare(
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
             SELECT ?, role_id, ?, ?, ?, '2099-01-01 00:00:00', NULL FROM role WHERE code = ?"
        )->execute([$this->user($user), $node->type->value, $node->id, $this->user($granter), $role]);
        return (int) $this->con->lastInsertId();
    }

    /** The grant ids in the "roles" list of an admin_usuario.php page. */
    private function grantsListed(string $html): array
    {
        preg_match_all('/<tr class="grant" data-grant="(\d+)"/', $html, $found);
        return array_map('intval', $found[1]);
    }

    /** The grant ids in the "given by this user" list. */
    private function givenListed(string $html): array
    {
        preg_match_all('/<tr class="dado" data-grant="(\d+)"/', $html, $found);
        return array_map('intval', $found[1]);
    }

    private function logEntry(string $user, string $pagina, array $dados): void
    {
        $this->con->prepare('INSERT INTO log (user, pagina, equipe, dados) VALUES (?, ?, 7, ?)')
            ->execute(['zzrbac_' . $user, $pagina, json_encode($dados)]);
    }

    // --- Seeing only what you cover ------------------------------------------------------

    /**
     * SITUATION: the review's reproduction. "hj" is head judge of the
     * prova 96BR/ZZA only (which carries role.grant there). They open the
     * role page of a platform admin, and of a judge of their own prova.
     * USED TO: show the platform admin's grant, and who gave it.
     * EXPECTED: the platform grant is not shown; the judge's grant on ZZA is.
     */
    public function testTheRolePageShowsOnlyGrantsTheViewerCovers(): void
    {
        $this->giveDirectly($this->user('hj'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'));
        $platformGrant = $this->giveDirectly($this->user('superadmin'), 'platform_admin', ScopeNode::platform());
        $judgeGrant = $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $otherProva = $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZB'));

        $adminPage = $this->openAs('hj', '96BR', 'admin_usuario.php', ['id' => (string) $this->user('superadmin')]);
        $this->assertSame([], $this->grantsListed($adminPage['body']), 'the platform admin\'s grant is not shown');
        $this->assertNotContains($platformGrant, $this->grantsListed($adminPage['body']));

        $judgePage = $this->openAs('hj', '96BR', 'admin_usuario.php', ['id' => (string) $this->user('joana')]);
        $this->assertSame([$judgeGrant], $this->grantsListed($judgePage['body']), 'only the grant on hj\'s own prova; not the one on ZZB');
        $this->assertNotContains($otherProva, $this->grantsListed($judgePage['body']));
    }

    /**
     * SITUATION: the list of users, for the same head judge.
     * EXPECTED: the platform admin's count of roles is 0 for them (they
     * cover none of them); Joana's is 1 (ZZA, not ZZB).
     */
    public function testTheUsersListCountsOnlyGrantsTheViewerCovers(): void
    {
        $this->giveDirectly($this->user('hj'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->giveDirectly($this->user('superadmin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZB'));

        $page = $this->openAs('hj', '96BR', 'admin_usuarios.php');

        $count = function (string $username) use ($page): ?int {
            $found = preg_match('#<td class="username">' . preg_quote($username, '#') . '</td>\s*(?:<\?php.*?\?>\s*)?<td[^>]*>(\d+)</td>#s', $page['body'], $m);
            return $found === 1 ? (int) $m[1] : null;
        };
        $this->assertSame(0, $count('zzrbac_superadmin'));
        $this->assertSame(1, $count('zzrbac_joana'));
    }

    /**
     * SITUATION: the review's reproduction. "evt" manages 96BR and opens
     * Joana's activity on /96BR/user.php. Joana typed scores in 96BR and in
     * 96SE.
     * USED TO: show both, so 96SE's scores leaked to 96BR's manager.
     * EXPECTED: only 96BR's.
     */
    public function testTheActivityLogShowsOnlyThisEvent(): void
    {
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->logEntry('joana', '96BR_ZZA', ['TEMPO' => 'VALOR-DE-96BR']);
        $this->logEntry('joana', '96SE_ZZA', ['TEMPO' => 'VALOR-DE-96SE']);

        $page = $this->openAs('evt', '96BR', 'user.php', ['id' => (string) $this->user('joana')]);

        $this->assertStringContainsString('VALOR-DE-96BR', $page['body']);
        $this->assertStringNotContainsString('VALOR-DE-96SE', $page['body']);
    }

    /**
     * SITUATION: 96BR has spoilers on and is not finished. Two viewers may
     * give roles in 96BR: "evt" (event manager, who may also edit and score
     * every prova) and "giver" (a custom role carrying role.grant only).
     * EXPECTED: evt sees Joana's ZZA entry; giver does not, and the page
     * says one entry was left out.
     */
    public function testDuringSpoilersOnlyViewersOfTheProvaSeeItsEntries(): void
    {
        $this->con->exec("UPDATE evento SET spoilers = 1, finalizado = 0 WHERE evento_id = '96BR'");
        $this->createRole('zz_role_giver', [ScopeType::EVENTO], [Permission::ROLE_GRANT]);
        $this->giveDirectly($this->user('giver'), 'zz_role_giver', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->logEntry('joana', '96BR_ZZA', ['TEMPO' => 'VALOR-SECRETO']);

        $byEvt = $this->openAs('evt', '96BR', 'user.php', ['id' => (string) $this->user('joana')]);
        $byGiver = $this->openAs('giver', '96BR', 'user.php', ['id' => (string) $this->user('joana')]);

        $this->assertStringContainsString('VALOR-SECRETO', $byEvt['body']);
        $this->assertStringNotContainsString('VALOR-SECRETO', $byGiver['body']);
        $this->assertStringContainsString('1 registro(s) não mostrado(s)', $byGiver['body']);
    }

    /**
     * SITUATION: Joana's teams' queue codes (not roles, shown read-only on
     * her role page): one for queue 1 of 96BR, one for a queue of 96SE.
     * "hj" may give roles only on 96BR/ZZA; "evt" manages 96BR.
     * EXPECTED: hj sees neither code; evt sees 96BR's only.
     */
    public function testTeamQueueCodesAreShownOnlyForQueuesTheViewerCovers(): void
    {
        $this->giveDirectly($this->user('hj'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->con->prepare("UPDATE user SET permissions = '| index | 96BR_FILA_1_42 | 96SE_FILA_1_42 |' WHERE user_id = ?")->execute([$this->user('joana')]);
        $joana = (string) $this->user('joana');

        $byHj = $this->openAs('hj', '96BR', 'admin_usuario.php', ['id' => $joana])['body'];
        $byEvt = $this->openAs('evt', '96BR', 'admin_usuario.php', ['id' => $joana])['body'];

        $this->assertStringNotContainsString('_FILA_', $byHj);
        $this->assertStringContainsString('96BR_FILA_1_42', $byEvt);
        $this->assertStringNotContainsString('96SE_FILA_1_42', $byEvt);
    }

    // --- The grants a user gave ------------------------------------------------------------

    /**
     * SITUATION: the review's story. The platform admin made Maria program
     * manager of BAJA; Maria made Sergio one too. The admin now takes
     * Maria's role away, on Maria's page.
     * EXPECTED: right after, Maria's page says the roles she gave are still
     * there and lists Sergio's, with "Remover todos (1)". Pressing it
     * removes Sergio's.
     */
    public function testAfterRemovingAGiversRoleTheRolesTheyGaveAreOfferedForRemoval(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $mariasGrant = $this->givenBy('admin', 'maria', 'program_manager', ScopeNode::programa('BAJA'));
        $sergiosGrant = $this->givenBy('maria', 'sergio', 'program_manager', ScopeNode::programa('BAJA'));
        $maria = (string) $this->user('maria');

        $revoked = $this->submitAs('admin', '96BR', 'admin_usuario.php', ['id' => $maria, 'act' => 'revoke'], ['grant_id' => (string) $mariasGrant]);
        $this->assertSame(302, $revoked['status']);
        $this->assertStringContainsString('davapapeis=1', $revoked['location']);

        $page = $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => $maria, 'ok' => 'removido', 'davapapeis' => '1']);
        $this->assertStringContainsString('id="aviso-dados"', $page['body'], 'the page points at what Maria gave');
        $this->assertSame([$sergiosGrant], $this->givenListed($page['body']));
        $this->assertStringContainsString('Remover todos (1)', $page['body']);
        $this->assertNull($this->grantRows('sergio')[0]['revoked_at'], 'nothing is removed by itself');

        $all = $this->submitAs('admin', '96BR', 'admin_usuario.php', ['id' => $maria, 'act' => 'revoke_given'], ['grant_ids' => [(string) $sergiosGrant]]);
        $this->assertSame(302, $all['status']);
        $this->assertNotNull($this->grantRows('sergio')[0]['revoked_at'], "Sergio's grant is removed");
    }

    /**
     * SITUATION: an event manager of 96BR opens Maria's page. Maria gave
     * Sergio a role on the whole BAJA program, and Lia a judge role on
     * 96BR/ZZA.
     * EXPECTED: only Lia's is listed: the event manager cannot take away a
     * grant on the program above their event.
     */
    public function testTheGivenListHoldsOnlyGrantsTheViewerMayRemove(): void
    {
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->givenBy('maria', 'sergio', 'program_manager', ScopeNode::programa('BAJA'));
        $liasGrant = $this->givenBy('maria', 'lia', 'judge', ScopeNode::prova('96BR', 'ZZA'));

        $page = $this->openAs('evt', '96BR', 'admin_usuario.php', ['id' => (string) $this->user('maria')]);

        $this->assertSame([$liasGrant], $this->givenListed($page['body']));
    }
}
