<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Voluntario\Historico;
use PHPUnit\Framework\Attributes\Group;

/**
 * What HR's pages Mapa, Dia, Pessoas and Seleção read (BAJAAPP-176), and the
 * card that opens when a name is touched.
 *
 *     round/allocation/map       who is where, or where the selection would put them
 *     round/selection/overview   the newest run, in numbers
 *     round/person               one person in a card
 *
 * They only read. The numbers of the overview are tested in PanoramaTest, and
 * the counting of each cell in ContagemTest. Here: what reaches the page, and
 * above all what never does.
 */
#[Group('voluntarios')]
final class MapTest extends AllocationApiTestCase
{
    /** One of the three, as the page asks for it. */
    private function read(string $what, string $more = '', ?Caller $who = null, string $program = self::PROGRAM): Answer
    {
        return $this->get($who ?? $this->rh, "manage/volunteers/round/$what?prog=$program&round={$this->rodada}$more");
    }

    /** The same, and it must work. @return array<string, mixed> */
    private function page(string $what, string $more = '', ?Caller $who = null): array
    {
        $answer = $this->read($what, $more, $who);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /** The card of somebody, by their first name. @return array<string, mixed> */
    private function summary(string $name): array
    {
        return $this->page('person', "&person={$this->people[$name]}");
    }

    /** These people signed up and were approved. Nobody was selected yet. @param string[] $names */
    private function waitingForTheSelection(array $names, int $limit = 20): void
    {
        $user = $this->rh->user;
        foreach ($names as $name) {
            $this->callers[$name] = $this->signedUp("$name Teste");
            $registration = $this->registrationOf($this->callers[$name]);
            $this->s->analiseCadastros->aprovar($registration, $this->rank('assessor'), $user, semCpf: true);
            $this->people[$name] = $this->candidatura($this->personOf($registration));
        }
        $this->s->ajustes->mudarHoras($this->rodada, '13:00', '18:00', $user);
        $this->s->ajustes->mudarLimite($this->rodada, $limit, $user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => []], $user), $user);
    }

    // ---- The map -----------------------------------------------------------

    /**
     * Before the selection runs for the first time there is nothing to draw,
     * and the page says so. Then it runs, and would put Ana in Projeto on
     * Friday. The page shows that, and says it is only a proposal, from when
     * and by whom. Once the result is out, the same address gives who really
     * is where. Nobody has to choose between the two.
     */
    public function testTheProposalAndThenTheAllocation(): void
    {
        $this->waitingForTheSelection(['Ana']);
        $line = $this->line('projeto', self::FRI);
        $before = $this->page('allocation/map');
        $this->assertSame(['none', null, []], [$before['source'], $before['proposal'], $before['board']['people']]);

        $run = $this->s->selecoes->rodar($this->rodada, $this->rh->user);
        $proposal = $this->page('allocation/map');
        $this->assertSame(['proposal', $this->rh->user->getUsername(), false], [$proposal['source'], $proposal['proposal']['by'], $proposal['proposal']['is_approved']]);
        $this->assertStringStartsWith('2099-01-10T', $proposal['proposal']['at']);
        $this->assertSame([[$line, [$this->people['Ana']]]], self::placed($proposal));
        $this->assertNull($proposal['board']['published_at'], 'the page knows by this that nobody may be moved');

        $this->s->selecoes->aprovar($run, $this->rh->user, $this->s->selecoes->ler($run, $this->rh->user)['impressao']);
        $this->assertTrue($this->page('allocation/map')['proposal']['is_approved']);
        $this->publicar();
        $after = $this->page('allocation/map');
        $this->assertSame(['allocation', null], [$after['source'], $after['proposal']]);
        $this->assertSame([[$line, [$this->people['Ana']]]], self::placed($after));
    }

    /** Each line with somebody on it, and who. @return list<array{0: int, 1: int[]}> */
    private static function placed(array $map): array
    {
        $lines = array_filter($map['board']['lines'], static fn(array $l): bool => $l['placed'] !== []);
        return array_values(array_map(static fn(array $l): array => [$l['id'], array_column($l['placed'], 'person')], $lines));
    }

    /**
     * ONE COUNT FOR EVERYBODY. Projeto asks for two people on Wednesday. Ana is
     * there, and Bia was put there by hand, on an extra place. Two of two: the
     * extra person fills the empty place, and nothing is missing. With Caio it
     * is three of two, which is one too many.
     */
    public function testAnExtraPersonFillsAnEmptyPlace(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $line = $this->line('projeto', self::WED, 2);
        $this->put('Ana', $line);
        $extra = ['kind' => 'activity', 'activity' => $this->activity('projeto'), 'day' => self::WED];
        $cell = function (): array {
            $cells = array_filter($this->page('allocation/map')['board']['cells'], fn(array $c): bool => [$c['day'], $c['activity']] === [self::WED, $this->activity('projeto')]);
            $this->assertCount(1, $cells);
            $cell = array_values($cells)[0];
            return [$cell['people'], $cell['asked'], $cell['missing'], $cell['text']];
        };
        $this->assertSame([1, 2, []], array_slice($cell(), 0, 3));
        foreach ([['Bia', [2, 2, [], '2 de 2']], ['Caio', [3, 2, [], '3 de 2']]] as [$name, $expected]) {
            $saved = $this->save(['kind' => 'place', 'person' => $this->people[$name], 'to' => $extra], ['reason' => 'Combinado com a equipe']);
            $this->assertSame([200, true], [$saved->status, $saved->body['saved'] ?? null], (string) json_encode($saved->body, JSON_UNESCAPED_UNICODE));
            $this->assertSame($expected, $cell());
        }
    }

    /**
     * What each person asked for, the favourite first, to write "pediu
     * Projeto" on whoever is somewhere else. Both asked for Projeto and then
     * Final when they signed up. Bia's answer is then taken away: she is not in
     * the list, and the page writes nothing about her.
     */
    public function testWhatEachOneAskedFor(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null]);
        $this->banco->executar('DELETE FROM voluntario_preferencia WHERE candidatura_id = ?', [$this->people['Bia']]);
        $this->assertSame([['person' => $this->people['Ana'], 'activities' => [$this->activity('projeto'), $this->activity('final')]]], $this->page('allocation/map')['asked']);
    }

    /** The board inside the map is today's board, the same to the last letter. What already worked with it goes on working. */
    public function testItHasTheBoardOfToday(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => [self::THU]]);
        $this->put('Ana', $this->line('projeto', self::WED, 2));
        $this->assertSame($this->board(), $this->page('allocation/map')['board']);
    }

    // ---- The selection, in numbers -----------------------------------------

    /**
     * Friday has one place, and Ana and Bia want it. One is selected and the
     * other waits. The page gets when it ran and who ran it, the day, the
     * area, and why the other one waits. Before it ran, it gets null.
     */
    public function testTheOverview(): void
    {
        $this->waitingForTheSelection(['Ana', 'Bia']);
        $this->line('projeto', self::FRI);
        $this->assertNull($this->page('selection/overview')['run']);

        $id = $this->s->selecoes->rodar($this->rodada, $this->rh->user);
        $run = $this->page('selection/overview')['run'];
        $this->assertSame([$id, $this->rh->user->getUsername(), false, 20, 1, 0, null], [$run['id'], $run['by'], $run['is_approved'], $run['limit'], $run['asked'], $run['missing'], $run['before']]);
        $this->assertSame([1, 1], [$run['counts']['selecionado'], $run['counts']['lista_de_espera']]);
        $this->assertSame(['day' => self::FRI, 'could_come' => 2, 'placed' => 1, 'default' => 0, 'asked' => 1, 'missing' => 0], array_column($run['days'], null, 'day')[self::FRI]);
        $this->assertSame(['id' => $this->activity('projeto'), 'name' => 'Projeto', 'order' => 1, 'asked_for_it' => 2, 'first_choice' => 2, 'needs' => 1, 'day' => self::FRI], $run['areas'][0]);
        $this->assertSame([['result' => 'lista_de_espera', 'reason' => 'ocupados', 'people' => 1]], $run['reasons']);
    }

    // ---- The card of a person ----------------------------------------------

    /**
     * Ana comes on Wednesday, Thursday and Saturday, and works on Wednesday.
     * Her card has enough to choose her for a place: who she is, where she is,
     * the days on which she is free, and what she asked for. Friday is in
     * neither list, and so the page says that she cannot come.
     */
    public function testTheCard(): void
    {
        $this->withPlace(['Ana' => [self::WED, self::THU, self::SAT]]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $registration = $this->registrationOf($this->callers['Ana']);

        $card = $this->summary('Ana');
        $this->assertSame([$this->people['Ana'], 'Ana Teste', 'allocation', $registration], [$card['id'], $card['name'], $card['source'], $card['registration']]);
        $this->assertSame([self::WED, self::THU, self::FRI, self::SAT], $card['days']);
        $this->assertSame([['day' => self::WED, 'from' => '08:00', 'to' => '18:00', 'activities' => ['Projeto'], 'is_default' => false]], $card['places']);
        $this->assertSame([self::THU, self::SAT], array_column($card['free'], 'day'));
        $this->assertSame(['Projeto', 'Final'], array_column($card['asked'], 'name'));
        $this->assertSame([['level' => 'graduacao', 'course' => null, 'school' => 'Universidade Exemplo', 'year' => 2090, 'finished' => true]], $card['education']);
        $this->assertSame(['(11) 91111-1111', true], [$card['contact']['phone'], str_contains((string) $card['contact']['email'], '@')]);
        $this->assertNull($card['works_in'], 'she did not say where she works, and the page writes nothing');
    }

    /** Before the result, the card shows the place the selection would give, and says that it is a proposal. */
    public function testTheCardBeforeTheResult(): void
    {
        $this->waitingForTheSelection(['Ana']);
        $this->line('projeto', self::FRI);
        $this->assertSame(['none', []], [$this->summary('Ana')['source'], $this->summary('Ana')['places']]);
        $this->s->selecoes->rodar($this->rodada, $this->rh->user);
        $this->assertSame(['proposal', [self::FRI]], [$this->summary('Ana')['source'], array_column($this->summary('Ana')['places'], 'day')]);
    }

    /**
     * "Onde já trabalhou". In 2098 Ana worked at Projeto and at Final of one
     * event, which is one line with two activities. She was expected at
     * Segurança too and did not come: nobody should choose her because of it.
     */
    public function testWhereSheWorked(): void
    {
        $this->withPlace(['Ana' => null]);
        $person = $this->personOf($this->registrationOf($this->callers['Ana']));
        foreach ([['projeto', 'presente'], ['final', null], ['seguranca', 'ausente']] as [$activity, $result]) {
            $catalogue = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = ?", [$activity]);
            $this->s->historico->registrar($person, ['atividade_catalogo_id' => $catalogue, 'certeza' => Historico::CONFIRMADO, 'evento_texto' => 'Etapa Inventada', 'ano' => 2098, 'resultado' => $result], null);
        }
        [$worked] = $this->summary('Ana')['worked'];
        sort($worked['activities']);
        $this->assertSame(['event' => 'Etapa Inventada', 'year' => 2098, 'activities' => ['Final', 'Projeto']], array_merge(['event' => '', 'year' => 0, 'activities' => []], $worked));
    }

    /** Somebody of another event is refused like somebody who does not exist, so that trying numbers tells nothing. */
    public function testSomebodyWhoIsNotInTheRound(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->assertRefused(403, 'forbidden', $this->read('person', '&person=999999999'));
        $this->banco->executar('UPDATE voluntario_candidatura SET rodada_id = (SELECT MIN(rodada_id) FROM voluntario_rodada WHERE rodada_id <> ?) WHERE candidatura_id = ?', [$this->rodada, $this->people['Ana']]);
        $this->assertRefused(403, 'forbidden', $this->read('person', "&person={$this->people['Ana']}"));
    }

    // ---- What never reaches the page ---------------------------------------

    /**
     * THE MOST IMPORTANT TEST HERE. Ana has everything that is private: a CPF,
     * an allergy, a tie with a team, a note on her standing, a request from a
     * boss, and the reason HR wrote when placing her. Each one is easy to
     * recognise. None is in the three answers, whoever asks: HR reads them on
     * the pages made for it, and never by touching a name.
     *
     * First we look for each secret in the database. A secret that was never
     * there would prove nothing.
     */
    public function testPrivateThingsAreNeverThere(): void
    {
        $this->withPlace(['Ana' => null]);
        $person = $this->personOf($this->registrationOf($this->callers['Ana']));
        $cpf = self::cpf('123123123');
        $user = $this->rh->user;
        $this->assertSame(200, $this->saveCard($this->callers['Ana'], 'identity', ['cpf' => $cpf, 'has_no_cpf' => false])->status);
        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $this->people['Ana'], $this->s->itens->formulario($item, $this->people['Ana'])['versao_id'], [
            'restricao' => ['valor' => ['vegana', 'outra'], 'consentimento' => true], 'restricao-outra' => ['valor' => 'SEGREDO-DA-COMIDA', 'consentimento' => true],
        ]);
        $this->s->relacoes->declarar($person, self::PROGRAM, true, 'SEGREDO-DA-EQUIPE');
        $this->s->ficha->mudarSituacao($person, self::PROGRAM, 'observacao', '2099-01-05', 'SEGREDO-DA-SITUACAO', $user?->getUserId());
        $this->s->pedidosChefe->registrar($this->rodada, $person, 'SEGREDO-QUEM-PEDIU', 'SEGREDO-DO-PEDIDO', $user);
        $saved = $this->save($this->placing('Ana', $this->line('projeto', self::WED)), ['confirmed' => true, 'reason' => 'SEGREDO-DO-LUGAR']);
        $this->assertTrue($saved->body['saved'] ?? null, (string) json_encode($saved->body, JSON_UNESCAPED_UNICODE));

        $this->assertSame([1, 1, 1, 1], [
            $this->quantas('pessoa_relacao_equipe', "texto = 'SEGREDO-DA-EQUIPE'"), $this->quantas('voluntario_pedido_chefe', "motivo = 'SEGREDO-DO-PEDIDO'"),
            $this->quantas('voluntario_alocacao', "motivo LIKE '%SEGREDO-DO-LUGAR%'"), $this->quantas('voluntario_resposta_sigilosa') > 0 ? 1 : 0,
        ], 'the secrets are in the database');

        foreach ([$this->rh, $this->with('volunteer_reader'), $this->with('volunteer_manager')] as $who) {
            $all = '';
            foreach (['allocation/map' => '', 'selection/overview' => '', 'person' => "&person={$this->people['Ana']}"] as $what => $more) {
                $all .= json_encode($this->page($what, $more, $who), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $this->assertStringContainsString('Ana Teste', $all, 'the search does look at her');
            foreach (['SEGREDO', $cpf, substr($cpf, 0, 9), 'vegana', 'observacao'] as $secret) {
                $this->assertStringNotContainsStringIgnoringCase($secret, $all);
            }
        }
    }

    /**
     * Who works for another program gets none of the three, in their own
     * program's address or in this one's. And a volunteer, who has no role,
     * does not get even their own card: it has its own pages.
     */
    public function testWhoIsRefused(): void
    {
        $this->withPlace(['Ana' => null]);
        $elsewhere = $this->with('volunteer_hr', 'AERO', 'rh-aero');
        foreach (['allocation/map' => '', 'selection/overview' => '', 'person' => "&person={$this->people['Ana']}"] as $what => $more) {
            $this->assertRefused(403, 'forbidden', $this->read($what, $more, $elsewhere));
            $this->assertRefused(403, 'forbidden', $this->read($what, $more, $elsewhere, 'AERO'));
            $this->assertRefused(403, 'forbidden', $this->read($what, $more, $this->callers['Ana']));
        }
    }

    // ---- An event of real size ---------------------------------------------

    /**
     * 300 PEOPLE COST AS MANY QUESTIONS TO THE DATABASE AS 30. The pages must
     * stay fast on the day of the event, and one question for each person is
     * the usual way to lose that, without anybody noticing in a small test. So
     * we count the questions, and not the seconds, which change with the
     * machine.
     *
     * The same two pages are counted before the result, with a proposal, and
     * the map again after it.
     */
    public function testThreeHundredPeopleAskTheDatabaseNoMoreThanThirty(): void
    {
        $this->waitingForTheSelection([], 400);
        foreach ([self::WED, self::THU, self::FRI, self::SAT] as $day) {
            $this->line('projeto', $day, 200);
            $this->line('final', $day, 100);
        }
        $asked = [];
        $people = $this->crowd(1, 'inscrito');
        $this->s->selecoes->rodar($this->rodada, $this->rh->user); // So that each run below has one before it, and people who came in since.
        foreach ([30, 300] as $size) {
            $people = [...$people, ...$this->crowd($size - count($people), 'inscrito')];
            $run = $this->s->selecoes->rodar($this->rodada, $this->rh->user);
            $asked['proposal'][] = $this->questions(fn() => $this->assertCount($size, $this->page('allocation/map')['board']['people']));
            $asked['overview'][] = $this->questions(fn() => $this->assertSame($size, $this->page('selection/overview')['run']['counts']['selecionado']));
            $asked['card'][] = $this->questions(fn() => $this->page('person', "&person={$people[0]}"));
        }
        $this->s->selecoes->aprovar($run, $this->rh->user, $this->s->selecoes->ler($run, $this->rh->user)['impressao']);
        $this->publicar();
        $asked['allocation'][] = $this->questions(fn() => $this->assertCount(300, $this->page('allocation/map')['board']['people']));
        $this->banco->executar('DELETE FROM voluntario_candidatura WHERE candidatura_id IN (' . implode(',', array_slice($people, 30)) . ')');
        $asked['allocation'][] = $this->questions(fn() => $this->assertCount(30, $this->page('allocation/map')['board']['people']));

        foreach ($asked as $page => [$one, $other]) {
            $this->assertSame($one, $other, $page);
        }
    }

    /** How many questions the database was asked while this ran. */
    private function questions(\Closure $do): int
    {
        $count = fn(): int => (int) $this->banco->linha("SHOW SESSION STATUS LIKE 'Questions'")['Value'];
        $before = $count();
        $do();
        return $count() - $before - 1; // Counting is a question too.
    }
}
