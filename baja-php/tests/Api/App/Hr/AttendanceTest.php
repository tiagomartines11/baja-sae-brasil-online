<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The attendance's endpoints: who works today, and marking who came.
 *
 * The rules are tested in PresencasTest. Here: WHO GETS WHAT. These addresses
 * ask only for a login, so nothing but the service stands between them and
 * everybody. That is why WhoMayTest, which goes through HR's endpoints,
 * leaves them to this file.
 *
 *     who                              sees, and marks
 *     --------------------------------------------------------------
 *     HR of this program               every activity, at any time
 *     leads Projeto                    Projeto, until two days after
 *     only reads this program          sees every activity, marks nothing
 *     HR of another program, a volunteer, a visitor     nothing
 *
 * THE SCENE: on Wednesday, Ana is in Projeto and Bia in Final.
 */
#[Group('voluntarios')]
final class AttendanceTest extends AllocationApiTestCase
{
    private Caller $leader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->put('Bia', $this->line('final', self::WED));
        $user = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->activity('projeto')));
        $this->leader = new Caller(800000 + (int) $user->getUserId(), 'lider', $user);
        $this->clock->moveTo(self::WED . ' 09:00:00');
    }

    private function day(?Caller $who, string $more = ''): Answer
    {
        return $this->get($who, "manage/volunteers/attendance/day?round={$this->rodada}$more");
    }

    private function mark(?Caller $who, string $name, string $activity, mixed $mark, mixed $seen = null, string $day = self::WED): Answer
    {
        return $this->post($who, 'manage/volunteers/attendance/mark', [
            'round' => $this->rodada, 'day' => $day, 'marks' => [['person' => $this->people[$name], 'activity' => $this->activity($activity), 'mark' => $mark, 'seen' => $seen]],
        ]);
    }

    /** What the page shows, in short. @return array<string, array<string, ?string>> activity => first name => mark */
    private function shown(Caller $who): array
    {
        $answer = $this->day($who);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return array_map(static fn(array $a): array => array_map(static fn(array $p): ?string => $p['mark'], self::byFirstName($a['people'])), array_column($answer->body['activities'], null, 'name'));
    }

    /** The leader finds the event without knowing its number, sees Ana, and marks her. HR sees it, and by whom. */
    public function testTheLeaderMarks(): void
    {
        $rounds = $this->get($this->leader, 'manage/volunteers/attendance')->body['rounds'];
        $this->assertSame([[$this->rodada, '2099-03-23']], array_map(static fn(array $r): array => [$r['id'], $r['until']], $rounds));
        $this->assertSame(['Projeto' => ['Ana' => null]], $this->shown($this->leader));

        $answer = $this->mark($this->leader, 'Ana', 'projeto', 'part');
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        [$result] = $answer->body['results'];
        $this->assertSame(['saved', 'part', true, null], [$result['result'], $result['mark'], $result['is_mine'], $result['reason']]);

        $this->assertSame(['Projeto' => ['Ana' => 'part'], 'Final' => ['Bia' => null]], $this->shown($this->rh));
        $day = $this->day($this->rh)->body;
        $this->assertSame([[['from' => '08:00', 'to' => '18:00']], $this->leader->user->getUsername()], [$day['activities'][0]['people'][0]['hours'], $day['activities'][0]['people'][0]['by']]);
        $this->assertSame([self::WED, null, 2, 1, 1], [$day['day'], $day['until'], $day['days'][0]['places'], $day['days'][0]['part'], $day['days'][0]['unmarked']]);
    }

    /** HR marked Ana absent while the leader's phone was offline. The phone is told, with who, and nothing is written over. */
    public function testSomebodyElseMarkedMeanwhile(): void
    {
        $this->mark($this->rh, 'Ana', 'projeto', 'absent');
        [$result] = $this->mark($this->leader, 'Ana', 'projeto', 'came')->body['results'];
        $this->assertSame(['other', 'absent', false, $this->rh->user->getUsername()], [$result['result'], $result['mark'], $result['is_mine'], $result['by']]);
        $this->assertSame(['Ana' => 'absent'], $this->shown($this->leader)['Projeto']);
        $this->assertSame('saved', $this->mark($this->leader, 'Ana', 'projeto', 'came', 'absent')->body['results'][0]['result']);
    }

    /** Projeto only: Final is not theirs. The answer does not say what is marked there. */
    public function testOnlyTheirActivity(): void
    {
        $this->mark($this->rh, 'Bia', 'final', 'absent');
        [$result] = $this->mark($this->leader, 'Bia', 'final', 'came', 'absent')->body['results'];
        $this->assertSame(['refused', null, null], [$result['result'], $result['mark'], $result['by']]);
        $this->assertNotNull($result['reason']);
        $this->assertStringNotContainsString('Bia', (string) json_encode($this->day($this->leader)->body));
    }

    /** Nobody else gets anything, and a round that does not exist looks the same as one that is not theirs. */
    public function testNobodyElse(): void
    {
        $elsewhere = $this->with('volunteer_hr', 'AERO', 'fora');
        foreach ([$this->callers['Ana'], $elsewhere] as $who) {
            $this->assertSame([], $this->get($who, 'manage/volunteers/attendance')->body['rounds']);
            $refused = $this->day($who);
            $this->assertRefused(403, 'forbidden', $refused);
            $this->assertSame($refused->body, $this->get($who, 'manage/volunteers/attendance/day?round=999999')->body);
            $this->assertRefused(403, 'forbidden', $this->mark($who, 'Ana', 'projeto', 'came'));
        }
        $this->assertRefused(401, 'not_logged_in', $this->get(null, 'manage/volunteers/attendance'));
        $this->assertRefused(401, 'not_logged_in', $this->day(null));
        $this->assertRefused(401, 'not_logged_in', $this->mark(null, 'Ana', 'projeto', 'came'));
        $this->assertSame(0, $this->quantas('voluntario_presenca'));
    }

    /** SAE's staff see who came, and cannot mark. With ?mine=1, the leader's page, there is nothing of theirs. */
    public function testWhoOnlyReads(): void
    {
        $reader = $this->with('volunteer_reader', 'ZZEXEMPLO', 'consulta');
        $this->mark($this->leader, 'Ana', 'projeto', 'came');
        $this->assertSame(['Projeto' => ['Ana' => 'came'], 'Final' => ['Bia' => null]], $this->shown($reader));
        $this->assertSame([false, false], array_column($this->day($reader)->body['activities'], 'may_mark'));
        $this->assertRefused(403, 'forbidden', $this->mark($reader, 'Bia', 'final', 'came'));
        $this->assertSame(1, $this->quantas('voluntario_presenca'));
        $this->assertSame(['Projeto'], array_column($this->day($this->leader, '&mine=1')->body['activities'], 'name'));
        $this->assertRefused(403, 'forbidden', $this->day($reader, '&mine=1'));
    }

    /** A leader's page has names, and no telephone, e-mail or photo. */
    public function testOnlyTheNames(): void
    {
        $this->assertSame(['id', 'name', 'hours', 'has_left', 'mark', 'by', 'at'], array_keys($this->day($this->leader)->body['activities'][0]['people'][0]));
    }

    /**
     * On the day after the event the role has ended. The leader still marks,
     * and the menu still has the link (leads_activity). The other pages of a
     * leader, with the telephones, are closed. Three days after, all of it is.
     */
    public function testTheTwoExtraDays(): void
    {
        // As HR's appointment leaves it: on the activity's list, and the role until the last day.
        $userId = (int) $this->leader->user->getUserId();
        $leo = $this->s->pessoas->criar(['nome' => 'Leo Teste'], 'manual');
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE pessoa_id = ?', [$userId, $leo]);
        $this->banco->inserir('voluntario_atividade_lider', ['atividade_id' => $this->activity('projeto'), 'pessoa_id' => $leo, 'criado_em' => '2099-01-10 10:00:00']);
        $this->banco->executar('UPDATE user_role SET valid_until = ? WHERE user_id = ?', [self::SAT . ' 23:59:59', $userId]);
        $people = 'manage/volunteers/activity/people?prog=ZZEXEMPLO&activity=' . $this->activity('projeto');
        foreach (['2099-03-21' => [200, 200, true], '2099-03-22' => [200, 403, true], '2099-03-24' => [409, 403, false]] as $day => [$marks, $phones, $link]) {
            $this->clock->moveTo("$day 09:00:00");
            $this->novaRequisicao();
            $this->assertSame($marks, $this->day($this->leader)->status, "$day: attendance");
            $this->assertSame($phones, $this->post($this->leader, $people, ['filters' => new \stdClass(), 'page' => 1])->status, "$day: telephones");
            $this->assertSame($link, $this->get($this->leader, 'session')->body['user']['leads_activity'], "$day: the link");
        }
    }

    /** What is not a mark is refused before anything is written. */
    public function testNonsense(): void
    {
        $this->assertRefused(422, 'invalid_fields', $this->mark($this->rh, 'Ana', 'projeto', 'maybe'));
        $this->assertRefused(422, 'invalid_fields', $this->mark($this->rh, 'Ana', 'projeto', 'came', 7));
        $this->assertRefused(422, 'invalid_fields', $this->post($this->rh, 'manage/volunteers/attendance/mark', ['round' => $this->rodada, 'day' => self::WED, 'marks' => ['Ana']]));
        $this->assertRefused(422, 'not_possible_now', $this->mark($this->rh, 'Ana', 'projeto', 'came', null, self::THU));
        $this->assertSame(0, $this->quantas('voluntario_presenca'));
    }
}
