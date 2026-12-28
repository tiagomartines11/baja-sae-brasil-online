<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR's board, "Quem faz o quê", and every change made there.
 *
 * A change is always two requests. The first, the REHEARSAL, saves nothing and
 * says what would happen. The second saves it, and carries the "mark" of the
 * first, so that HR never saves something other than what they read.
 */
#[Group('voluntarios')]
final class AllocationTest extends AllocationApiTestCase
{
    /** Easy to recognise, so that finding it anywhere is no accident. */
    private const REASON = 'MOTIVO-QUE-SO-O-RH-LE';

    // ---- The board ---------------------------------------------------------

    /**
     * Projeto asks for two people on Wednesday, and only Ana is there. The page
     * gets the whole event in one answer: what is missing, who can still come
     * that day, and how many people nobody told yet. The manager sees the same,
     * but may not tell people, and the page has to know that.
     */
    public function testTheBoard(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => [self::THU]]);
        $line = $this->line('projeto', self::WED, 2);
        $this->put('Ana', $line);

        $board = $this->board();
        $this->assertSame([[self::WED, self::THU, self::FRI, self::SAT], ['from' => '08:00', 'to' => '18:00'], '2099-01-10'], [$board['days'], $board['hours'], $board['now']['day']]);
        [$shown] = $board['lines'];
        $this->assertSame([$line, 'asked', self::WED, '08:00', '18:00', 2, 1], [$shown['id'], $shown['kind'], $shown['day'], $shown['from'], $shown['to'], $shown['places'], $shown['missing']]);
        $this->assertSame([['person' => $this->people['Ana'], 'since' => null, 'warnings' => [], 'must_move' => false]], $shown['placed']);
        $people = self::byFirstName($board['people']);
        $this->assertSame([[self::THU, self::FRI, self::SAT], [self::THU]], [array_column($people['Ana']['free'], 'day'), array_column($people['Bia']['free'], 'day')], 'Ana is busy on Wednesday, and Bia only comes on Thursday');
        $this->assertSame([1, 0, true], [$board['untold'], $board['told'], $board['may_tell']]);

        $this->assertFalse($this->board($this->with('volunteer_manager'))['may_tell']);
    }

    /** Before the result is out there is no allocation. The page opens, and has nothing in it: it must not tell HR who got a place. */
    public function testBeforeTheResult(): void
    {
        $this->signedUp('Ana Teste');
        $board = $this->board();
        $this->assertSame([null, [], [], 0], [$board['published_at'], $board['lines'], $board['people'], $board['untold']]);
    }

    // ---- Each change -------------------------------------------------------

    /**
     * The five changes, one after the other, each saved without telling
     * anybody. The board after each one is what HR wanted, and at the end no
     * volunteer has read anything: "Salvar sem avisar" is silent.
     */
    public function testEachChange(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        [$projeto, $final, $thursday] = [$this->line('projeto', self::WED), $this->line('final', self::WED), $this->line('final', self::THU)];
        [$ana, $bia, $caio] = [$this->people['Ana'], $this->people['Bia'], $this->people['Caio']];

        $this->put('Ana', $projeto);
        $this->put('Bia', $final);
        $where = fn(): array => array_slice($this->whoIsWhere(), 0, 3);
        $this->assertEquals([self::WED . ' Projeto' => ['Ana'], self::WED . ' Final' => ['Bia'], self::THU . ' Final' => []], $where());

        // Ana and Bia trade places.
        $this->saved(['kind' => 'swap', 'person' => $ana, 'line' => $projeto, 'other' => $bia, 'other_line' => $final]);
        $this->assertEquals([self::WED . ' Projeto' => ['Bia'], self::WED . ' Final' => ['Ana'], self::THU . ' Final' => []], $where());

        // Caio takes Bia's place, and Bia has nothing to do that day.
        $this->saved(['kind' => 'replace', 'person' => $bia, 'line' => $projeto, 'enters' => $caio, 'to' => ['kind' => 'nowhere']]);
        $this->assertEquals([self::WED . ' Projeto' => ['Caio'], self::WED . ' Final' => ['Ana'], self::THU . ' Final' => []], $where());

        // Caio goes to another day.
        $this->saved(['kind' => 'move', 'person' => $caio, 'line' => $projeto, 'to' => ['kind' => 'line', 'line' => $thursday]]);
        $this->assertEquals([self::WED . ' Projeto' => [], self::WED . ' Final' => ['Ana'], self::THU . ' Final' => ['Caio']], $where());

        // Ana leaves, and stays in the event.
        $this->saved(['kind' => 'remove', 'person' => $ana, 'line' => $final, 'to' => ['kind' => 'nowhere']]);
        $this->assertEquals([self::WED . ' Projeto' => [], self::WED . ' Final' => [], self::THU . ' Final' => ['Caio']], $where());

        $this->assertSame([null, null, null], array_map($this->theirs(...), ['Ana', 'Bia', 'Caio']));
        $this->assertSame([], $this->enviarFila(), 'and no e-mail');
    }

    /** @param array<string, mixed> $change */
    private function saved(array $change, array $how = []): array
    {
        $answer = $this->save($change, $how);
        $this->assertSame([200, true], [$answer->status, $answer->body['saved'] ?? null], (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($answer->body['board'], 'the page draws the board again without asking for it');
        return $answer->body;
    }

    /**
     * "Salvar e avisar". Ana and Bia trade places, and HR writes something to
     * each. The rehearsal changes nothing and shows both. Then each reads her
     * own new activity and her own message, and not the other's.
     *
     * HR also typed a reason. It is on HR's page about Ana, and nowhere that
     * Ana or Bia can look. This matters most of all: a reason may be about
     * somebody's health, and once read it cannot be taken back.
     */
    public function testSavingAndTelling(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        [$projeto, $final] = [$this->line('projeto', self::WED), $this->line('final', self::WED)];
        $this->put('Ana', $projeto);
        $this->put('Bia', $final);
        $this->tell(['Ana', 'Bia']);
        $this->esvaziarFila();
        $swap = ['kind' => 'swap', 'person' => $this->people['Ana'], 'line' => $projeto, 'other' => $this->people['Bia'], 'other_line' => $final];

        $rehearsal = $this->rehearse($swap)->body;
        $this->assertSame([false, null, [], false], [$rehearsal['saved'], $rehearsal['board'], $rehearsal['confirm'], $rehearsal['is_extra']]);
        $ana = self::byFirstName($rehearsal['people'])['Ana'];
        $this->assertSame([['Projeto'], ['Final'], true, null], [$ana['changes'][0]['before']['activities'], $ana['changes'][0]['now']['activities'], $ana['would_be_told'], $ana['cannot_tell']]);
        $this->assertSame(['Projeto'], $this->theirs('Ana')['dias'][0]['atividades'], 'a rehearsal changes nothing');

        $done = $this->save($swap, ['reason' => self::REASON, 'tell' => true, 'mark' => $rehearsal['mark'], 'messages' => [$this->people['Ana'] => 'Leve sapato fechado.', $this->people['Bia'] => 'Procure o Caio.']])->body;
        $this->assertSame([true, [true, true], 0, 2], [$done['saved'], array_column($done['people'], 'told'), $done['board']['untold'], $done['board']['told']]);
        $this->assertSame([['Final'], 'Leve sapato fechado.'], [$this->theirs('Ana')['dias'][0]['atividades'], $this->theirs('Ana')['mensagem']]);
        $this->assertSame([['Projeto'], 'Procure o Caio.'], [$this->theirs('Bia')['dias'][0]['atividades'], $this->theirs('Bia')['mensagem']]);

        foreach (['Ana', 'Bia'] as $name) {
            $this->assertStringNotContainsString(self::REASON, $this->everythingTheyRead($name));
        }
        $this->assertStringContainsString('sapato fechado', $this->everythingTheyRead('Ana'), 'the same search does find what is hers to read');
        $this->assertStringNotContainsString('sapato fechado', $this->everythingTheyRead('Bia'));
        $history = $this->get($this->rh, "manage/volunteers/round/allocation/person?prog=ZZEXEMPLO&round={$this->rodada}&person={$this->people['Ana']}")->body;
        $this->assertStringContainsString(self::REASON, (string) json_encode($history['places']));
        $this->assertSame(['Leve sapato fechado.', null], array_column($history['told'], 'message'), 'newest first');
    }

    /** A message only goes with something new. When HR saves without telling, a message would be lost in silence, so it is refused and nothing is saved. */
    public function testAMessageThatWouldNotGo(): void
    {
        $this->withPlace(['Ana' => null]);
        $change = $this->placing('Ana', $this->line('projeto', self::WED));
        $refused = $this->save($change, ['tell' => false, 'messages' => [$this->people['Ana'] => 'Leve sapato fechado.']]);
        $this->assertSame(422, $refused->status, (string) json_encode($refused->body));
        $this->assertSame([[]], array_values($this->whoIsWhere()));
    }

    // ---- What needs a reason, or a second look -----------------------------

    /**
     * Projeto wants one person and has Ana. HR wants Bia there too: an extra
     * place. It needs a reason. The demand still reads "1", so that nobody
     * thinks that more was asked for.
     */
    public function testAnExtraPlaceNeedsAReason(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $line = $this->line('projeto', self::WED);
        $this->put('Ana', $line);
        $extra = ['kind' => 'place', 'person' => $this->people['Bia'], 'to' => ['kind' => 'activity', 'activity' => $this->activity('projeto'), 'day' => self::WED, 'hours' => null]];

        $this->assertSame('not_possible_now', $this->rehearse($this->placing('Bia', $line))->body['code'] ?? null, 'the place itself is full');
        $this->assertTrue($this->rehearse($extra)->body['is_extra']);
        $this->assertSame(422, $this->save($extra)->status);
        $lines = $this->saved($extra, ['reason' => 'Mais trabalho que o previsto'])['board']['lines'];
        $this->assertEqualsCanonicalizing(['asked', 'extra'], array_column($lines, 'kind'));
        $this->assertSame([1, 0], [$lines[0]['places'], $lines[0]['missing']]);
    }

    /**
     * Bia said that she only comes on Thursday, and HR puts her on Wednesday.
     * That is allowed, but never by accident: the rehearsal says what is not
     * right, and without "confirmed" and a reason nothing is saved. Afterwards
     * the board still shows the warning, for whoever looks next.
     */
    public function testGoingOnDespiteAWarning(): void
    {
        $this->withPlace(['Bia' => [self::THU]]);
        $change = $this->placing('Bia', $this->line('projeto', self::WED));
        $this->assertStringContainsString('Fora dos dias', implode(' ', $this->rehearse($change)->body['confirm']) . implode(' ', $this->rehearse($change)->body['people'][0]['confirm']));

        $this->assertRefused(409, 'not_possible_now', $this->save($change));
        $this->assertSame(422, $this->save($change, ['confirmed' => true])->status, 'a reason is missing');
        $board = $this->saved($change, ['confirmed' => true, 'reason' => 'A própria pessoa pediu'])['board'];
        $this->assertStringContainsString('Fora dos dias', $board['lines'][0]['placed'][0]['warnings'][0]);
    }

    // ---- During the event --------------------------------------------------

    /**
     * Wednesday, 10:42. Ana has been on Projeto since 8:00, and HR moves her.
     * The page must ask until when she worked there, with the present time
     * filled in: her certificate may count those hours.
     *
     *   - "11:30" is in the future, and is refused
     *   - 10:30 is kept, and Ana reads that she did Projeto until then
     *
     * Bia works on Thursday, which has not begun: nothing is asked about her.
     */
    public function testAPlaceThatHasStarted(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        [$projeto, $final, $thursday] = [$this->line('projeto', self::WED), $this->line('final', self::WED), $this->line('final', self::THU)];
        $this->put('Ana', $projeto);
        $this->put('Bia', $thursday);
        $this->clock->moveTo(self::WED . ' 10:42:00');
        $move = ['kind' => 'move', 'person' => $this->people['Ana'], 'line' => $projeto, 'to' => ['kind' => 'line', 'line' => $final]];

        $rehearsal = $this->rehearse($move)->body;
        $this->assertSame(['10:42', '10:42'], [$rehearsal['time'], $rehearsal['people'][0]['worked_until']]);
        $this->assertNull($this->rehearse(['kind' => 'remove', 'person' => $this->people['Bia'], 'line' => $thursday, 'to' => ['kind' => 'nowhere']])->body['people'][0]['worked_until']);

        $this->assertSame(422, $this->save($move, ['worked_until' => [$this->people['Ana'] => '11:30'], 'mark' => $rehearsal['mark']])->status);
        $done = $this->saved($move, ['worked_until' => [$this->people['Ana'] => '10:30'], 'tell' => true]);
        $final = array_column($done['board']['lines'], null, 'id')[$final];
        $this->assertNotNull($final['placed'][0]['since'], 'she is there only from now on');
        $this->assertSame([['Projeto']], array_column($this->theirs('Ana')['dias'][0]['feito'], 'atividades'));
    }

    /** Wednesday, 20:00: the work was over at 18:00. The page fills in 18:00, and HR may also say that Ana never came. */
    public function testAPlaceThatIsOver(): void
    {
        $this->withPlace(['Ana' => null]);
        $line = $this->line('projeto', self::WED);
        $this->put('Ana', $line);
        $this->clock->moveTo(self::WED . ' 20:00:00');
        $remove = ['kind' => 'remove', 'person' => $this->people['Ana'], 'line' => $line, 'to' => ['kind' => 'nowhere']];
        $this->assertSame('18:00', $this->rehearse($remove)->body['people'][0]['worked_until']);
        $this->saved($remove, ['worked_until' => [$this->people['Ana'] => false], 'reason' => 'Faltou alguém']);
        $history = $this->get($this->rh, "manage/volunteers/round/allocation/person?prog=ZZEXEMPLO&round={$this->rodada}&person={$this->people['Ana']}")->body['places'];
        $this->assertSame([null, 'Faltou alguém'], [$history[0]['worked'], $history[0]['left']['reason']]);
    }

    // ---- Two of HR at once, and a bad signal -------------------------------

    /** HR opens a change, and before the last press a colleague changes the same person. Nothing is saved, and the page says to look again. */
    public function testAColleagueWasFaster(): void
    {
        $this->withPlace(['Ana' => null]);
        [$projeto, $final] = [$this->line('projeto', self::WED), $this->line('final', self::WED)];
        $mark = $this->rehearse($this->placing('Ana', $projeto))->body['mark'];
        $colleague = $this->hr('colega');
        $this->assertTrue($this->save($this->placing('Ana', $final), [], $colleague)->body['saved']);
        $refused = $this->save($this->placing('Ana', $projeto), ['mark' => $mark]);
        $this->assertSame(409, $refused->status);
        $this->assertEquals([self::WED . ' Projeto' => [], self::WED . ' Final' => ['Ana']], $this->whoIsWhere());
        $this->assertSame(422, $this->manage($this->rh, 'round/allocation/change', ['round' => $this->rodada, 'change' => $this->placing('Ana', $projeto), 'rehearsal' => false])->status, 'saving without having seen a rehearsal is not possible');
    }

    /**
     * HR presses "Salvar" in the middle of a field, and the answer never
     * comes. Did it work? The page asks, with the hour of the rehearsal.
     *
     *   - not saved: "no"
     *   - saved: "yes", and who was told
     *   - a colleague's change is not mine: "no"
     */
    public function testWasItSaved(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $line = $this->line('projeto', self::WED, 2);
        $at = $this->rehearse($this->placing('Ana', $line))->body['at'];
        $ask = fn(string $name) => $this->manage($this->rh, 'round/allocation/was-saved', ['round' => $this->rodada, 'since' => $at, 'people' => [$this->people[$name]]])->body;
        $this->assertSame([false, []], [$ask('Ana')['saved'], $ask('Ana')['told_people']]);

        $this->clock->moveTo('2099-01-10 12:30:00');
        $this->saved($this->placing('Ana', $line), ['tell' => true]);
        $this->assertSame([true, [$this->people['Ana']]], [$ask('Ana')['saved'], $ask('Ana')['told_people']]);

        $this->save($this->placing('Bia', $line), [], $this->hr('colega'));
        $this->assertFalse($ask('Bia')['saved']);
    }

    // ---- Who may -----------------------------------------------------------

    /** The manager prepares and may not tell people. "Salvar sem avisar" works, and "Salvar e avisar" saves nothing at all. */
    public function testTheManagerMayNotTell(): void
    {
        $this->withPlace(['Ana' => null]);
        $change = $this->placing('Ana', $this->line('projeto', self::WED));
        $manager = $this->with('volunteer_manager');
        $this->assertRefused(403, 'forbidden', $this->save($change, ['tell' => true], $manager));
        $this->assertNull($this->theirs('Ana'));
        $this->assertTrue($this->save($change, [], $manager)->body['saved']);
        $this->assertNull($this->theirs('Ana'));
    }

    /**
     * HR decided to keep Ana away from Projeto, and she is still there on
     * Thursday. Anything sent to her now would tell her to go there, so she
     * cannot be told about Wednesday either. Nothing is saved, and HR reads who
     * and why. Then HR saves it and tells only Bia.
     */
    public function testSomebodyWhoCannotBeTold(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        [$thursday, $final, $safety] = [$this->line('projeto', self::THU), $this->line('final', self::WED), $this->line('seguranca', self::WED)];
        $this->put('Ana', $thursday);
        $this->put('Ana', $final);
        $this->put('Bia', $safety);
        $relation = $this->s->relacoes->ler((int) $this->s->pessoas->porConta($this->callers['Ana']->forumUserId), 'ZZEXEMPLO')['relacao_id'];
        $this->s->relacoes->restringir($relation, 'Teste', $this->rh->user, [], [$this->s->cadastros->idDoCodigo('atividade_catalogo', 'ZZEXEMPLO', 'projeto')]);

        $swap = ['kind' => 'swap', 'person' => $this->people['Ana'], 'line' => $final, 'other' => $this->people['Bia'], 'other_line' => $safety];
        $refused = $this->save($swap, ['tell' => true])->body;
        $this->assertSame([false, null], [$refused['saved'], $refused['board']]);
        $why = array_column($refused['people'], 'cannot_tell', 'name');
        $this->assertNull($why['Bia Teste']);
        $this->assertStringContainsString('o RH decidiu que ela fica fora', $why['Ana Teste']);

        $done = $this->saved($swap, ['tell' => true, 'without_telling' => [$this->people['Ana']]]);
        $this->assertSame(['Ana Teste' => false, 'Bia Teste' => true], array_column($done['people'], 'told', 'name'));
        $this->assertSame(1, $done['board']['untold'], 'Ana stays on the count of people to be told');
    }

    // ---- Several people at once --------------------------------------------

    /**
     * Segurança is what people do on Wednesday when they have nothing else.
     * Ana and Bia have nothing, and Caio cannot come. HR sees that, ticks Ana
     * and Bia, and they go there in one step.
     */
    public function testWhoeverIsLeft(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null, 'Caio' => [self::THU]]);
        $address = "manage/volunteers/round/allocation/left?prog=ZZEXEMPLO&round={$this->rodada}&day=" . self::WED;
        $this->assertSame(409, $this->get($this->rh, $address)->status, 'that day has no default activity yet');
        $this->assertSame(200, $this->manage($this->rh, 'round/default-activity', ['round' => $this->rodada, 'day' => self::WED, 'seen' => null, 'activity' => $this->activity('seguranca'), 'limit' => null])->status);
        $left = $this->get($this->rh, $address)->body;
        $this->assertSame([['Ana Teste', 'Bia Teste'], 1], [array_column($left['fit'], 'name'), count($left['do_not_fit']) + $left['cannot_come']]);

        $board = $this->saved(['kind' => 'left', 'day' => self::WED, 'people' => array_column($left['fit'], 'person')])['board'];
        $this->assertSame(['default', 2, 0], [$board['lines'][0]['kind'], count($board['lines'][0]['placed']), $board['lines'][0]['missing']]);
    }

    /** Two empty places and two people. HR ticks one suggestion of the two: only that one is done, and nobody is told. */
    public function testSuggestions(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->line('projeto', self::WED);
        $this->line('final', self::WED);
        $suggested = $this->get($this->rh, "manage/volunteers/round/allocation/suggestions?prog=ZZEXEMPLO&round={$this->rodada}")->body['suggestions'];
        $this->assertCount(2, $suggested);
        $done = $this->manage($this->rh, 'round/allocation/accept', ['round' => $this->rodada, 'chosen' => [['person' => $suggested[0]['person'], 'line' => $suggested[0]['line']]]]);
        $this->assertSame([1, [], 1], [$done->body['placed'], $done->body['refused'], $done->body['untold']]);
        // The same one again, from an old page: named, and nothing breaks.
        $again = $this->manage($this->rh, 'round/allocation/accept', ['round' => $this->rodada, 'chosen' => [['person' => $suggested[0]['person'], 'line' => $suggested[0]['line']]]])->body;
        $this->assertSame([0, 1], [$again['placed'], count($again['refused'])]);
    }

    /** The list for "Colocar alguém": whoever fits comes first, and whoever does not says why. Somebody who works that day is not on it. */
    public function testWhoCouldGo(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => [self::THU], 'Caio' => null]);
        $this->put('Caio', $this->line('final', self::WED));
        $who = $this->manage($this->rh, 'round/allocation/who', ['round' => $this->rodada, 'line' => $this->line('projeto', self::WED)])->body['people'];
        $this->assertSame([$this->people['Ana'], $this->people['Bia']], array_column($who, 'person'));
        $this->assertSame([[], 1], [$who[0]['warnings'], count($who[1]['warnings'])]);
    }

    // ---- Size --------------------------------------------------------------

    /**
     * An event of real size: 160 people, on each of four days. HR does this
     * standing, on a phone, so each press must answer soon.
     *
     * The times are far above what it takes here, so that a slow machine does
     * not fail the test. One query for each person would.
     */
    public function testAnEventOfRealSize(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->crowd(159);
        foreach ([self::WED, self::THU, self::FRI, self::SAT] as $day) {
            foreach (['seguranca' => 60, 'projeto' => 60, 'final' => 40] as $activity => $people) {
                $this->line($activity, $day, $people);
            }
        }
        $address = fn(string $what): string => "manage/volunteers/round/allocation$what?prog=ZZEXEMPLO&round={$this->rodada}";
        $timed = function (string $what, float $limit, \Closure $do): Answer {
            $start = hrtime(true);
            $answer = $do();
            $seconds = (hrtime(true) - $start) / 1e9;
            if (getenv('SHOW_TIMES') !== false) {
                fwrite(STDERR, sprintf("%-22s %.2f s\n", $what, $seconds));
            }
            $this->assertSame(200, $answer->status, $what);
            $this->assertLessThan($limit, $seconds, $what);
            return $answer;
        };
        $suggested = $timed('suggestions', 10, fn(): Answer => $this->get($this->rh, $address('/suggestions')))->body['suggestions'];
        $this->assertCount(640, $suggested);
        $chosen = array_map(static fn(array $s): array => ['person' => $s['person'], 'line' => $s['line']], $suggested);
        $this->assertSame(640, $timed('accept them all', 30, fn(): Answer => $this->manage($this->rh, 'round/allocation/accept', ['round' => $this->rodada, 'chosen' => $chosen]))->body['placed']);

        $board = $timed('board', 5, fn(): Answer => $this->get($this->rh, $address('')))->body;
        $this->assertSame([160, 160, 0], [count($board['people']), $board['untold'], array_sum(array_column($board['lines'], 'missing'))]);
        $people = $timed('messages', 5, fn(): Answer => $this->get($this->rh, $address('/messages')))->body['people'];
        $marks = array_map(static fn(array $p): array => ['id' => $p['id'], 'mark' => $p['mark']], $people);
        $this->assertSame(160, $timed('tell everybody', 15, fn(): Answer => $this->manage($this->rh, 'round/allocation/tell', ['round' => $this->rodada, 'people' => $marks]))->body['sent']);

        [$one, $other] = [$board['lines'][0], $board['lines'][1]];
        $swap = ['kind' => 'swap', 'person' => $one['placed'][0]['person'], 'line' => $one['id'], 'other' => $other['placed'][0]['person'], 'other_line' => $other['id']];
        $this->assertSame($one['day'], $other['day']);
        $mark = $timed('rehearse a swap', 5, fn(): Answer => $this->rehearse($swap))->body['mark'];
        $done = $timed('swap and tell', 8, fn(): Answer => $this->save($swap, ['mark' => $mark, 'tell' => true]))->body;
        $this->assertSame([true, 0], [$done['saved'], $done['board']['untold']]);
    }

    /** People with a place, put straight into the database: through the pages it would take minutes. */
    private function crowd(int $how_many): void
    {
        $now = self::ABERTA;
        $rank = $this->rank('assessor');
        $this->banco->transacao(function () use ($how_many, $now, $rank): void {
            for ($i = 1; $i <= $how_many; $i++) {
                $p = $this->pessoa("Multidao $i");
                $this->banco->inserir('pessoa_email', ['pessoa_id' => $p, 'email' => "multidao$i@exemplo.invalid", 'principal' => 1, 'criado_em' => $now]);
                $this->banco->inserir('pessoa_cargo', ['pessoa_id' => $p, 'cargo_id' => $rank, 'inicio' => '2099-01-01', 'motivo' => 'Teste', 'criado_em' => $now]);
                $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $p, 'programa_id' => self::PROGRAM, 'estado' => 'aprovado', 'origem' => 'pessoa', 'enviado_em' => $now, 'criado_em' => $now]);
                $signup = $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $p, 'estado' => 'enviada', 'origem' => 'pessoa', 'enviada_em' => $now, 'criado_em' => $now]);
                $c = $this->banco->inserir('voluntario_candidatura', ['inscricao_id' => $signup, 'rodada_id' => $this->rodada, 'estado' => 'selecionado', 'criado_em' => $now]);
                $this->banco->inserir('voluntario_disponibilidade', ['candidatura_id' => $c, 'inicio' => self::WED . ' 00:00:00', 'fim' => '2099-03-22 00:00:00']);
            }
        });
    }
}
