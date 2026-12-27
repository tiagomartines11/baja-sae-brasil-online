<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Model\UserQuery;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The demand of a round: how many people, on which day and for what. HR writes
 * all of it. Who leads an activity writes what is only theirs.
 *
 * The rules of a line are tested in AjustesDemandaTest and DemandasTest. Here:
 * what the page gets, what a leader must not get, and two people at once.
 *
 * The round is "Competição" of the made-up "Nacional 2099", from Wednesday 18
 * to Saturday 21 March 2099. "A line" is for example "Projeto, 6 people, on 20 March".
 */
#[Group('voluntarios')]
final class DemandTest extends HrApiTestCase
{
    private const DAY = '2099-03-20';

    /**
     * Making Ana a leader gives her a login (a row in `user`), as in real life.
     * It would stay in the database after the test, and PersonRecordTest, which
     * checks that signing up makes no login, would find it and fail.
     */
    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $logins = array_column($this->banco->linhas("SELECT user_id FROM pessoa WHERE criado_em >= '2099-01-01' AND user_id IS NOT NULL"), 'user_id');
            foreach ($logins as $id) {
                $this->banco->executar('DELETE FROM user_role WHERE user_id = ?', [$id]);
                $this->banco->executar('DELETE FROM user WHERE user_id = ?', [$id]);
            }
        }
        parent::tearDown();
    }

    /** The id of an activity of the round. */
    private function activity(string $code): int
    {
        return (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, $code]);
    }

    /** Somebody who leads one activity, and has no other permission. */
    private function leader(string $code, string $name = 'lea'): Caller
    {
        $user = $this->usuarioCom($name, 'activity_leader', ScopeNode::atividade($this->activity($code)));
        return new Caller(800000 + (int) $user->getUserId(), (string) $user->getUsername(), $user);
    }

    /** "" for HR; "&activity=12" for who leads that activity. */
    private function led(?string $code): string
    {
        return $code === null ? '' : '&activity=' . $this->activity($code);
    }

    private function read(Caller $caller, ?string $leads = null): array
    {
        $answer = $this->get($caller, "manage/volunteers/round/demand?prog=ZZEXEMPLO&round={$this->rodada}" . $this->led($leads));
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /** @param array<string, mixed> $body */
    private function change(Caller $caller, string $what, array $body, ?string $leads = null): Answer
    {
        return $this->post($caller, "manage/volunteers/round/demand/$what?prog=ZZEXEMPLO" . $this->led($leads), ['round' => $this->rodada] + $body);
    }

    /** @param string[] $codes @param array<string, mixed> $more */
    private function data(array $codes, int $people, array $more = []): array
    {
        return $more + ['activities' => array_map($this->activity(...), $codes), 'people' => $people, 'day' => self::DAY];
    }

    /** Writes a line and gives it as the page has it. */
    private function write(Caller $caller, array $data, ?string $leads = null): array
    {
        $answer = $this->change($caller, 'save', ['line' => null, 'data' => $data], $leads);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body['lines'][0];
    }

    private function normalHours(Caller $hr): void
    {
        $this->manage($hr, 'round/hours', ['round' => $this->rodada, 'seen' => null, 'hours' => ['from' => '08:00', 'to' => '18:00']]);
    }

    /** HR writes "Projeto, 6", with the hours of a normal day, and "Projeto and then Final, 4", from 06:00 to 19:00, for a Juiz. Then changes the first to 8. */
    public function testWritingAndChangingALine(): void
    {
        $hr = $this->with('volunteer_manager');
        $this->normalHours($hr);
        $empty = $this->read($hr);
        $this->assertSame([true, [], ['from' => '08:00', 'to' => '18:00'], ['2099-03-18', '2099-03-19', '2099-03-20', '2099-03-21']], [$empty['sees_all'], $empty['lines'], $empty['hours'], $empty['days']]);

        $six = $this->write($hr, $this->data(['projeto'], 6));
        $this->assertSame([null, 6, 0, null, false, true], [$six['hours'], $six['people'], $six['placed'], $six['rank'], $six['is_closed'], $six['may_change']]);
        $four = $this->write($hr, $this->data(['projeto', 'final'], 4, ['hours' => ['from' => '06:00', 'to' => '19:00'], 'rank' => $this->rank('juiz'), 'rank_only' => true, 'note' => 'Rádio']));
        $this->assertSame([[$this->activity('projeto'), $this->activity('final')], ['from' => '06:00', 'to' => '19:00'], true, 'Rádio'], [array_column($four['activities'], 'id'), $four['hours'], $four['rank']['only'], $four['note']]);

        $changed = $this->change($hr, 'save', ['line' => $six['id'], 'seen' => $six['mark'], 'data' => $this->data(['projeto'], 8)])->body['lines'][0];
        $this->assertSame([$six['id'], 8], [$changed['id'], $changed['people']]);
        $this->assertNotSame($six['mark'], $changed['mark']);
        $changes = $this->get($hr, "manage/volunteers/round/demand/changes?prog=ZZEXEMPLO&round={$this->rodada}&line={$six['id']}")->body['changes'];
        $this->assertSame([[6, 8, $hr->username], [null, 6, $hr->username]], array_map(static fn(array $c): array => [$c['before']['people'] ?? null, $c['after']['people'], $c['by']], $changes));
    }

    /**
     * Two people have the same line on the screen, with 6. One saves 8. The
     * other, who still sees 6, saves 5: refused, and it stays 8. The same for
     * closing a line that a colleague has just changed.
     */
    public function testAColleagueChangedTheLineFirst(): void
    {
        [$one, $other] = [$this->hr(), $this->with('volunteer_manager')];
        $this->normalHours($one);
        $line = $this->write($one, $this->data(['projeto'], 6));
        $save = fn(Caller $who, int $people): Answer => $this->change($who, 'save', ['line' => $line['id'], 'seen' => $line['mark'], 'data' => $this->data(['projeto'], $people)]);
        $this->assertSame(200, $save($one, 8)->status);
        $this->assertRefused(409, 'out_of_date', $save($other, 5));
        $this->assertRefused(409, 'out_of_date', $this->change($other, 'close', ['line' => $line['id'], 'seen' => $line['mark']]));
        $this->assertRefused(422, 'invalid_fields', $this->change($other, 'close', ['line' => $line['id']]));
        [$now] = $this->read($other)['lines'];
        $this->assertSame([8, false], [$now['people'], $now['is_closed']]);

        // After loading again it works. A closed line stays on file, and may be opened again.
        [$closed] = $this->change($other, 'close', ['line' => $now['id'], 'seen' => $now['mark']])->body['lines'];
        $this->assertTrue($closed['is_closed']);
        $this->assertFalse($this->change($other, 'reopen', ['line' => $now['id'], 'seen' => $closed['mark']])->body['lines'][0]['is_closed']);
    }

    /**
     * Friday has two lines. HR copies them to Thursday and Saturday: four new
     * ones. HR presses again, by mistake: nothing is added, and the page can say
     * that the four were already there.
     */
    public function testCopyingADay(): void
    {
        $hr = $this->with('volunteer_manager');
        $this->normalHours($hr);
        $lines = [$this->write($hr, $this->data(['projeto'], 6))['id'], $this->write($hr, $this->data(['final'], 4, ['hours' => ['from' => '22:00', 'to' => '02:00']]))['id']];
        $copy = fn(array $days): Answer => $this->change($hr, 'copy', ['lines' => $lines, 'days' => $days]);
        $first = $copy(['2099-03-19', '2099-03-21'])->body;
        $this->assertSame([4, 0], [count($first['lines']), $first['skipped']]);
        $this->assertSame([['from' => '22:00', 'to' => '02:00']], array_values(array_unique(array_filter(array_column($first['lines'], 'hours')), SORT_REGULAR)), 'its own hours went along');
        $again = $copy(['2099-03-19', '2099-03-21'])->body;
        $this->assertSame([[], 4], [$again['lines'], $again['skipped']]);
        $this->assertCount(6, $this->read($hr)['lines']);

        // One day that is not of the round, and nothing at all is copied: not half of it.
        $this->assertSame(422, $copy(['2099-03-18', '2099-04-01'])->status);
        $this->assertRefused(422, 'invalid_fields', $copy([]));
        $this->assertCount(6, $this->read($hr)['lines']);
    }

    /**
     * "Projeto, for a Juiz" means a Juiz, and not also whoever is above. Whoever
     * wants both says so ("rank_only": false). A copy to another day asks for the
     * same people as the first line.
     */
    public function testALineIsForThatRankOnlyUnlessItSaysOtherwise(): void
    {
        $hr = $this->with('volunteer_manager');
        $this->normalHours($hr);
        $rank = ['rank' => $this->rank('juiz')];
        $only = $this->write($hr, $this->data(['projeto'], 6, $rank));
        $orAbove = $this->write($hr, $this->data(['projeto'], 2, $rank + ['rank_only' => false]));
        $this->assertSame([true, false], [$only['rank']['only'], $orAbove['rank']['only']]);
        $copied = $this->change($hr, 'copy', ['lines' => [$only['id'], $orAbove['id']], 'days' => ['2099-03-21']])->body['lines'];
        $this->assertSame([[6, true], [2, false]], array_map(static fn(array $l): array => [$l['people'], $l['rank']['only']], $copied));
        foreach (['rank_only', 'committee'] as $field) {
            $this->assertRefused(422, 'invalid_fields', $this->change($hr, 'save', ['line' => null, 'data' => $this->data(['projeto'], 1, [$field => 'sim'])]));
        }
    }

    /**
     * "Two people of the committee for Projeto". Comitê is not a rank: the line
     * has no rank, and that must never read as "anybody". So it is followed
     * through everything that writes the line again: another number, a copy to
     * another day, and the history.
     */
    public function testALineForTheCommittee(): void
    {
        $hr = $this->with('volunteer_manager');
        $this->normalHours($hr);
        $this->assertSame('Comitê', $this->read($hr)['committee_name']);
        $line = $this->write($hr, $this->data(['projeto'], 1, ['rank' => $this->rank('juiz')]));
        $this->assertFalse($line['committee']);
        $line = $this->change($hr, 'save', ['line' => $line['id'], 'seen' => $line['mark'], 'data' => $this->data(['projeto'], 2, ['committee' => true])])->body['lines'][0];
        $this->assertSame([true, null, 2], [$line['committee'], $line['rank'], $line['people']]);

        $copied = $this->change($hr, 'copy', ['lines' => [$line['id']], 'days' => ['2099-03-21']])->body['lines'];
        $this->assertSame([[true, null, 2]], array_map(static fn(array $l): array => [$l['committee'], $l['rank'], $l['people']], $copied));
        [$last] = $this->get($hr, "manage/volunteers/round/demand/changes?prog=ZZEXEMPLO&round={$this->rodada}&line={$line['id']}")->body['changes'];
        $this->assertSame([[false, 'Juiz'], [true, null]], [[$last['before']['committee'], $last['before']['rank']], [$last['after']['committee'], $last['after']['rank']]]);

        // The committee AND a rank would mean nothing.
        $this->assertSame(422, $this->change($hr, 'save', ['line' => null, 'data' => $this->data(['projeto'], 1, ['committee' => true, 'rank' => $this->rank('juiz')])])->status);
        $this->assertCount(2, $this->read($hr)['lines']);
    }

    /**
     * The whole event. HR asks for 2 of the committee in Projeto, for 4 Juiz who
     * do Projeto and then Final, and for 5 of any kind in Final on another day.
     * Lea leads Projeto: she gets the first two lines, and not how many people
     * are already on them.
     *
     * A round that has no event yet answers like one that does not exist.
     */
    public function testWhatTheWholeEventNeeds(): void
    {
        $hr = $this->hr();
        $this->normalHours($hr);
        $this->write($hr, $this->data(['projeto'], 2, ['committee' => true]));
        $this->write($hr, $this->data(['projeto', 'final'], 4, ['rank' => $this->rank('juiz')]));
        $this->write($hr, $this->data(['final'], 5, ['day' => '2099-03-21']));
        $lea = $this->leader('projeto');
        $ask = fn(Caller $who, string $more = ''): Answer => $this->get($who, "manage/volunteers/round/demand/event?prog=ZZEXEMPLO&round={$this->rodada}$more");
        $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->assertRefused(403, 'forbidden', $ask($hr));
        $this->s->rodadas->vincularEvento($this->rodada, '96ZX');

        $juiz = "cargo-{$this->rank('juiz')}";
        $needed = static fn(object|array $places): array => array_map(static fn(array $p): array => [$p['needed'], $p['filled']], json_decode((string) json_encode($places), true));
        $event = json_decode((string) json_encode($ask($hr)->body), true);
        $this->assertSame([true, 'Comitê', null], [$event['sees_all'], $event['roles'][0]['name'], end($event['roles'])['name']]);
        $this->assertEquals(['comite' => [2, 0], $juiz => [4, 0], 'qualquer' => [5, 0]], $needed($event['total']), 'the 4 of both activities count once');
        $this->assertEquals([['Projeto', ['comite' => [2, 0], $juiz => [4, 0]]], ['Final', [$juiz => [4, 0], 'qualquer' => [5, 0]]]], array_map(static fn(array $a): array => [$a['name'], $needed($a['total'])], $event['activities']));
        $this->assertSame([[], []], [$event['by_day']['2099-03-18'], $event['by_day']['2099-03-19']], 'days with no line are there too');

        $hers = json_decode((string) json_encode($ask($lea, $this->led('projeto'))->body), true);
        $this->assertSame([false, ['Projeto']], [$hers['sees_all'], array_column($hers['activities'], 'name')]);
        $this->assertEquals(['comite' => [2, null], $juiz => [4, null]], $needed($hers['total']));
        $this->assertRefused(403, 'forbidden', $ask($lea));
    }

    /** What the person typed is wrong: a sentence says what to correct, and nothing is written. */
    public function testValuesThatMakeNoSense(): void
    {
        $hr = $this->hr();
        $save = fn(array $data): int => $this->change($hr, 'save', ['line' => null, 'data' => $data])->status;
        // Nobody said yet when a normal day begins, so a line with no hours has none.
        $this->assertRefused(409, 'not_possible_now', $this->change($hr, 'save', ['line' => null, 'data' => $this->data(['projeto'], 6)]));
        $this->normalHours($hr);
        foreach ([$this->data([], 6), $this->data(['projeto'], 0), $this->data(['projeto'], 6, ['day' => '2099-04-01']), $this->data(['projeto'], 6, ['hours' => ['from' => '08:00']]), $this->data(['projeto'], 6, ['rank' => 'juiz']), $this->data(['projeto'], 6, ['made_up' => 1]), ['activities' => [999999999], 'people' => 1, 'day' => self::DAY]] as $wrong) {
            $this->assertSame(422, $save($wrong));
        }
        $this->assertSame([], $this->read($hr)['lines']);
    }

    /**
     * Lea leads Projeto. HR wrote one line of Projeto, one of Final, and one
     * where the same people do Projeto and then Final.
     *
     * She sees the first and the third, and changes only the first: the third is
     * also of somebody else. She does not see the limit of the round, nor how
     * many people are already on a line: nobody may know that before the result.
     */
    public function testALeaderSeesAndChangesOnlyWhatIsTheirs(): void
    {
        $hr = $this->hr();
        $this->normalHours($hr);
        [$hers, $ofFinal, $shared] = [$this->write($hr, $this->data(['projeto'], 6)), $this->write($hr, $this->data(['final'], 4)), $this->write($hr, $this->data(['projeto', 'final'], 2))];
        $lea = $this->leader('projeto');
        $seen = $this->read($lea, 'projeto');
        $this->assertEqualsCanonicalizing([[$hers['id'], true], [$shared['id'], false]], array_map(static fn(array $l): array => [$l['id'], $l['may_change']], $seen['lines']));
        $this->assertSame([false, null, false, [null]], [$seen['sees_all'], $seen['limit'], $seen['has_approval'], array_values(array_unique(array_column($seen['lines'], 'placed')))]);
        $usable = array_column(array_filter($seen['activities'], static fn(array $a): bool => $a['may_use']), 'id');
        $this->assertContains($this->activity('projeto'), $usable);
        $this->assertNotContains($this->activity('final'), $usable);

        $save = fn(array $line, array $data): Answer => $this->change($lea, 'save', ['line' => $line['id'], 'seen' => $line['mark'], 'data' => $data], 'projeto');
        $this->assertSame(200, $save($hers, $this->data(['projeto'], 7))->status);
        $this->assertSame(3, $this->write($lea, $this->data(['projeto'], 3, ['day' => '2099-03-19']), 'projeto')['people']);
        $this->assertRefused(403, 'forbidden', $save($shared, $this->data(['projeto', 'final'], 9)));
        $this->assertRefused(403, 'forbidden', $save($ofFinal, $this->data(['final'], 9)));
        $this->assertRefused(403, 'forbidden', $this->change($lea, 'save', ['line' => null, 'data' => $this->data(['final'], 9)], 'projeto'));
        $this->assertRefused(403, 'forbidden', $this->change($lea, 'copy', ['lines' => [$shared['id']], 'days' => ['2099-03-19']], 'projeto'));
        $this->assertRefused(403, 'forbidden', $this->get($lea, "manage/volunteers/round/demand/changes?prog=ZZEXEMPLO&round={$this->rodada}&line={$ofFinal['id']}" . $this->led('projeto')));
        // Without naming what she leads, or naming what she does not, she is nobody here.
        $this->assertRefused(403, 'forbidden', $this->get($lea, "manage/volunteers/round/demand?prog=ZZEXEMPLO&round={$this->rodada}"));
        $this->assertRefused(403, 'forbidden', $this->get($lea, "manage/volunteers/round/demand?prog=ZZEXEMPLO&round={$this->rodada}" . $this->led('final')));
        $this->assertRefused(403, 'forbidden', $this->get($lea, "manage/volunteers/round/demand?prog=AERO&round={$this->rodada}" . $this->led('projeto')));
    }

    /**
     * HR makes Ana the leader of Projeto. She has a forum account, so she can
     * open the page at once, and "where do I write it" gives her that round. When
     * the round is over, her role is too: the same address answers "no".
     */
    public function testFromBeingAppointedToTheEndOfTheRound(): void
    {
        $hr = $this->hr();
        $this->normalHours($hr);
        $ana = $this->waiting('Ana Teste');
        $find = fn(): array => $this->manage($hr, 'round/leaders/find', ['round' => $this->rodada, 'text' => 'ana'])->body['people'];
        $appoint = fn(): Answer => $this->manage($hr, 'round/leaders/appoint', ['round' => $this->rodada, 'activity' => $this->activity('projeto'), 'person' => $this->personOf($ana)]);
        $this->assertSame([], $find(), 'nobody approved her yet');
        $this->assertRefused(403, 'forbidden', $appoint());
        $this->clearRelation($ana);
        $this->assertSame(200, $this->manage($hr, 'registration/approve', ['id' => $ana, 'seen' => $this->seen($hr, $ana), 'rank_id' => $this->rank('assessor'), 'without_cpf' => false])->status);
        $this->assertSame([$this->personOf($ana)], array_column($find(), 'person'));

        $leadersOf = static fn(Answer $a): array => array_values(array_filter(array_map(static fn(array $x): array => array_map(static fn(array $l): array => [$x['name'], $l['name'], $l['problem']], $x['leaders']), $a->body['activities'])));
        $this->assertSame([[['Projeto', 'Ana Teste', null]]], $leadersOf($appoint()));
        $this->novaRequisicao();
        $user = UserQuery::create()->findOneByUserId((int) $this->banco->valor('SELECT user_id FROM pessoa WHERE pessoa_id = ?', [$this->personOf($ana)]));
        $asAna = new Caller($this->s->pessoas->contaForum($this->personOf($ana)), 'ana', $user);
        [$mine] = $this->get($asAna, 'manage/volunteers/demand/mine')->body['rounds'];
        $this->assertSame([$this->rodada, 'Nacional 2099', 'ZZEXEMPLO', [['id' => $this->activity('projeto'), 'name' => 'Projeto']]], [$mine['id'], $mine['event_name'], $mine['program'], $mine['activities']]);
        $this->write($asAna, $this->data(['projeto'], 5), 'projeto');

        $this->clock->moveTo('2099-06-01 10:00:00');
        $this->novaRequisicao();
        $this->assertSame([], $this->get($asAna, 'manage/volunteers/demand/mine')->body['rounds']);
        $this->assertRefused(403, 'forbidden', $this->get($asAna, "manage/volunteers/round/demand?prog=ZZEXEMPLO&round={$this->rodada}" . $this->led('projeto')));
    }

    /**
     * Bia has no forum account connected to her record. HR can appoint her,
     * and reads why she cannot open the page yet. Taking her out twice, because
     * a colleague did it first, is not an error.
     */
    public function testALeaderWithNoForumAccount(): void
    {
        $hr = $this->hr();
        $bia = $this->waiting('Bia Teste');
        $this->clearRelation($bia);
        $this->manage($hr, 'registration/approve', ['id' => $bia, 'seen' => $this->seen($hr, $bia), 'rank_id' => $this->rank('assessor'), 'without_cpf' => false]);
        $this->assertSame(200, $this->manage($hr, 'registration/disconnect-account', ['id' => $bia, 'reason' => 'Era de outra pessoa.'])->status);
        $where = ['round' => $this->rodada, 'activity' => $this->activity('final')];
        $of = fn(Answer $a): array => array_column($a->body['activities'], 'leaders', 'id')[$this->activity('final')];
        [$leader] = $of($this->manage($hr, 'round/leaders/appoint', $where + ['person' => $this->personOf($bia)]));
        $this->assertSame(['Bia Teste', 'no_account'], [$leader['name'], $leader['problem']]);
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame([], $of($this->manage($hr, 'round/leaders/remove', $where + ['person' => $leader['person']])));
        }
        // Whoever only prepares the selection reads the list, and changes nothing.
        $manager = $this->with('volunteer_manager');
        $this->assertFalse($this->get($manager, "manage/volunteers/round/leaders?prog=ZZEXEMPLO&round={$this->rodada}")->body['may_change']);
        $this->assertRefused(403, 'forbidden', $this->manage($manager, 'round/leaders/appoint', $where + ['person' => $this->personOf($bia)]));
    }
}
