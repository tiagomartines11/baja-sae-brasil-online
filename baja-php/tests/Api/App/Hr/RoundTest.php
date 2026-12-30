<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * Preparing the selection of a round: its settings, and the people a head
 * judge asked for. What the rules of the game are is tested in
 * AjustesDemandaTest and RegrasPedidosTest; here, what the page gets, and what
 * happens when two people of HR work at the same time.
 *
 * The round is "Competição" of the made-up "Nacional 2099", from 18 to 21
 * March 2099.
 */
#[Group('voluntarios')]
final class RoundTest extends HrApiTestCase
{
    private function read(Caller $caller, string $page = ''): array
    {
        $answer = $this->get($caller, "manage/volunteers/round$page?prog=ZZEXEMPLO&round={$this->rodada}");
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /** @param array<string, mixed> $body */
    private function change(Caller $caller, string $what, array $body): Answer
    {
        return $this->manage($caller, "round/$what", ['round' => $this->rodada] + $body);
    }

    private function signupOf(Caller $volunteer): int
    {
        return (int) $this->banco->valor('SELECT inscricao_id FROM voluntario_inscricao WHERE pessoa_id = ? AND campanha_id = ?', [$this->personOf($this->registrationOf($volunteer)), $this->campanha]);
    }

    /**
     * HR opens the round on the first day. The page says, in words, what is
     * missing before a selection. HR fills it in, and the list gets shorter.
     */
    public function testWhereEachStepStands(): void
    {
        $manager = $this->with('volunteer_manager');
        $rounds = $this->get($manager, 'manage/volunteers/rounds?prog=ZZEXEMPLO')->body['rounds'];
        $this->assertContains([$this->rodada, 'Nacional 2099', '2099-03-18', '96ZX'], array_map(static fn(array $r): array => [$r['id'], $r['event_name'], $r['from'], $r['linked_event']], $rounds));

        $round = $this->read($manager);
        $this->assertSame([null, null, null, 0], [$round['hours'], $round['rules']['draft'], $round['selection'], $round['demand']['lines']]);
        $this->assertSame(['2099-03-18', '2099-03-19', '2099-03-20', '2099-03-21'], array_column($round['demand']['days'], 'day'));
        $before = count($round['missing']);

        $this->assertSame(200, $this->change($manager, 'hours', ['seen' => null, 'hours' => ['from' => '08:00', 'to' => '18:00']])->status);
        $this->change($manager, 'limit', ['seen' => $round['limit'], 'limit' => 160]);
        $activity = (int) $this->banco->valor('SELECT MIN(atividade_id) FROM voluntario_atividade WHERE rodada_id = ?', [$this->rodada]);
        foreach ([['2099-03-20', 6], ['2099-03-20', 4], ['2099-03-21', 3]] as [$day, $people]) {
            $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$activity], 'dia' => $day, 'quantidade' => $people], $manager->user);
        }
        $round = $this->read($manager);
        $this->assertSame([['from' => '08:00', 'to' => '18:00'], 160, 3], [$round['hours'], $round['limit'], $round['demand']['lines']]);
        $this->assertSame([0, 0, 10, 3], array_column($round['demand']['days'], 'people'));
        $this->assertSame([['text' => 'Escreva as regras da rodada.', 'about' => null]], $round['missing']);
        $this->assertGreaterThan(1, $before);
    }

    /**
     * Two people of HR have the settings open. One changes the hours to 07:00.
     * The other, who still sees 08:00, saves 09:00: refused, nothing is saved,
     * and the page can say so. After loading again it works.
     *
     * Every change stays written down, with who made it.
     */
    public function testAColleagueChangedTheHoursFirst(): void
    {
        [$one, $other] = [$this->hr(), $this->with('volunteer_manager')];
        $old = ['from' => '08:00', 'to' => '18:00'];
        $this->change($one, 'hours', ['seen' => null, 'hours' => $old]);
        $first = $this->change($one, 'hours', ['seen' => $old, 'hours' => ['from' => '07:00', 'to' => '18:00']]);
        $this->assertSame([200, 0], [$first->status, $first->body['people_out']]);

        $this->assertRefused(409, 'out_of_date', $this->change($other, 'hours', ['seen' => $old, 'hours' => ['from' => '09:00', 'to' => '18:00']]));
        $this->assertRefused(422, 'invalid_fields', $this->change($other, 'hours', ['hours' => $old]));
        $settings = $this->read($other, '/settings');
        $this->assertSame('07:00', $settings['hours']['from']);
        $this->assertSame(200, $this->change($other, 'hours', ['seen' => $settings['hours'], 'hours' => ['from' => '09:00', 'to' => '18:00']])->status);
        $this->assertSame([['horas', '07:00-18:00', '09:00-18:00', $other->username], ['horas', '08:00-18:00', '07:00-18:00', $one->username], ['horas', null, '08:00-18:00', $one->username]], array_map(static fn(array $c): array => [$c['field'], $c['from'], $c['to'], $c['by']], $this->read($other, '/settings')['changes']));
    }

    /**
     * The round has no event yet, and the page says so. HR chooses it from the
     * list and it is gone from what is missing. A colleague with the old page
     * open is refused. An event of another program is not on the list, and
     * naming it anyway changes nothing.
     */
    public function testChoosingTheEventOfTheRound(): void
    {
        $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $manager = $this->with('volunteer_manager');
        $about = fn(): array => array_column($this->read($manager)['missing'], 'about');
        $this->assertContains('event', $about());
        $this->assertContains('event', array_column($this->read($manager, '/selection')['missing'], 'about'));
        $this->assertNull($this->read($manager, '/settings')['linked_event_name']);

        $events = array_column($this->read($manager, '/event')['events'], 'is_linked', 'id');
        $this->assertFalse($events['96ZX']);
        $this->assertArrayNotHasKey('26BR', $events, 'of another program');
        $this->assertRefused(422, 'invalid_fields', $this->change($manager, 'event', ['seen' => null]));
        $this->assertNotSame(200, $this->change($manager, 'event', ['seen' => null, 'event' => '26BR'])->status);
        $this->assertNull($this->read($manager)['linked_event']);

        $linked = $this->change($manager, 'event', ['seen' => null, 'event' => '96ZX']);
        $this->assertSame([200, '96ZX', true], [$linked->status, $linked->body['events'][0]['id'], $linked->body['events'][0]['is_linked']]);
        $this->assertNotContains('event', $about());
        $this->assertIsString($this->read($manager, '/settings')['linked_event_name']);
        $this->assertRefused(409, 'out_of_date', $this->change($this->hr(), 'event', ['seen' => null, 'event' => '96ZX']));

        // Published: people read it as the result of that event.
        $this->banco->executar("UPDATE voluntario_rodada SET resultado_publicado_em = '2099-01-10 10:00:00' WHERE rodada_id = ?", [$this->rodada]);
        $this->banco->executar("INSERT INTO evento (evento_id, programa_id, nome, titulo, ano) SELECT '96ZY', programa_id, nome, titulo, ano FROM evento WHERE evento_id = '96ZX'");
        $answer = $this->change($manager, 'event', ['seen' => '96ZX', 'event' => '96ZY']);
        $this->banco->executar("DELETE FROM evento WHERE evento_id = '96ZY'");
        $this->assertRefused(409, 'not_possible_now', $answer);
    }

    /**
     * On Saturday, whoever has nothing specific goes to one activity. It needs
     * the hours of a normal day first. A colleague with the old page open does
     * not erase what was just chosen.
     */
    public function testTheDefaultActivityOfADay(): void
    {
        [$one, $other] = [$this->with('volunteer_manager'), $this->hr()];
        $before = $this->read($one, '/settings');
        $this->assertSame(['2099-03-18', '2099-03-19', '2099-03-20', '2099-03-21'], array_column($before['default_days'], 'day'));
        [$activity, $name] = [$before['activities'][0]['id'], $before['activities'][0]['name']];
        $first = ['day' => '2099-03-21', 'seen' => null, 'activity' => $activity, 'limit' => 20];
        $this->assertRefused(409, 'not_possible_now', $this->change($one, 'default-activity', $first));

        $this->change($one, 'hours', ['seen' => null, 'hours' => ['from' => '08:00', 'to' => '18:00']]);
        $saved = $this->change($one, 'default-activity', $first);
        $this->assertSame(200, $saved->status, (string) json_encode($saved->body));
        $now = ['activity' => $activity, 'name' => $name, 'limit' => 20];
        $this->assertSame([null, $now], [$saved->body['default_days'][2]['current'], $saved->body['default_days'][3]['current']]);
        $this->assertSame(0, $this->read($one)['demand']['lines'], 'it is not demand');

        $this->assertRefused(409, 'out_of_date', $this->change($other, 'default-activity', ['limit' => null] + $first));
        $this->assertRefused(422, 'invalid_fields', $this->change($other, 'default-activity', ['seen' => $now, 'limit' => 'vinte'] + $first));
        $this->assertSame(422, $this->change($other, 'default-activity', ['seen' => $now, 'limit' => 0] + $first)->status);
        $this->assertSame(422, $this->change($other, 'default-activity', ['day' => '2099-03-30'] + $first)->status);
        $this->assertSame(422, $this->change($other, 'default-activity', ['seen' => $now, 'activity' => 999999] + $first)->status);
        $this->assertSame($now, $this->read($other, '/settings')['default_days'][3]['current']);

        $gone = $this->change($other, 'default-activity', ['seen' => $now, 'activity' => null, 'limit' => null] + $first);
        $this->assertSame([200, null], [$gone->status, $gone->body['default_days'][3]['current']]);
    }

    /** Hours that are not hours, or a limit of nobody: the sentence says what to correct, and nothing changes. */
    public function testValuesThatMakeNoSense(): void
    {
        $hr = $this->hr();
        $before = $this->read($hr, '/settings');
        $this->assertSame(422, $this->change($hr, 'hours', ['seen' => null, 'hours' => ['from' => '18:00', 'to' => '08:00']])->status);
        $this->assertSame(422, $this->change($hr, 'hours', ['seen' => null, 'hours' => null])->status);
        $this->assertSame(422, $this->change($hr, 'limit', ['seen' => $before['limit'], 'limit' => 0])->status);
        $this->assertSame(422, $this->change($hr, 'limit', ['seen' => $before['limit'], 'limit' => '160'])->status);
        $this->assertSame(422, $this->change($hr, 'approvals', ['seen' => $before['approvals'], 'approvals' => 10])->status);
        $this->assertSame($before, $this->read($hr, '/settings'));
    }

    /** The page only offers what the person may do. How many must approve is for who approves. */
    public function testWhatEachMayChange(): void
    {
        $this->assertSame([true, false], array_values(array_intersect_key($this->read($this->with('volunteer_manager'), '/settings'), ['may_change' => 0, 'may_change_approvals' => 0])));
        $hr = $this->hr();
        $this->assertTrue($this->read($hr, '/settings')['may_change_approvals']);
        $this->assertSame(2, $this->change($hr, 'approvals', ['seen' => 1, 'approvals' => 2])->body['approvals']);
    }

    /**
     * The head judge of Projeto asked for Ana. HR looks for "an", picks her and
     * writes down who asked and why. Asking twice is refused, and so is
     * somebody whose sign-up is not for this event. Then HR takes it back.
     */
    public function testARequestOfAHeadJudge(): void
    {
        $ana = $this->signedUp('Ana Teste');
        $this->signedUp('Bia Teste');
        $hr = $this->with('volunteer_manager');
        $found = $this->change($hr, 'requests/find', ['text' => 'ana'])->body;
        $this->assertSame([1, ['Ana Teste'], [false]], [$found['total'], array_column($found['people'], 'name'), array_column($found['people'], 'was_asked_for')]);
        $this->assertSame($this->signupOf($ana), $found['people'][0]['signup']);

        $request = ['signup' => $found['people'][0]['signup'], 'asked_by' => 'Chefe de Projeto', 'reason' => 'Conhece o regulamento.'];
        $answer = $this->change($hr, 'requests/add', $request);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        [$item] = $answer->body['requests'];
        $this->assertSame(['Ana Teste', $this->registrationOf($ana), 'Chefe de Projeto', 'Conhece o regulamento.', $hr->username], [$item['name'], $item['registration_id'], $item['asked_by'], $item['reason'], $item['by']]);
        $this->assertSame([null, false], [$answer->body['limit'], $answer->body['has_rules']], 'no rules yet, so the page can say that it counts for nothing');
        $this->assertTrue($this->change($hr, 'requests/find', ['text' => 'ana'])->body['people'][0]['was_asked_for']);

        $this->assertRefused(409, 'not_possible_now', $this->change($hr, 'requests/add', $request));
        $this->assertRefused(422, 'invalid_fields', $this->change($hr, 'requests/add', ['reason' => ' '] + $request));
        $this->assertRefused(403, 'forbidden', $this->change($hr, 'requests/add', ['signup' => 999999999] + $request));

        $this->assertRefused(403, 'forbidden', $this->change($hr, 'requests/withdraw', ['request' => 999999999]));
        $this->assertSame([], $this->change($hr, 'requests/withdraw', ['request' => $item['id']])->body['requests']);
    }

    /** Ana gives up while HR has her name on the screen. The answer says what happened, not "you may not". */
    public function testSomebodyWhoLeftMeanwhile(): void
    {
        $ana = $this->signedUp('Ana Teste');
        $this->decideInside($ana, \Baja\Voluntario\EstadoCandidatura::DESISTIU);
        $answer = $this->change($this->hr(), 'requests/add', ['signup' => $this->signupOf($ana), 'asked_by' => 'Chefe', 'reason' => 'Texto']);
        $this->assertRefused(409, 'not_possible_now', $answer);
        $this->assertStringContainsString('não está inscrita', $answer->body['error']);
    }

    /** The rules let one request count. The page shows "1 de 1", and a second one is refused with the reason. */
    public function testTheRulesSayHowManyCount(): void
    {
        [$ana, $bia] = [$this->signedUp('Ana Teste'), $this->signedUp('Bia Teste')];
        $hr = $this->hr();
        $this->s->regras->salvar($this->rodada, ['desempates' => [['tipo' => 'pedido_do_chefe', 'limite' => 1]]], $hr->user);
        $ask = fn(Caller $who): Answer => $this->change($hr, 'requests/add', ['signup' => $this->signupOf($who), 'asked_by' => 'Chefe', 'reason' => 'Texto']);
        $this->assertSame(1, $ask($ana)->body['limit']);
        $this->assertRefused(409, 'not_possible_now', $ask($bia));
        $this->assertSame(['count' => 1, 'limit' => 1], $this->read($hr)['requests']);
    }
}
