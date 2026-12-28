<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The page that sends phone notifications, juiz/admin_push.php, through the
 * real page (BAJAAPP-115). The queues' own notifications are in
 * tests/Fila/Db/NoticesTest.php.
 *
 * The rule (Baja\Site\PushAudience, tested on its own in
 * tests/Unit/Site/PushAudienceTest.php): only this event's own teams, and
 * only their subscribers in this event. Here we check that the page applies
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
}
