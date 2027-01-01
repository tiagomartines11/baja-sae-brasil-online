<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Volunteer;

use Baja\Tests\Api\App\Hr\AllocationApiTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Minhas atividades": what somebody with a place reads about their work at the
 * event, and how they answer (BAJAAPP-152).
 *
 * The rules are tested with the services (tests/Voluntario/Db/EnviosAlocacaoTest,
 * MeioDoDiaTest, MensagemAlocacaoTest). Here the question is what crosses to the
 * page: all that HR sent, and nothing that HR did not send.
 *
 * AllocationApiTestCase says what is there when a test begins: an event from
 * Wednesday 18 to Saturday 21 March 2099, and today is 10 January. In each test
 * HR acts through HR's own addresses, so both sides are the real ones.
 */
#[Group('voluntarios')]
final class ActivitiesTest extends AllocationApiTestCase
{
    private const HERE = '?event=' . self::EVENT . '&part=presencial';
    private const PAGE = 'signup/activities' . self::HERE;
    /** Long and odd, so that finding it anywhere can only mean one thing. */
    private const REASON = 'MOTIVO-QUE-SO-O-RH-LE';

    /**
     * Before HR tells Ana, her page is exactly the one of somebody for whom
     * there is nothing: Bia, who has a place and no work, Caio, who never signed
     * up, and an event's part that does not exist. If the answers were not the
     * same, anybody could try the address every day to learn what HR is preparing.
     */
    public function testNothingIsThereUntilHrSendsIt(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $caio = $this->newcomer('Caio Teste');

        $ana = $this->get($this->callers['Ana'], self::PAGE);
        $this->assertRefused(404, 'not_found', $ana);
        $this->assertSame($ana->body, $this->get($this->callers['Bia'], self::PAGE)->body);
        $this->assertSame($ana->body, $this->get($caio, self::PAGE)->body);
        $this->assertSame($ana->body, $this->get($this->callers['Ana'], 'signup/activities?event=' . self::EVENT . '&part=inventada')->body);
        $this->assertNull($this->part('Ana')['activities']);
        // Nor by answering, which would say that there is something to answer.
        foreach (['confirm' => [], 'cannot' => ['days' => [self::WED]]] as $answer => $more) {
            $this->assertSame($ana->body, $this->answer('Ana', $answer, ['number' => 1] + $more)->body);
        }
    }

    /** An activity that is part of another one: both names. It is the same whether or not the sign-up form offers it, and Tenda 1 is not there. */
    public function testTheActivityAtTheTop(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('seguranca-1', self::WED));
        $this->tell(['Ana']);
        [$day] = $this->page('Ana')['days'];
        $this->assertSame([['Tenda 1'], ['Segurança']], [$day['activities'], $day['tops']]);
    }

    /**
     * HR sends. Ana reads the day, the hours, the name of the activity and HR's
     * message. Her list of sign-ups says that there is something to answer.
     */
    public function testWhatTheyRead(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->put('Ana', $this->line('final', self::FRI, 1, ['inicio' => '13:00', 'fim' => '18:00']));
        $this->tell(['Ana'], 'Leve sapato fechado.');

        $page = $this->page('Ana');
        $this->assertSame([[self::WED, '08:00', '18:00', ['Projeto'], [null], []], [self::FRI, '13:00', '18:00', ['Final']]], [array_slice(array_values($page['days'][0]), 0, 6), array_slice(array_values($page['days'][1]), 0, 4)]);
        $this->assertSame(['Leve sapato fechado.', [], [], null, true], [$page['message'], $page['earlier_messages'], $page['changes'], $page['answer'], $page['may_answer']]);
        $this->assertSame([null, true, false], [$this->part('Ana')['activities']['answer'], $this->part('Ana')['activities']['may_answer'], $this->part('Ana')['activities']['has_changed']]);
    }

    /**
     * "Confirmar". Ana had not confirmed her place in the event yet, and this
     * does it too: she should not have to press two buttons to say one thing.
     * Pressing again changes nothing: the page may be open on two devices.
     */
    public function testConfirmingAlsoConfirmsThePlace(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->tell(['Ana']);
        $this->assertSame('selecionado', $this->page('Ana')['part']['state']);

        $answered = $this->answer('Ana', 'confirm', ['number' => 1, 'comment' => 'Chego cedo.']);
        $this->assertSame([200, 'confirmado', 'confirmed', 'Chego cedo.'], [$answered->status, $answered->body['part']['state'], $answered->body['answer']['kind'], $answered->body['answer']['comment']]);
        $this->assertSame($answered->body, $this->answer('Ana', 'confirm', ['number' => 1, 'comment' => 'Chego cedo.'])->body);
        $this->assertSame(['confirmado', null, 'confirmed'], [$this->part('Ana')['state'], $this->part('Ana')['confirm'], $this->part('Ana')['activities']['answer']]);
        $this->assertSame('confirmed', $this->messages()['Ana']['situation'], 'and HR sees it');
    }

    /**
     * "Não posso em algum dia". Ana cannot on Wednesday. She keeps her place and
     * her work, also on Wednesday, until HR decides. Later she can after all, and
     * confirms: the last answer is the one that counts.
     */
    public function testCannotOnOneOfTheDays(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->put('Ana', $this->line('final', self::FRI));
        $this->tell(['Ana']);

        $page = $this->answer('Ana', 'cannot', ['number' => 1, 'days' => [self::WED], 'comment' => 'Tenho prova.'])->body;
        $this->assertSame(['cannot', [self::WED], 'Tenho prova.', true, 2], [$page['answer']['kind'], $page['answer']['days'], $page['answer']['comment'], $page['may_answer'], count($page['days'])]);
        $this->assertSame('selecionado', $page['part']['state'], 'a "no" to one day confirms nothing, and gives nothing up');
        $this->assertSame([self::WED . ' Projeto' => ['Ana'], self::FRI . ' Final' => ['Ana']], $this->whoIsWhere());

        $this->assertSame(['confirmed', []], array_slice(array_values($this->answer('Ana', 'confirm', ['number' => 1])->body['answer']), 0, 2));
    }

    /** What the page never sends, and somebody trying things might: a day that is not theirs, no day, a word in the place of a number. Nothing is saved. */
    public function testWrongAnswers(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->tell(['Ana']);
        foreach ([[], [self::THU], ['ontem']] as $days) {
            $this->assertSame(422, $this->answer('Ana', 'cannot', ['number' => 1, 'days' => $days])->status, (string) json_encode($days));
        }
        foreach ([['number' => 1], ['number' => 1, 'days' => 'todos'], ['number' => 1, 'days' => [18]], ['number' => 'um', 'days' => [self::WED]], ['number' => 1, 'days' => [self::WED], 'comment' => 7]] as $body) {
            $this->assertRefused(422, 'invalid_fields', $this->answer('Ana', 'cannot', $body));
        }
        $this->assertSame(422, $this->answer('Ana', 'confirm', ['number' => 1, 'comment' => str_repeat('a', 501)])->status);
        $this->assertNull($this->page('Ana')['answer']);
    }

    /**
     * Ana has the page open, and HR moves her from Projeto to Final. She presses
     * "Confirmar", meaning Projeto. It is refused: otherwise HR would read that
     * she agreed to something she never saw. The page then shows what changed.
     */
    public function testTheyAnswerWhatWasOnTheScreen(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $line = $this->line('projeto', self::WED));
        $this->tell(['Ana'], 'Primeira mensagem.');
        $this->move('Ana', $line, $this->line('final', self::WED), ['tell' => true, 'messages' => [(string) $this->people['Ana'] => 'Segunda mensagem.']]);

        $this->assertRefused(409, 'out_of_date', $this->answer('Ana', 'confirm', ['number' => 1]));
        $page = $this->page('Ana');
        $this->assertSame([2, null], [$page['number'], $page['answer']]);
        $this->assertSame([[self::WED, ['Projeto'], ['Final']]], array_map(static fn(array $c): array => [$c['day'], $c['before']['activities'], $c['now']['activities']], $page['changes']));
        // A new message does not take the older one away.
        $this->assertSame(['Segunda mensagem.', ['Primeira mensagem.']], [$page['message'], array_column($page['earlier_messages'], 'message')]);
        $this->assertTrue($this->part('Ana')['activities']['has_changed']);
    }

    /**
     * HR moves Ana and presses "Salvar sem avisar". She was told of Projeto, and
     * goes on reading Projeto, on every page, until HR tells her. HR's reason is
     * on none of them, before or after.
     */
    public function testAChangeNobodyToldThemAbout(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $line = $this->line('projeto', self::WED));
        $this->tell(['Ana']);
        $before = $this->page('Ana');
        $this->move('Ana', $line, $this->line('final', self::WED));

        $this->assertSame($before, $this->page('Ana'));
        $this->assertStringNotContainsString(self::REASON, $this->everythingTheyRead('Ana'));
        $this->tell(['Ana'], 'Mudamos você de lugar.');
        $everything = $this->everythingTheyRead('Ana');
        $this->assertStringContainsString('Mudamos você de lugar.', $everything, 'or this test would be looking in the wrong place');
        $this->assertStringNotContainsString(self::REASON, $everything);
    }

    /**
     * The WhatsApp group of Projeto. Whoever has the link can enter, and see the
     * phone of everybody there. So Ana, who works in Projeto, gets it, and Bia,
     * who works in Final, never does. It is not in any e-mail either.
     */
    public function testTheGroupIsOnlyForWhoWorksThere(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->put('Bia', $this->line('final', self::WED));
        $link = 'https://chat.whatsapp.com/GrupoInventado';
        $this->s->orientacoes->salvar($this->activity('projeto'), $link, 'Encontro na porta 3.', $this->rh->user);
        $this->assertStringNotContainsString('GrupoInventado', $this->everythingTheyRead('Ana'), 'nothing before HR tells her');
        $this->tell(['Ana', 'Bia']);

        $this->assertSame([['activity' => 'Projeto', 'whatsapp' => $link, 'note' => 'Encontro na porta 3.']], $this->page('Ana')['days'][0]['guidance']);
        $this->assertSame([], $this->page('Bia')['days'][0]['guidance']);
        $this->assertStringNotContainsString('GrupoInventado', $this->everythingTheyRead('Bia'));
        $this->enviarFila();
        $this->assertStringNotContainsString('GrupoInventado', (string) json_encode($this->carteiro->enviados, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Thursday at noon, at the event. HR moves Ana from Projeto to Final and
     * says that she was in Projeto until 12:00. She reads both: what she did, and
     * where she is from now on.
     */
    public function testInTheMiddleOfADay(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $line = $this->line('projeto', self::THU));
        $this->tell(['Ana']);
        $this->clock->moveTo(self::THU . ' 12:00:00');
        $this->move('Ana', $line, $this->line('final', self::THU), ['tell' => true, 'worked_until' => [(string) $this->people['Ana'] => '12:00']]);

        [$day] = $this->page('Ana')['days'];
        $this->assertSame(['12:00', '18:00', ['Final']], [$day['from'], $day['to'], $day['activities']]);
        $this->assertSame([['from' => '08:00', 'to' => '12:00', 'activities' => ['Projeto'], 'tops' => [null]]], $day['done']);
    }

    /**
     * Leaving the event is another button. Afterwards there are no activities to
     * read: the page answers as if nothing had ever been sent.
     */
    public function testLeavingTheEvent(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->tell(['Ana']);
        $left = $this->post($this->callers['Ana'], 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial'])->body['signup']['parts'][0];
        $this->assertSame(['desistiu', null], [$left['state'], $left['activities']]);
        $this->assertRefused(404, 'not_found', $this->get($this->callers['Ana'], self::PAGE));
        $this->assertSame([self::WED . ' Projeto' => []], $this->whoIsWhere());
    }

    /** After the event the page can still be read, and there is nothing to answer any more. */
    public function testOnceItIsOver(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->tell(['Ana']);
        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->assertSame([false, ['Projeto']], [$this->page('Ana')['may_answer'], $this->page('Ana')['days'][0]['activities']]);
        $this->assertRefused(409, 'not_possible_now', $this->answer('Ana', 'confirm', ['number' => 1]));
    }

    /** Where HR asks for an answer until a day, the page says so. Late, she can still answer. */
    public function testTheDeadline(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->s->itens->salvar($this->rodada, 'atividades', ['nome' => 'Confirmar as atividades', 'tipo' => 'alocacao', 'ordem' => 9, 'prazo' => '2099-01-20 23:59:59'], $this->rh->user->getUserId());
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->tell(['Ana']);
        $this->assertSame(['2099-01-20T23:59:59-03:00', false], [$this->page('Ana')['deadline'], $this->page('Ana')['is_late']]);
        $this->clock->moveTo('2099-01-21 08:00:00');
        $this->assertSame([true, true], [$this->part('Ana')['activities']['is_late'], $this->part('Ana')['activities']['may_answer']]);
        $this->assertSame(200, $this->answer('Ana', 'confirm', ['number' => 1])->status);
        $this->assertFalse($this->page('Ana')['is_late'], 'answered, so nothing is late');
    }

    // ---- Shared ------------------------------------------------------------

    /** The page, which must open. @return array<string, mixed> */
    private function page(string $name): array
    {
        $answer = $this->get($this->callers[$name], self::PAGE);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /** @param array<string, mixed> $body */
    private function answer(string $name, string $kind, array $body): \Baja\Api\App\Answer
    {
        return $this->post($this->callers[$name], "signup/activities/$kind" . self::HERE, $body + ['comment' => null]);
    }

    /** Their part of the event, as "Minha inscrição" has it. @return array<string, mixed> */
    private function part(string $name): array
    {
        return $this->get($this->callers[$name], 'signup?event=' . self::EVENT)->body['signup']['parts'][0];
    }

    /** HR moves them to another line, with a reason. It must work. @param array<string, mixed> $how */
    private function move(string $name, int $from, int $to, array $how = []): void
    {
        $saved = $this->save(['kind' => 'move', 'person' => $this->people[$name], 'line' => $from, 'to' => ['kind' => 'line', 'line' => $to]], $how + ['reason' => self::REASON]);
        $this->assertSame([200, true], [$saved->status, $saved->body['saved'] ?? null], (string) json_encode($saved->body, JSON_UNESCAPED_UNICODE));
    }
}
