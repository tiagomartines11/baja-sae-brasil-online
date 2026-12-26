<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The two pages that send phone notifications, through the real pages
 * (BAJAAPP-115): juiz/admin_push.php and the queue manager's
 * fila/filaadmin.php (act=push).
 *
 * The rule (Baja\Site\PushAudience, tested on its own in
 * tests/Unit/Site/PushAudienceTest.php): only this event's own teams, and
 * only their subscribers in this event. Here we check that the pages apply
 * it to what a form sends.
 *
 * NOTHING IS SENT FOR REAL: the page runner blanks the OneSignal key
 * (run-juiz-page.php), and without it OneSignalClient never calls out.
 */
#[Group('rbac')]
final class PushPagesTest extends RbacPageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Teams 12 and 13 in 96BR; "evt" manages 96BR (and so may notify about it).
        $team = $this->con->prepare("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado, desclassificado, presente) VALUES ('96BR', ?, 'ESCOLA DE TESTE', ?, 'SP', 0, 1)");
        $team->execute([12, 'EQUIPE DOZE']);
        $team->execute([13, 'EQUIPE TREZE']);
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('fila'), 'queue_manager', ScopeNode::fila('96BR', 1));
    }

    /**
     * SITUATION: the review's reproduction. "evt" sends, from 96BR's page,
     * the "teams" 26BR_psa (another event's audience) and 99 (no team of
     * 96BR).
     * USED TO: send to both: 26BR's subscribers, and the bare tag "99".
     * EXPECTED: neither is sent; the page names them as not teams of this event.
     */
    public function testTeamsOfOtherEventsAreNotSentTo(): void
    {
        $answer = $this->submitAs('evt', '96BR', 'admin_push.php', ['act' => 'send'], [
            'title' => 'Aviso', 'message' => 'Teste', 'teams' => ['26BR_psa', '99'],
        ]);

        $this->assertSame(200, $answer['status']);
        $this->assertStringContainsString('Não enviado para 26BR_psa, 99: não são equipes deste evento.', $answer['body']);
        $this->assertStringNotContainsString('Notificações enviadas para', $answer['body']);
        $this->assertStringNotContainsString('OneSignal', $answer['logged'], 'the client was not even asked');
    }

    /** The event's own team is still sent to (here, with no key, the page still reports it). */
    public function testTheEventsOwnTeamIsSentTo(): void
    {
        $answer = $this->submitAs('evt', '96BR', 'admin_push.php', ['act' => 'send'], [
            'title' => 'Aviso', 'message' => 'Teste', 'teams' => ['12', '26BR_psa'],
        ]);

        $this->assertStringContainsString('Notificações enviadas para: Equipe #12', $answer['body']);
        $this->assertStringContainsString('Não enviado para 26BR_psa', $answer['body']);
        // The client was asked once (for team 12), and stopped there: no key.
        $this->assertSame(1, substr_count($answer['logged'], 'OneSignal: no ONESIGNAL_AUTH configured; notification not sent'));
    }

    /**
     * SITUATION: the queue manager's page, which sends "your number is
     * coming" to a team, is sent another event's tag as the team.
     * USED TO: send it, as admin_push.php did.
     * EXPECTED: refused (400, "Essa equipe não é deste evento.").
     */
    public function testTheQueuePageOnlyNotifiesTeamsOfTheQueuesEvent(): void
    {
        $answer = $this->submitToQueuePageAs('fila', 'filaadmin.php', [
            'evento' => '96BR', 'fila' => '1', 'act' => 'push', 'heading' => 'Fila', 'msg' => 'Sua vez', 'filter' => '26BR_psa',
        ]);

        $this->assertSame(400, $answer['status']);
        $this->assertSame(['success' => false, 'error' => 'Essa equipe não é deste evento.'], json_decode($answer['body'], true));
        $this->assertStringNotContainsString('OneSignal', $answer['logged'], 'the client was not even asked');
    }

    /** A team of the queue's event is accepted there. */
    public function testTheQueuePageNotifiesATeamOfTheEvent(): void
    {
        $answer = $this->submitToQueuePageAs('fila', 'filaadmin.php', [
            'evento' => '96BR', 'fila' => '1', 'act' => 'push', 'heading' => 'Fila', 'msg' => 'Sua vez', 'filter' => '13',
        ]);

        $this->assertSame(200, $answer['status']);
        $this->assertTrue(json_decode($answer['body'], true)['success']);
        $this->assertStringContainsString('OneSignal: no ONESIGNAL_AUTH configured', $answer['logged'], 'the client was asked (and, with no key, sent nothing)');
    }
}
