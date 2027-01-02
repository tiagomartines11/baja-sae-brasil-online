<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who leads an activity moves people, through the API (BAJAAPP-174). What they
 * may do is tested in AlocacaoLiderTest. Here: what goes over the wire, and that
 * somebody who writes the request by hand, with any number in it, gets no
 * further than with the page.
 *
 *     Segurança (Leo leads it)     Ana
 *       Tenda 1                    nobody
 *     Projeto                      Bia
 */
#[Group('voluntarios')]
final class LedAllocationTest extends AllocationApiTestCase
{
    private Caller $leo;
    private int $seguranca;
    private int $projeto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $this->seguranca = $this->line('seguranca', self::WED));
        $this->put('Bia', $this->projeto = $this->line('projeto', self::WED));
        $this->leo = $this->leader('seguranca');
    }

    private function leader(string $code): Caller
    {
        $user = $this->usuarioCom("lidera-$code", 'activity_leader', ScopeNode::atividade($this->activity($code)));
        return new Caller(800000 + (int) $user->getUserId(), (string) $user->getUsername(), $user);
    }

    /** The address of a leader says what they lead. */
    private function page(Caller $who, string $code = 'seguranca'): Answer
    {
        return $this->get($who, "manage/volunteers/round/led?prog=ZZEXEMPLO&activity={$this->activity($code)}&round={$this->rodada}");
    }

    private function send(array $body, ?Caller $who = null, string $path = 'change', string $code = 'seguranca'): Answer
    {
        return $this->post($who ?? $this->leo, "manage/volunteers/round/led/$path?prog=ZZEXEMPLO&activity={$this->activity($code)}", ['round' => $this->rodada] + $body);
    }

    private function toTenda1(string $name = 'Ana', ?int $line = null): array
    {
        return ['kind' => 'move', 'person' => $this->people[$name], 'line' => $line ?? $this->seguranca, 'to' => ['kind' => 'same_hours', 'activity' => $this->activity('seguranca-1')]];
    }

    /**
     * Leo opens his page before HR told anybody: he sees Ana, and reads that it
     * is not time yet. After HR's first message he rehearses, reads "0 de 0" and
     * what Ana would read, and saves. Then the signal goes away, and his page asks
     * whether it was saved.
     */
    public function testTheWholePath(): void
    {
        $page = $this->page($this->leo)->body;
        $this->assertStringContainsString('ainda não avisou', $page['why_not']);
        $this->assertSame([['Segurança', 0, true], ['Tenda 1', 1, true]], array_map(static fn(array $a): array => [$a['name'], $a['level'], $a['is_led']], $page['activities']));
        $this->assertSame([self::WED], array_column($page['days'], 'day'));
        $shown = $page['days'][0]['activities'][0];
        $this->assertSame([$this->activity('seguranca'), '1 de 1', 0], [$shown['id'], $shown['count'], $shown['by_default']]);
        $this->assertSame([['Ana Teste', null, '08:00', '18:00', null]], array_map(static fn(array $p): array => [$p['name'], $p['phone'], $p['from'], $p['to'], $p['why_not']], $shown['people']));
        $this->assertRefused(409, 'not_possible_now', $this->send(['change' => $this->toTenda1(), 'rehearsal' => true]));

        $this->tell(['Ana', 'Bia']);
        $this->assertNull($this->page($this->leo)->body['why_not']);
        $rehearsal = $this->send(['change' => $this->toTenda1(), 'rehearsal' => true])->body;
        $this->assertSame([false, [['Segurança', '1 de 1', '0 de 1'], ['Tenda 1', null, '1 pessoa, nenhuma pedida']]], [$rehearsal['saved'], array_map(static fn(array $c): array => [$c['name'], $c['before'], $c['now']], $rehearsal['counts'])]);
        $this->assertSame([null, null, []], [$rehearsal['people'][0]['photo'], $rehearsal['people'][0]['phone'], $rehearsal['people'][0]['earlier_changes']]);

        $asks = ['since' => $rehearsal['at'], 'people' => [$this->people['Ana']]];
        $this->assertSame(['saved' => false, 'told_people' => [], 'board' => null], $this->send($asks, path: 'was-saved')->body);
        $this->assertSame(422, $this->send(['change' => $this->toTenda1(), 'rehearsal' => false])->status, 'without what was on the screen, nothing is saved');
        $saved = $this->send(['change' => $this->toTenda1(), 'rehearsal' => false, 'mark' => $rehearsal['mark']]);
        $this->assertSame([200, true], [$saved->status, $saved->body['saved'] ?? null], (string) json_encode($saved->body));
        $this->assertNull($rehearsal['board']);
        $this->assertEquals($this->page($this->leo)->body, $saved->body['board'], 'the answer has the page as it is now, so that it need not ask again');
        $asked = $this->send($asks, path: 'was-saved')->body;
        $this->assertTrue($asked['saved']);
        $this->assertEquals($saved->body['board'], $asked['board']);
        $this->assertSame(['Ana'], $this->whoIsWhere()[self::WED . ' Tenda 1']);
        // The same again, from a page that is out of date.
        $this->assertSame(409, $this->send(['change' => $this->toTenda1(), 'rehearsal' => true])->status);
    }

    /** Requests written by hand. Each asks for something that the page never offers, and nothing moves. */
    public function testRequestsWrittenByHand(): void
    {
        $this->tell(['Ana', 'Bia']);
        $before = $this->whoIsWhere();
        $swap = ['kind' => 'swap', 'person' => $this->people['Ana'], 'line' => $this->seguranca, 'other' => $this->people['Bia'], 'other_line' => $this->projeto];
        $elsewhere = ['to' => ['kind' => 'same_hours', 'activity' => $this->activity('projeto')]] + $this->toTenda1();
        foreach ([true, false] as $rehearsal) {
            $how = ['rehearsal' => $rehearsal, 'mark' => 'x', 'confirmed' => true];
            foreach ([$swap, $elsewhere, $this->toTenda1('Bia', $this->projeto), ['person' => 999999] + $this->toTenda1(), ['line' => 999999] + $this->toTenda1()] as $change) {
                $this->assertRefused(403, 'forbidden', $this->send(['change' => $change] + $how));
            }
            // What only HR may do, and what makes no sense.
            foreach ([['kind' => 'remove', 'to' => ['kind' => 'nowhere']] + $this->toTenda1(), ['to' => ['kind' => 'activity', 'activity' => $this->activity('seguranca-1'), 'day' => self::THU]] + $this->toTenda1(), ['line' => '1'] + $this->toTenda1(), 'x', null] as $change) {
                $this->assertSame(422, $this->send(['change' => $change] + $how)->status);
            }
        }
        // HR's own addresses are closed to him, also with his activity in them.
        $this->assertRefused(403, 'forbidden', $this->post($this->leo, "manage/volunteers/round/allocation/change?prog=ZZEXEMPLO", ['round' => $this->rodada, 'change' => $swap, 'rehearsal' => true]));
        $this->assertRefused(403, 'forbidden', $this->page($this->leo, 'projeto'));
        $this->assertSame($before, $this->whoIsWhere());
    }

    /**
     * Leo moves Ana. HR reads it in its list, with all that came before, and Leo in
     * his, without a reason. Each list is closed to who is not for it.
     */
    public function testTheListOfChanges(): void
    {
        $this->tell(['Ana', 'Bia']);
        $this->clock->moveTo('2099-01-10 12:30:00');
        $mark = $this->send(['change' => $this->toTenda1(), 'rehearsal' => true])->body['mark'];
        $this->send(['change' => $this->toTenda1(), 'rehearsal' => false, 'mark' => $mark]);

        $mine = $this->send(['sort' => '-when', 'page' => 1], path: 'changes')->body;
        $this->assertSame([1, 1, 1], [$mine['total'], $mine['page'], $mine['pages']]);
        $change = $mine['items'][0];
        $this->assertSame(
            [$this->leo->user->getUsername(), 'leader', 'Ana Teste', self::WED, ['name' => 'Segurança', 'from' => '08:00', 'to' => '18:00'], ['name' => 'Tenda 1', 'from' => '08:00', 'to' => '18:00'], false, []],
            [$change['by'], $change['made_by'], $change['name'], $change['day'], $change['from'], $change['to'], $change['left_event'], $change['reasons']]
        );

        $hr = fn(array $body, ?Caller $who = null): Answer => $this->manage($who ?? $this->rh, 'round/allocation/changes', ['round' => $this->rodada] + $body);
        $this->assertSame(['leader', 'hr', 'hr'], array_column($hr([])->body['items'], 'made_by'));
        $this->assertSame(['Ana Teste'], array_column($hr(['filters' => ['made_by' => 'leader']])->body['items'], 'name'));
        $this->assertSame(['Ana Teste', 'Ana Teste', 'Bia Teste'], array_column($hr(['sort' => 'person'])->body['items'], 'name'));
        $this->assertSame([422, 422, 422], [$hr(['sort' => 'reason'])->status, $hr(['filters' => ['made_by' => 'x']])->status, $this->send(['filters' => ['made_by' => 'hr']], path: 'changes')->status]);
        $this->assertRefused(403, 'forbidden', $hr([], $this->leo));
        $this->assertRefused(403, 'forbidden', $this->send([], $this->rh, 'changes'));
    }

    /**
     * The e-mail about changes. HR of this test has no volunteer record, so there
     * is no address: the page says so, and there is nothing to turn off. Leo, whose
     * login is connected to a record, turns his off and on again.
     */
    public function testTheEmailAboutChanges(): void
    {
        $address = fn(string $code = 'seguranca'): string => "manage/volunteers/round/changes/email?prog=ZZEXEMPLO&activity={$this->activity($code)}";
        $ask = fn(Caller $who): Answer => $this->get($who, "{$address()}&round={$this->rodada}");
        $this->assertSame([true, null, 'no_record'], array_map(fn(string $f): mixed => $this->get($this->rh, "manage/volunteers/round/changes/email?prog=ZZEXEMPLO&round={$this->rodada}")->body[$f], ['is_on', 'address', 'why_not']));

        $person = $this->novata('Leo Teste');
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE pessoa_id = ?', [$this->leo->user->getUserId(), $person]);
        $email = $this->s->pessoas->emailPrincipal($person)['email'];
        $this->assertSame(['is_on' => true, 'address' => $email, 'why_not' => null], array_diff_key($ask($this->leo)->body, ['event' => 0]));
        $turn = fn(mixed $on): Answer => $this->post($this->leo, $address(), ['round' => $this->rodada, 'is_on' => $on]);
        $this->assertFalse($turn(false)->body['is_on']);
        $this->assertFalse($ask($this->leo)->body['is_on']);
        $this->assertTrue($turn(true)->body['is_on']);
        $this->assertSame(422, $turn('x')->status);
        $this->assertRefused(403, 'forbidden', $this->get($this->leo, "{$address('projeto')}&round={$this->rodada}"));
        $this->assertRefused(403, 'forbidden', $this->get($this->leo, "{$address()}&round=999999"));
    }

    /** Who leads Projeto sees Bia and not Ana. HR reads everything here and moves nobody. HR of another program gets nothing. */
    public function testWhoSeesWhat(): void
    {
        $this->tell(['Ana', 'Bia']);
        $page = (string) json_encode($this->page($this->leader('projeto'), 'projeto')->body);
        $this->assertStringContainsString('Bia Teste', $page);
        $this->assertStringNotContainsString('Ana Teste', $page);
        $hr = $this->page($this->rh)->body;
        $this->assertStringContainsString('página da alocação', $hr['why_not']);
        $this->assertNotContains(null, array_column($hr['days'][0]['activities'][0]['people'], 'phone'));
        $this->assertRefused(403, 'forbidden', $this->send(['change' => $this->toTenda1(), 'rehearsal' => true], $this->rh));
        $this->assertRefused(403, 'forbidden', $this->page($this->with('volunteer_hr', 'AERO', 'fora')));
    }
}
