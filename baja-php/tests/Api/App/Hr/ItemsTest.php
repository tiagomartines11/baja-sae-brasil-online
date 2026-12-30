<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * After the result is out: what each selected person still has to do. They
 * answer on their own page, and HR sees who is missing what.
 *
 * The event has five items: confirming, the diet and the shirt (questions), a
 * document to sign, and "Camiseta entregue", which only staff tick. The rules
 * of the items are in ItensTest and ItensRhTest.
 */
#[Group('voluntarios')]
final class ItemsTest extends HrApiTestCase
{
    private const ITEM = 'signup/item?event=' . self::EVENT . '&part=presencial&item=';

    private Caller $rh;
    private Caller $ana;
    private Caller $bia;
    /** Ana's candidacy, the number HR's page uses. */
    private int $person;

    /** Ana has the only place, and Bia waits. The result is approved, and not out yet. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->hr();
        $user = $this->rh->user;
        $this->ana = $this->approved('Ana Teste');
        $this->s->ajustes->mudarHoras($this->rodada, '14:00', '17:00', $user);
        $this->s->ajustes->mudarLimite($this->rodada, 10, $user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => []], $user), $user);
        $activity = (int) $this->banco->valor("SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = 'projeto'", [$this->rodada]);
        $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$activity], 'dia' => '2099-03-20', 'quantidade' => 1], $user);
        $run = $this->s->selecoes->rodar($this->rodada, $user);
        $this->s->selecoes->aprovar($run, $user, $this->s->selecoes->ler($run, $user)['impressao']);
        $this->bia = $this->approved('Bia Teste');
        $this->person = $this->candidatura($this->personOf($this->registrationOf($this->ana)));
    }

    private function approved(string $name): Caller
    {
        $caller = $this->signedUp($name);
        $this->s->analiseCadastros->aprovar($this->registrationOf($caller), $this->rank('assessor'), $this->rh->user, semCpf: true);
        return $caller;
    }

    /** What the person reads in their part of the event. @return array<string, array<string, mixed>> by code */
    private function toDo(Caller $caller): array
    {
        return array_column($this->get($caller, 'signup?event=' . self::EVENT)->body['signup']['parts'][0]['to_do'], null, 'code');
    }

    private function answer(Caller $caller, string $item, array $answers, bool $keep = false): Answer
    {
        $form = $this->get($this->ana, self::ITEM . $item)->body['form'];
        return $this->post($caller, self::ITEM . $item, ['version_id' => $form['version_id'], 'answers' => (object) $answers, 'keep' => $keep]);
    }

    /** What HR reads about Ana. @return array<string, array<string, mixed>> by name */
    private function ofAna(): array
    {
        return array_column($this->get($this->rh, "manage/volunteers/round/items/person?prog=ZZEXEMPLO&round={$this->rodada}&person={$this->person}")->body['items'], null, 'name');
    }

    private function change(string $what, string $item, array $body, ?Caller $who = null, ?string $seen = null): Answer
    {
        $now = $this->ofAna()[$item];
        return $this->manage($who ?? $this->rh, "round/items/$what", ['round' => $this->rodada, 'person' => $this->person, 'item' => $now['id'], 'seen' => $seen ?? $now['mark']] + $body);
    }

    /** @return array<string, string[]> person => what they are missing */
    private function missing(array $filters = []): array
    {
        $answer = $this->manage($this->rh, 'round/items/people', ['round' => $this->rodada, 'filters' => (object) $filters, 'page' => 1]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return array_map(static fn(array $p): array => array_column($p['items'], 'name'), array_column($answer->body['items'], null, 'name'));
    }

    // ---- The person --------------------------------------------------------

    /** Ana and Bia read the same until it is out, and the address of the diet's questions says nothing either. After it, Bia still gets the same refusal. */
    public function testNothingGivesTheResultAway(): void
    {
        $this->assertSame([[], []], [$this->toDo($this->ana), $this->toDo($this->bia)]);
        $refused = $this->get($this->ana, self::ITEM . 'alimentacao');
        $this->assertRefused(404, 'not_found', $refused);
        $this->assertEquals($refused, $this->get($this->bia, self::ITEM . 'alimentacao'));
        $this->assertEquals($refused, $this->get($this->ana, self::ITEM . 'nao-existe'));
        $this->assertSame([0, []], [$this->get($this->rh, "manage/volunteers/round/items?prog=ZZEXEMPLO&round={$this->rodada}")->body['people'], $this->missing()]);

        $this->publicar();
        $this->assertSame(['alimentacao', 'camiseta', 'termo'], array_keys($this->toDo($this->ana)), 'what staff tick is not hers to do');
        $this->assertSame([], $this->toDo($this->bia));
        $this->assertEquals($refused, $this->get($this->bia, self::ITEM . 'alimentacao'));
        $this->assertEquals($refused, $this->get($this->ana, self::ITEM . 'termo'), 'a document has no questions');
        $this->assertRefused(404, 'not_found', $this->answer($this->bia, 'camiseta', ['tamanho' => 'M']));
    }

    /**
     * She answers what she eats, and asks to keep it. On her page the answer
     * comes back, but not her consent. HR reads only that she answered.
     */
    public function testAnsweringWhatSheEats(): void
    {
        $this->publicar();
        $before = $this->get($this->ana, self::ITEM . 'alimentacao')->body;
        $this->assertSame([[], false, false], [(array) $before['answers'], $before['item']['is_done'], $before['has_kept']]);
        $this->assertRefused(422, 'invalid_fields', $this->answer($this->ana, 'alimentacao', ['restricao' => ['valor' => ['vegana'], 'consentimento' => false]]));
        $sent = $this->answer($this->ana, 'alimentacao', ['restricao' => ['valor' => ['vegana'], 'consentimento' => true]], keep: $before['may_keep']);
        $this->assertSame(200, $sent->status, (string) json_encode($sent->body));
        $this->assertTrue($this->toDo($this->ana)['alimentacao']['is_done']);
        $after = $this->get($this->ana, self::ITEM . 'alimentacao')->body;
        $this->assertSame([['restricao' => ['vegana']], null], [(array) $after['answers'], $after['filled_from']], 'she sent them here, so there is nothing to say about where they come from');
        $this->assertSame($before['may_keep'], $after['has_kept']);

        $this->assertTrue($this->ofAna()['Restrições alimentares']['is_done']);
        foreach (["round/items?round={$this->rodada}", "round/items/person?round={$this->rodada}&person={$this->person}"] as $address) {
            $read = $this->get($this->rh, "manage/volunteers/$address&prog=ZZEXEMPLO");
            $this->assertSame(200, $read->status);
            $this->assertStringNotContainsStringIgnoringCase('vegan', (string) json_encode($read->body));
        }
    }

    /**
     * Ana said that she is vegan when she signed up. Once she has a place, the
     * page comes filled in, says where that comes from, and she confirms it.
     * She counts in the totals from the start, marked as not confirmed. The
     * totals never have a name in them.
     *
     * What they eat is only for who has the role for it (KitchenTest has the
     * whole table). So HR reads twice here: first without it, then with it.
     */
    public function testWhatSheSaidWhenSigningUpCountsForTheKitchen(): void
    {
        // The sign-up asks the same questions as the item, with the same codes.
        $example = self::exemplo('inscricao.json');
        $forms = array_column($example['formularios'], null, 'codigo');
        $forms['inscricao']['secoes'][] = $forms['alimentacao']['secoes'][0];
        $this->carregar(['formularios' => array_values($forms)] + $example);
        $diet = ['restricao' => ['valor' => ['vegana'], 'consentimento' => true]];
        $this->assertSame(200, $this->sendForm($this->ana, 'signup?event=' . self::EVENT, self::respostas() + $diet)->status);
        $this->publicar();
        $item = $this->ofAna()['Restrições alimentares']['id'];
        $totals = fn(int $item): Answer => $this->get($this->rh, "manage/volunteers/round/items/totals?prog=ZZEXEMPLO&round={$this->rodada}&item=$item");
        $people = static fn(Answer $read): array => [$read->body['answered'], $read->body['unconfirmed'], $read->body['silent']];

        $page = $this->get($this->ana, self::ITEM . 'alimentacao')->body;
        $this->assertSame([['restricao' => ['vegana']], 'signup', false], [(array) $page['answers'], $page['filled_from'], $page['item']['is_done']]);
        // Without the role: one person is missing, and that is all.
        $this->assertSame([[0, null, 1], null], [$people($totals($item)), $totals($item)->body['questions']]);

        $this->rh = $this->with('volunteer_sensitive_reader', name: 'rh');
        $before = $totals($item);
        $this->assertSame([200, [0, 1, 0]], [$before->status, $people($before)]);
        // One vegan person would be easy to find, so the answer itself is not said.
        $this->assertSame([[1, [['kind' => 'few', 'label' => 'outros', 'people' => 1]]]], array_map(static fn(array $q): array => [$q['unconfirmed'], $q['answers']], $before->body['questions']));

        $this->assertSame(200, $this->answer($this->ana, 'alimentacao', $diet)->status);
        $after = $totals($item);
        $this->assertSame([[1, 0, 0], 0], [$people($after), $after->body['questions'][0]['unconfirmed']]);
        $this->assertStringNotContainsStringIgnoringCase('Ana', (string) json_encode($after->body['questions']));
        $this->assertStringNotContainsStringIgnoringCase('vegan', (string) json_encode($after->body));

        // Shirts are no secret: each size is there. Ana is the only one with a place.
        $shirt = $this->ofAna()['Camiseta e hotel']['id'];
        $this->assertSame([[0, 0, 1], []], [$people($totals($shirt)), $totals($shirt)->body['questions']]);
        $this->assertSame(200, $this->answer($this->ana, 'camiseta', ['tamanho' => 'M'])->status);
        $sizes = array_column($totals($shirt)->body['questions'], 'answers', 'code')['tamanho'];
        $this->assertSame([['option', 1]], array_map(static fn(array $a): array => [$a['kind'], $a['people']], $sizes));

        // A document has nothing to add up, and an item of somewhere else is not read by its number.
        $this->assertRefused(404, 'not_found', $totals($this->ofAna()['Termo de voluntariado']['id']));
        $this->assertRefused(404, 'not_found', $totals(999999));
    }

    /** The questions changed while she had them open: she is told, and nothing is saved. And what is missing is said. */
    public function testWhatIsNotSaved(): void
    {
        $this->publicar();
        $body = ['version_id' => 999999, 'answers' => (object) ['tamanho' => 'M'], 'keep' => false];
        $this->assertRefused(409, 'not_possible_now', $this->post($this->ana, self::ITEM . 'camiseta', $body));
        $this->assertRefused(422, 'invalid_fields', $this->post($this->ana, self::ITEM . 'camiseta', ['keep' => null] + $body));
        $this->assertArrayHasKey('tamanho', $this->answer($this->ana, 'camiseta', [])->body['fields']);
        $this->assertFalse($this->toDo($this->ana)['camiseta']['is_done']);
    }

    // ---- HR ----------------------------------------------------------------

    /** Somebody hands Ana her shirt while a colleague still has the old list open. Then it turns out to be a mistake. */
    public function testTheShirtIsHandedOver(): void
    {
        $this->publicar();
        $old = $this->ofAna()['Camiseta entregue']['mark'];
        $this->assertContains('Camiseta entregue', $this->missing()['Ana Teste']);
        $done = $this->change('mark', 'Camiseta entregue', ['done' => true]);
        $this->assertSame(200, $done->status, (string) json_encode($done->body));
        $this->assertNotContains('Camiseta entregue', $this->missing()['Ana Teste']);
        $this->assertRefused(409, 'out_of_date', $this->change('mark', 'Camiseta entregue', ['done' => true], $this->hr('rh2'), $old));
        $this->assertSame(200, $this->change('mark', 'Camiseta entregue', ['done' => false])->status);
        $this->assertFalse($this->ofAna()['Camiseta entregue']['is_done']);
        // Only she confirms and answers. HR ticks neither for her.
        $this->assertRefused(403, 'forbidden', $this->change('mark', 'Restrições alimentares', ['done' => true]));
    }

    /** It goes out to be signed, she finds the link on her page, and it comes back. */
    public function testTheDocument(): void
    {
        $this->publicar();
        $sent = ['state' => 'enviado', 'received_on' => null, 'address' => 'https://assinaturas.invalid/abc'];
        $this->assertSame('pendente', $this->toDo($this->ana)['termo']['document']['state']);
        $this->assertRefused(422, 'invalid_fields', $this->change('document', 'Termo de voluntariado', ['address' => 'javascript:alert(1)'] + $sent));
        $this->assertSame(200, $this->change('document', 'Termo de voluntariado', $sent)->status);
        $read = $this->toDo($this->ana)['termo'];
        $this->assertSame([false, 'enviado', $sent['address'], 'Termo de voluntariado'], [$read['is_done'], $read['document']['state'], $read['document']['address'], $read['document']['text']['title']]);

        $this->assertRefused(422, 'invalid_fields', $this->change('document', 'Termo de voluntariado', ['state' => 'assinado', 'received_on' => null, 'address' => null]));
        $today = substr((string) $this->clock->now()->format('Y-m-d H:i:s'), 0, 10);
        $this->assertSame(200, $this->change('document', 'Termo de voluntariado', ['state' => 'assinado', 'received_on' => $today, 'address' => null])->status);
        $this->assertSame([true, ['state' => 'assinado', 'address' => $sent['address'], 'received_on' => $today]], [$this->ofAna()['Termo de voluntariado']['is_done'], $this->ofAna()['Termo de voluntariado']['document']]);
    }

    /** The deadline of the shirt's questions passed, and she can still answer. HR gives her until another day. */
    public function testAnotherDeadline(): void
    {
        $this->publicar();
        $this->clock->moveTo('2099-02-25 10:00:00');
        $this->assertTrue($this->toDo($this->ana)['camiseta']['is_late']);
        $this->assertContains('Camiseta e hotel', $this->missing(['late' => 'sim'])['Ana Teste']);
        $this->assertSame(['Ana Teste' => ['Camiseta e hotel']], $this->missing(['item' => (string) $this->ofAna()['Camiseta e hotel']['id']]));

        $this->assertRefused(422, 'not_possible_now', $this->change('deadline', 'Camiseta e hotel', ['deadline' => '2099-02-24']));
        $this->assertRefused(422, 'invalid_fields', $this->change('deadline', 'Camiseta e hotel', ['deadline' => 'amanhã']));
        $this->assertSame(200, $this->change('deadline', 'Camiseta e hotel', ['deadline' => '2099-02-28'])->status);
        $now = $this->toDo($this->ana)['camiseta'];
        $this->assertFalse($now['is_late']);
        $this->assertStringStartsWith('2099-02-28T23:59:59', $now['deadline']);
        $this->assertSame(200, $this->answer($this->ana, 'camiseta', ['tamanho' => 'M'])->status);
        $this->assertSame(200, $this->change('deadline', 'Camiseta e hotel', ['deadline' => null])->status);
        $this->assertStringStartsWith('2099-02-20', $this->ofAna()['Camiseta e hotel']['deadline']);
    }

    /** She gives up her place while HR has the list open. Nothing is asked of her any more, and nothing is written down. */
    public function testSheLeavesMeanwhile(): void
    {
        $this->publicar();
        $shirt = $this->ofAna()['Camiseta entregue'];
        $this->assertSame(200, $this->post($this->ana, 'signup/withdraw?event=' . self::EVENT, ['part' => 'presencial'])->status);
        $this->assertSame([[], [], []], [$this->ofAna(), $this->toDo($this->ana), $this->missing()]);
        $body = ['round' => $this->rodada, 'person' => $this->person, 'item' => $shirt['id'], 'seen' => $shirt['mark'], 'done' => true];
        $this->assertRefused(409, 'out_of_date', $this->manage($this->rh, 'round/items/mark', $body));
        $this->assertRefused(403, 'forbidden', $this->manage($this->rh, 'round/items/mark', ['person' => 999999999] + $body));
    }
}
