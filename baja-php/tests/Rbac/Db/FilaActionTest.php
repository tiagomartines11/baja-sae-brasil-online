<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Fila\Fila;
use Baja\Rbac\Authorization;
use Baja\Rbac\RbacServices;
use Baja\Rbac\SystemClock;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * fila/filaaction.php, the queue site's actions, through the real page
 * (BAJAAPP-115).
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * A queue (fila) has a manager, who runs it (queue_manager, a role), and
 * teams, who take tickets. A team's access is NOT a role: it is a code in
 * the old permission list, "<event>_FILA_<queue>_<team>", e.g.
 * 96BR_FILA_1_42 for team 42 on queue 1 of 96BR.
 *
 * WHAT USED TO GO WRONG
 *
 *   - Fila::checkPermissaoFila ignored its "managers only" argument. So a
 *     team member could use the manager's "addPermissao" and give their
 *     team's code to any username at all.
 *   - Three read operations had no check: getSenhas (every ticket, with
 *     teams and times), getSenhasCarro (one team's tickets) and filaAtual
 *     (the number being called).
 *
 * WHO CALLS THOSE THREE (searched in the code)
 *
 *   getSenhas       only the manager's page, fila/filaadmin.php
 *   getSenhasCarro  only the team's page, fila/senha.php
 *   filaAtual       those two pages
 * The public screen, fila/fila.php, reads what it shows on the server and
 * calls none of them. So none needs to stay public:
 *   getSenhas       the queue's manager;
 *   getSenhasCarro  that team (its code) or the manager;
 *   filaAtual       the manager or any team of the queue.
 */
#[Group('rbac')]
final class FilaActionTest extends RbacPageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Team 42's member, with the team's code for queue 1 of 96BR.
        $this->con->prepare("UPDATE user SET permissions = '| index | 96BR_FILA_1_42 |' WHERE user_id = ?")->execute([$this->user('team42')]);
        // The manager of queue 1.
        $this->giveDirectly($this->user('manager'), 'queue_manager', ScopeNode::fila('96BR', 1));
        // Somebody logged in with nothing on this queue.
        $this->user('stranger');
        // The checks this test makes in its own process (Fila::...) read
        // grants through Authorization: give it fresh objects, not the ones
        // an earlier test left in this process.
        Authorization::useServices(RbacServices::create($this->con, new SystemClock(), fn() => null));
    }

    protected function tearDown(): void
    {
        Authorization::useServices(null);
        parent::tearDown();
    }

    private function action(string $user, array $fields): array
    {
        return $this->submitToQueuePageAs($user, 'filaaction.php', $fields + ['evento_id' => '96BR', 'fila_id' => '1']);
    }

    /**
     * SITUATION: the team member asks addPermissao to give 96BR_FILA_1_42
     * to the username "zzrbac_friend".
     * USED TO: work (201).
     * EXPECTED: 403, and the friend gets nothing. The manager may (201).
     */
    public function testOnlyTheManagerGivesATeamsCodeToSomeone(): void
    {
        $byTeam = $this->action('team42', ['operacao' => 'addPermissao', 'equipe_id' => '42', 'novo_usuario' => 'zzrbac_friend']);
        $this->assertSame(403, $byTeam['status']);
        $this->assertFalse(Fila::checkPermissaoFila('zzrbac_friend', '96BR', '1', '42'), 'the friend got nothing');

        $byManager = $this->action('manager', ['operacao' => 'addPermissao', 'equipe_id' => '42', 'novo_usuario' => 'zzrbac_friend']);
        $this->assertSame(201, $byManager['status']);
        \Baja\Model\Map\UserTableMap::clearInstancePool();
        $this->assertTrue(Fila::checkPermissaoFila('zzrbac_friend', '96BR', '1', '42'));
    }

    /** checkPermissaoFila itself: with "managers only", a team's code is not enough. */
    public function testManagersOnlyMeansManagersOnly(): void
    {
        $this->assertTrue(Fila::checkPermissaoFila('zzrbac_team42', '96BR', '1', '42'), 'for their own team, as before');
        $this->assertFalse(Fila::checkPermissaoFila('zzrbac_team42', '96BR', '1', '42', true));
        $this->assertTrue(Fila::checkPermissaoFila('zzrbac_manager', '96BR', '1', '42', true));
    }

    /** Every ticket of the queue: the manager only. */
    public function testTheWholeQueueIsForTheManager(): void
    {
        $this->assertSame(403, $this->action('team42', ['operacao' => 'getSenhas'])['status']);
        $this->assertSame(403, $this->action('stranger', ['operacao' => 'getSenhas'])['status']);
        $this->assertSame(200, $this->action('manager', ['operacao' => 'getSenhas'])['status']);
    }

    /** One team's tickets: that team or the manager, not another team, not a stranger. */
    public function testATeamsTicketsAreForThatTeamAndTheManager(): void
    {
        $this->assertSame(200, $this->action('team42', ['operacao' => 'getSenhasCarro', 'carro' => '42'])['status']);
        $this->assertSame(403, $this->action('team42', ['operacao' => 'getSenhasCarro', 'carro' => '43'])['status']);
        $this->assertSame(403, $this->action('stranger', ['operacao' => 'getSenhasCarro', 'carro' => '42'])['status']);
        $this->assertSame(200, $this->action('manager', ['operacao' => 'getSenhasCarro', 'carro' => '42'])['status']);
    }

    /** The number being called: the manager and the queue's teams; not someone with nothing on it. */
    public function testTheCurrentNumberIsForTheManagerAndTheTeams(): void
    {
        $this->assertSame(200, $this->action('team42', ['operacao' => 'filaAtual'])['status']);
        $this->assertSame(200, $this->action('manager', ['operacao' => 'filaAtual'])['status']);
        $this->assertSame(403, $this->action('stranger', ['operacao' => 'filaAtual'])['status']);
        $this->assertSame(403, $this->submitToQueuePageAs('team42', 'filaaction.php', ['operacao' => 'filaAtual', 'evento_id' => '96BR', 'fila_id' => '2'])['status'],
            'team 42 has no code on queue 2');
    }
}
