<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * The page where HR runs the selection, decides, approves and publishes.
 *
 * Who gets a place is tested in MotorTest and SelecoesTest. Here: what the page
 * gets, and that nobody changes, approves or publishes something other than
 * what they have on the screen.
 *
 * A "mark" is a short text that is another one as soon as the thing it belongs
 * to is another one. The page gets it, and sends it back with every change.
 */
#[Group('voluntarios')]
final class SelectionTest extends HrApiTestCase
{
    private const RULE = ['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não participa.'];

    private Caller $rh;
    /** @var array<string, int> first name => their candidacy */
    private array $people = [];

    /** One place in Projeto on Friday, and two approved people who want it: Ana and Bia. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->hr();
        $this->approved('Ana Teste');
        $this->approved('Bia Teste');
        $user = $this->rh->user;
        $this->s->ajustes->mudarHoras($this->rodada, '14:00', '17:00', $user);
        $this->s->ajustes->mudarLimite($this->rodada, 10, $user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => [self::RULE]], $user), $user);
        $this->demand('projeto');
    }

    private function approved(string $name): void
    {
        $caller = $this->signedUp($name);
        $registration = $this->registrationOf($caller);
        $this->s->analiseCadastros->aprovar($registration, $this->rank('assessor'), $this->rh->user, semCpf: true);
        $this->people[explode(' ', $name)[0]] = $this->candidatura($this->personOf($registration));
    }

    private function demand(string $activity): int
    {
        $id = (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, $activity]);
        return $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$id], 'dia' => '2099-03-20', 'quantidade' => 1], $this->rh->user);
    }

    /** Many approved people who can come every day, written straight into the tables: signing each one up would take minutes. */
    private function crowd(int $size): void
    {
        $now = date('Y-m-d H:i:s', strtotime('2099-01-10 10:00:00'));
        $campaign = (int) $this->banco->valor('SELECT campanha_id FROM voluntario_rodada WHERE rodada_id = ?', [$this->rodada]);
        $rank = $this->rank('assessor');
        $this->banco->transacao(function () use ($size, $now, $campaign, $rank): void {
            for ($i = 1; $i <= $size; $i++) {
                $person = $this->s->pessoas->criar(['nome' => "Multidao $i"], 'manual');
                $this->banco->inserir('pessoa_email', ['pessoa_id' => $person, 'email' => "multidao$i@exemplo.invalid", 'principal' => 1, 'criado_em' => $now]);
                $this->banco->inserir('pessoa_cargo', ['pessoa_id' => $person, 'cargo_id' => $rank, 'inicio' => '2099-01-01', 'motivo' => 'Teste', 'criado_em' => $now]);
                $this->banco->inserir('pessoa_formacao', ['pessoa_id' => $person, 'nivel' => 'graduacao', 'ano_conclusao' => 2090, 'concluida' => 1]);
                $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $person, 'programa_id' => 'ZZEXEMPLO', 'estado' => 'aprovado', 'origem' => 'pessoa', 'enviado_em' => $now, 'criado_em' => $now]);
                $signup = $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $campaign, 'pessoa_id' => $person, 'estado' => 'enviada', 'origem' => 'pessoa', 'enviada_em' => $now, 'criado_em' => $now]);
                $candidacy = $this->banco->inserir('voluntario_candidatura', ['inscricao_id' => $signup, 'rodada_id' => $this->rodada, 'estado' => 'inscrito', 'criado_em' => $now]);
                $this->banco->inserir('voluntario_disponibilidade', ['candidatura_id' => $candidacy, 'inicio' => '2099-03-18 00:00:00', 'fim' => '2099-03-22 00:00:00']);
            }
        });
    }

    // ---- What the page does ------------------------------------------------

    /** @return array<string, mixed> */
    private function page(): array
    {
        return $this->get($this->rh, "manage/volunteers/round/selection?prog=ZZEXEMPLO&round={$this->rodada}")->body;
    }

    private function press(string $what, array $body, ?Caller $who = null): Answer
    {
        return $this->manage($who ?? $this->rh, "round/$what", ['round' => $this->rodada] + $body);
    }

    /** Runs it, as the page does the first time. @return array<string, mixed> the run */
    private function runIt(): array
    {
        $answer = $this->press('selection/run', ['seen' => $this->page()['selection']['id'] ?? null]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body['selection'];
    }

    /** @return array<string, array<string, mixed>> first name => what the list says about them */
    private function listPeople(int $run, array $filters = []): array
    {
        $answer = $this->press('selection/people', ['selection' => $run, 'filters' => (object) $filters, 'page' => 1]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $names = array_map(static fn(array $p): string => explode(' ', $p['name'])[0], $answer->body['items']);
        return array_combine($names, $answer->body['items']);
    }

    /** @param array<string, mixed>[] $people items of the list */
    private function decide(int $run, array $people, string $decision, array $more = [], ?Caller $who = null): Answer
    {
        return $this->press('selection/decide', ['selection' => $run, 'people' => $this->asSeen($people), 'decision' => $decision, 'reason' => 'Combinado com a equipe'] + $more, $who);
    }

    private function asSeen(array $people): array
    {
        return array_map(static fn(array $p): array => ['id' => $p['id'], 'mark' => $p['mark']], array_values($people));
    }

    /** @param array<string, array<string, mixed>> $list @return array{0: string, 1: string} first names: who got the place, who did not */
    private static function byResult(array $list): array
    {
        $results = array_column(array_map(static fn(string $n, array $p): array => [$p['result'], $n], array_keys($list), $list), 1, 0);
        return [$results['selecionado'], $results['lista_de_espera']];
    }

    // ---- Tests -------------------------------------------------------------

    /** A header of the table was clicked: the server sorts, because the page has only some of the people. */
    public function testTheListSortedByAColumn(): void
    {
        $run = $this->runIt()['id'];
        $sorted = fn(string $sort): Answer => $this->press('selection/people', ['selection' => $run, 'sort' => $sort]);
        $names = array_column($sorted('name')->body['items'], 'name');
        $this->assertGreaterThan(1, count($names));
        $this->assertSame(array_reverse($names), array_column($sorted('-name')->body['items'], 'name'));
        $this->assertSame('lista_de_espera', $sorted('-result')->body['items'][0]['result']);
        $this->assertSame('selecionado', $sorted('place')->body['items'][0]['result'], 'who has no place is at the end');
        $this->assertSame(422, $sorted('reason')->status, 'only by what the table has');
    }

    /** Somebody clicks twice, or a colleague ran it a second before: one run, and the second hears why. */
    public function testRunningTwiceRunsOnce(): void
    {
        $this->assertSame([null, []], [$this->page()['selection'], $this->page()['missing']]);
        $run = $this->runIt();
        $this->assertSame(['selecionado' => 1, 'lista_de_espera' => 1, 'nao_elegivel' => 0, 'decidir' => 0], $run['counts']);
        $this->assertSame([10, [], [], false], [$run['limit'], $run['gaps'], $run['out_of_date'], $run['approved_by_me']]);
        $this->assertSame([['2099-03-20'], ['Projeto']], [$run['days'], array_column($run['activities'], 'name')]);
        $this->assertCount(1, $this->listPeople($run['id'], ['activity' => (string) $run['activities'][0]['id'], 'day' => '2099-03-20']));
        $this->assertSame([['number' => 1, 'text' => self::RULE['texto_publico']]], $run['eligibility']);
        $this->assertRefused(409, 'out_of_date', $this->press('selection/run', ['seen' => null]));
        $this->assertSame($run['id'], $this->page()['selection']['id']);
        $again = $this->runIt();
        $this->assertNotSame($run['id'], $again['id']);
        // A list still open on the run before says so, instead of showing old results.
        $this->assertRefused(409, 'out_of_date', $this->press('selection/people', ['selection' => $run['id'], 'filters' => (object) [], 'page' => 1]));
    }

    /**
     * Two places in different activities, and room for only one person. The
     * limit leaves the second place empty although somebody waiting fits it, so
     * the page names them. With room for both, and a default activity, whoever
     * finds no specific place goes there, and that is not demand.
     */
    public function testAPlaceTheLimitLeftEmptyAndTheDefaultActivity(): void
    {
        $other = $this->demand('final');
        $this->s->ajustes->mudarLimite($this->rodada, 1, $this->rh->user);
        $run = $this->runIt();
        [, $waiting] = self::byResult($this->listPeople($run['id']));
        $this->assertSame([[1, ["$waiting Teste"], [1]]], array_map(static fn(array $g): array => [$g['fit_total'], array_column($g['fit'], 'name'), array_column($g['fit'], 'position')], $run['gaps']));
        $this->assertSame([], $run['default_days']);

        $this->s->ajustes->mudarLimite($this->rodada, 10, $this->rh->user);
        $this->s->demandas->fechar($other, $this->rh->user);
        $final = (int) $this->banco->valor("SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = 'final'", [$this->rodada]);
        $this->s->lugaresPadrao->definir($this->rodada, '2099-03-20', $final, 5, $this->rh->user);
        $run = $this->runIt();
        $this->assertSame([[], 2, 1], [$run['gaps'], $run['counts']['selecionado'], $run['default_days'][0]['people']]);
        $places = array_merge(...array_column($this->listPeople($run['id']), 'places'));
        $this->assertEqualsCanonicalizing([[['Projeto'], false], [[$run['default_days'][0]['activity']], true]], array_map(static fn(array $p): array => [$p['activities'], $p['is_default']], $places));
    }

    /**
     * Whoever has the place is moved to the waitlist by hand. The other one gets
     * the place, although nobody decided about them: "changed" tells the page.
     * Taking the decision back undoes both.
     */
    public function testADecisionAlsoChangesOthers(): void
    {
        $run = $this->runIt()['id'];
        $list = $this->listPeople($run);
        [$in, $out] = self::byResult($list);
        $this->assertSame([['line' => $list[$in]['places'][0]['line'], 'day' => '2099-03-20', 'activities' => ['Projeto'], 'is_default' => false]], $list[$in]['places']);

        $answer = $this->decide($run, [$list[$in]], 'espera');
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $changed = array_column($answer->body['changed'], null, 'id');
        $this->assertSame(['selecionado', 'lista_de_espera'], [$changed[$list[$in]['id']]['from'], $changed[$list[$in]['id']]['to']]);
        $this->assertSame(['lista_de_espera', 'selecionado'], [$changed[$list[$out]['id']]['from'], $changed[$list[$out]['id']]['to']]);
        // The page writes this in the rows of both. It is what the list would say, so the next decision about either is not refused.
        $told = array_column($answer->body['people'], null, 'id');
        foreach ($this->listPeople($run) as $person) {
            $now = $told[$person['id']];
            ksort($now);
            $listed = array_intersect_key($person, $now);
            ksort($listed);
            $this->assertSame($listed, $now);
        }

        $now = $this->listPeople($run, ['decided' => 'sim']);
        $this->assertSame([$in], array_keys($now));
        $this->assertSame(['espera', 'Combinado com a equipe', $this->rh->username], [$now[$in]['decision']['kind'], $now[$in]['decision']['reason'], $now[$in]['decision']['by']]);
        $this->assertSame(200, $this->press('selection/undo', ['selection' => $run, 'people' => $this->asSeen([$told[$list[$in]['id']]])])->status);
        $this->assertSame([$in, $out], self::byResult($this->listPeople($run)));
    }

    /** Two people of HR have the same list open. About the same person only the first counts; about different people both do. */
    public function testTwoPeopleDecidingAtOnce(): void
    {
        $colleague = $this->hr('rh2');
        $this->approved('Caio Teste');
        $run = $this->runIt()['id'];
        $list = $this->listPeople($run);
        [$ana, $bia, $caio] = [$list['Ana'], $list['Bia'], $list['Caio']];
        $this->assertSame(200, $this->decide($run, [$ana], 'selecionar')->status);
        $refused = $this->decide($run, [$ana], 'espera', who: $colleague);
        $this->assertRefused(409, 'out_of_date', $refused);
        $this->assertSame('selecionar', $this->listPeople($run)['Ana']['decision']['kind']);

        // One stale person stops the whole decision, also about the others.
        $fresh = $this->listPeople($run);
        $this->assertRefused(409, 'out_of_date', $this->decide($run, [$fresh['Bia'], $ana], 'espera', who: $colleague));
        $this->assertNull($this->listPeople($run)['Bia']['decision']);
        $waiting = array_filter([$bia, $caio], static fn(array $p): bool => $p['result'] === $fresh[explode(' ', $p['name'])[0]]['result']);
        $this->assertNotSame([], $waiting);
        $this->assertSame(200, $this->decide($run, $waiting, 'espera', who: $colleague)->status);
    }

    /** What HR must say to decide, and who may. */
    public function testWhatADecisionNeeds(): void
    {
        $run = $this->runIt()['id'];
        $list = $this->listPeople($run);
        $this->assertRefused(422, 'invalid_fields', $this->decide($run, [$list['Ana']], 'nao_elegivel'));
        $this->assertRefused(422, 'invalid_fields', $this->press('selection/decide', ['selection' => $run, 'people' => $this->asSeen([$list['Ana']]), 'decision' => 'espera', 'reason' => ' ']));
        $this->assertRefused(422, 'invalid_fields', $this->decide($run, [], 'espera'));
        $this->assertRefused(403, 'forbidden', $this->decide($run, [['id' => 999999999, 'mark' => 'x']], 'espera'));
        $this->assertSame(200, $this->decide($run, [$list['Ana']], 'nao_elegivel', ['rule' => 1])->status);
        $this->assertSame('nao_elegivel', $this->listPeople($run)['Ana']['result']);

        // Whoever only prepares runs it and reads everything, and decides nothing.
        $manager = $this->with('volunteer_manager');
        $page = $this->get($manager, "manage/volunteers/round/selection?prog=ZZEXEMPLO&round={$this->rodada}")->body;
        $this->assertFalse($page['may_decide']);
        $this->assertRefused(403, 'forbidden', $this->decide($run, [$list['Bia']], 'espera', who: $manager));
        $this->assertRefused(403, 'forbidden', $this->press('selection/approve', ['selection' => $run, 'mark' => $page['selection']['mark']], $manager));
        $this->assertSame(200, $this->press('selection/run', ['seen' => $run], $manager)->status);
    }

    /**
     * Two approvals are needed. A colleague changes the result between the first
     * person's reading and pressing: refused. Then the demand changes after both
     * approved, and the approval stops counting.
     */
    public function testApprovingOnlyWhatIsOnTheScreen(): void
    {
        $colleague = $this->hr('rh2');
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh->user);
        $read = $this->runIt();
        $list = $this->listPeople($read['id']);
        // Whoever has the place: a decision that changes no result would leave the mark as it was.
        $this->assertSame(200, $this->decide($read['id'], [$list[self::byResult($list)[0]]], 'espera', who: $colleague)->status);
        $this->assertRefused(409, 'out_of_date', $this->press('selection/approve', ['selection' => $read['id'], 'mark' => $read['mark']]));

        $approve = fn(Caller $who): Answer => $this->press('selection/approve', ['selection' => $read['id'], 'mark' => $this->page()['selection']['mark']], $who);
        $first = $approve($this->rh)->body['selection'];
        $this->assertSame(['proposta', true, 2], [$first['state'], $first['approved_by_me'], $first['approvals_needed']]);
        $this->assertRefused(409, 'not_possible_now', $approve($this->rh));
        $second = $approve($colleague)->body['selection'];
        $this->assertSame(['aprovada', [true, true]], [$second['state'], array_column($second['approvals'], 'counts')]);

        $this->demand('final');
        $later = $this->page()['selection'];
        $this->assertNotSame([], $later['out_of_date']);
        $this->assertSame([false, false], array_column($later['approvals'], 'counts'));
        $publication = $this->get($this->rh, "manage/volunteers/round/publication?prog=ZZEXEMPLO&round={$this->rodada}")->body;
        $this->assertNotNull($publication['blocked']);
        $this->assertRefused(409, 'not_possible_now', $this->press('publish', ['name' => $publication['name'], 'seen' => $publication['counts']]));
    }

    /** HR types the name of the round. Meanwhile somebody signs up: the counts on the screen are old, and nothing is published. */
    public function testPublishing(): void
    {
        $run = $this->runIt();
        $this->press('selection/approve', ['selection' => $run['id'], 'mark' => $run['mark']]);
        $read = fn(): array => $this->get($this->rh, "manage/volunteers/round/publication?prog=ZZEXEMPLO&round={$this->rodada}")->body;
        $before = $read();
        $this->assertSame(['selected' => 1, 'waitlist' => 1, 'not_eligible' => 0, 'refused' => 0, 'no_result' => 0], $before['counts']);
        $this->assertSame([null, null, true], [$before['published_at'], $before['blocked'], $before['may_publish']]);

        $this->assertRefused(422, 'invalid_fields', $this->press('publish', ['name' => 'Relatórios', 'seen' => $before['counts']]));
        $this->assertRefused(403, 'forbidden', $this->press('publish', ['name' => $before['name'], 'seen' => $before['counts']], $this->with('volunteer_manager')));
        $this->signedUp('Duda Teste');
        $this->assertRefused(409, 'out_of_date', $this->press('publish', ['name' => $before['name'], 'seen' => $before['counts']]));
        $this->assertNull($read()['published_at']);
        $this->assertSame(1, $read()['counts']['no_result']);

        // The e-mail asks people to confirm on their page. Without that item the page has no button.
        $this->banco->executar('UPDATE voluntario_item SET ativo = 0 WHERE rodada_id = ?', [$this->rodada]);
        $this->assertStringContainsString('item de confirmar presença', (string) $read()['blocked']);
        $this->assertRefused(409, 'not_possible_now', $this->press('publish', ['name' => $before['name'], 'seen' => $read()['counts']]));
        $this->banco->executar('UPDATE voluntario_item SET ativo = 1 WHERE rodada_id = ?', [$this->rodada]);
        $done = $this->press('publish', ['name' => mb_strtoupper($before['name']), 'seen' => $read()['counts']]);
        $this->assertSame(200, $done->status, (string) json_encode($done->body));
        $this->assertNotNull($done->body['published_at']);
        $this->assertSame([$this->rh->username, null], [$done->body['published_by'], $done->body['blocked']]);
        $this->assertRefused(409, 'not_possible_now', $this->press('publish', ['name' => $before['name'], 'seen' => $done->body['counts']]));
        // Published, it cannot run again.
        $this->assertRefused(409, 'not_possible_now', $this->press('selection/run', ['seen' => $run['id']]));
    }

    /**
     * An event of real size: 300 people and 160 places on each of two days. HR
     * waits a moment for each press, not a minute.
     *
     * The times are far above what it takes (each about a second), so that a
     * slow machine does not fail the test, and a query per person does.
     */
    public function testAnEventOfRealSize(): void
    {
        $user = $this->rh->user;
        $this->s->ajustes->mudarLimite($this->rodada, 160, $user);
        $project = (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, 'projeto']);
        $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$project], 'dia' => '2099-03-21', 'quantidade' => 160], $user);
        $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$project], 'dia' => '2099-03-20', 'quantidade' => 159], $user);
        $this->crowd(298);
        $timed = function (string $what, \Closure $do): mixed {
            $start = hrtime(true);
            $answer = $do();
            $this->assertLessThan(8, (hrtime(true) - $start) / 1e9, $what);
            return $answer;
        };
        $run = $timed('run', $this->runIt(...));
        $this->assertSame([160, 140], [$run['counts']['selecionado'], $run['counts']['lista_de_espera']]);
        $list = $timed('list', fn(): array => $this->press('selection/people', ['selection' => $run['id'], 'filters' => (object) ['result' => 'lista_de_espera'], 'page' => 1])->body['items']);
        $this->assertCount(50, $list);
        $decided = $timed('decide about a whole page', fn(): Answer => $this->decide($run['id'], $list, 'selecionar'));
        $this->assertSame(200, $decided->status, (string) json_encode($decided->body));
        // Fifty got a place, so fifty lost theirs.
        $this->assertSame([100, 100, 160], [count($decided->body['changed']), count($decided->body['people']), $decided->body['selection']['counts']['selecionado']]);
        $this->assertSame(200, $timed('approve', fn(): Answer => $this->press('selection/approve', ['selection' => $run['id'], 'mark' => $decided->body['selection']['mark']]))->status);
        $read = $this->get($this->rh, "manage/volunteers/round/publication?prog=ZZEXEMPLO&round={$this->rodada}")->body;
        $this->assertSame([160, 140], [$read['counts']['selected'], $read['counts']['waitlist']]);
        $this->assertSame(200, $timed('publish', fn(): Answer => $this->press('publish', ['name' => $read['name'], 'seen' => $read['counts']]))->status);
    }
}
