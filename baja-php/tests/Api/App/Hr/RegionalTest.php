<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Pessoa\Recusado;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Tests\Voluntario\Db\Support\Regional;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR of a regional on HR's pages.
 *
 * THE SCENE. Everybody below sent their one registration, which the national
 * program (ZZEXEMPLO) keeps. ZZSUB is a regional under it.
 *
 *     Ana    signed up to the regional's event
 *     Bia    worked at the regional's event, in 2098
 *     Caio   signed up to the national event only
 *     Duda   signed up to both
 *     Eva    started a sign-up to the regional, and never sent it
 *     Fabio  signed up to the regional, and withdrew
 *     Gil    had a line of history at the regional, which was annulled
 *
 * So the regional reaches Ana, Bia and Duda, and nobody else. With the
 * regional in the address (?prog=ZZSUB), a page is about those three, whoever
 * is asking.
 */
#[Group('voluntarios')]
final class RegionalTest extends HrApiTestCase
{
    use HrRequests;
    use Regional;

    private const REACHED = ['Ana', 'Bia', 'Duda'];
    private const NOT_REACHED = ['Caio', 'Eva', 'Fabio', 'Gil'];

    /** HR of the regional, who may also read CPFs and sensitive answers there. */
    private Caller $regional;
    private Caller $national;
    /** @var array<string, int> first name => their registration */
    private array $ids = [];
    /** @var array<string, int> first name => the person */
    private array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->criarRegional();
        foreach ([...self::REACHED, ...self::NOT_REACHED] as $index => $name) {
            $this->ids[$name] = $this->waiting("$name Teste", (string) (123123120 + $index));
            $this->people[$name] = $this->personOf($this->ids[$name]);
        }
        $this->noRegional($this->people['Ana']);
        $this->trabalhou($this->people['Bia'], '96ZS');
        $this->noRegional($this->people['Duda']);
        $this->noRegional($this->people['Eva'], 'rascunho');
        $this->noRegional($this->people['Fabio'], 'cancelada');
        $annulled = $this->trabalhou($this->people['Gil'], '96ZS');
        foreach (['Caio', 'Duda'] as $name) {
            $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $this->people[$name], 'estado' => 'enviada', 'origem' => 'site', 'criado_em' => '2099-01-10 10:00:00', 'enviada_em' => '2099-01-10 10:00:00']);
        }
        $this->national = $this->hr();
        $this->s->historicoRh->anular($annulled, 'Era outra pessoa.', $this->national->user);
        foreach (['volunteer_cpf_reader', 'volunteer_sensitive_reader', 'volunteer_hr'] as $role) {
            $this->regional = $this->with($role, 'ZZSUB', 'rh-regional');
        }
    }

    /** What the list has. @param array<string, string> $filters @return array<string, array<string, mixed>> first name => their line, in the order of the names */
    private function lines(Caller $caller, array $filters = [], string $program = 'ZZSUB'): array
    {
        $answer = $this->manage($caller, 'registrations', ['filters' => (object) $filters, 'page' => 1, 'sort' => 'name'], $program);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertSame(count($answer->body['items']), $answer->body['total'], 'the total counts nobody else');
        $names = array_map(static fn(array $item): string => strtok($item['name'], ' '), $answer->body['items']);
        return array_combine($names, $answer->body['items']);
    }

    /** @return array<string, mixed> the whole page of a person */
    private function page(string $name, ?Caller $caller = null, string $program = 'ZZSUB'): array
    {
        $answer = $this->record($caller ?? $this->regional, $this->ids[$name], $program);
        $this->assertSame(200, $answer->status, "$name: " . json_encode($answer->body));
        return $answer->body;
    }

    /** A decision, with what the page shows now. @param array<string, mixed> $body */
    private function decision(string $what, string $name, array $body = [], ?Caller $caller = null, string $program = 'ZZSUB'): Answer
    {
        $caller ??= $this->regional;
        $page = $this->record($this->national, $this->ids[$name])->body;
        return $this->manage($caller, "registration/$what", $body + ['id' => $this->ids[$name], 'seen' => ['state' => $page['state'], 'sent_at' => $page['sent_at']]], $program);
    }

    // ---- Whom it reaches ---------------------------------------------------

    /** The list and each person's page agree. SAE's role, which only reads, follows the same rule; so does the national HR, when they ask about the regional. */
    public function testTheListAndThePages(): void
    {
        $reader = $this->with('volunteer_reader', 'ZZSUB', 'consulta-regional');
        foreach ([$this->regional, $reader, $this->national] as $caller) {
            $this->assertSame(self::REACHED, array_keys($this->lines($caller)));
            foreach ($this->ids as $name => $id) {
                $answer = $this->record($caller, $id, 'ZZSUB');
                in_array($name, self::REACHED, true) ? $this->assertSame(200, $answer->status, $name) : $this->assertRefused(403, 'forbidden', $answer);
            }
        }
        // Searching for somebody finds nobody else either.
        $this->assertSame([], $this->lines($this->regional, ['text' => 'Caio']));
        // On the national page, everybody is there.
        $this->assertCount(7, $this->lines($this->national, program: 'ZZEXEMPLO'));
        $this->assertRefused(403, 'forbidden', $this->record($this->regional, $this->ids['Ana'], 'ZZEXEMPLO'));
    }

    /**
     * EVERY ENDPOINT that takes a registration, with one the regional does not
     * reach: the answer is the one of a registration that does not exist, and
     * nothing is written. HrRequests has a complete request for each endpoint,
     * and WhoMayTest fails when one is missing there, so a new endpoint is
     * tested here by itself.
     */
    public function testEveryEndpointRefusesSomebodyElsesRegistration(): void
    {
        $count = 0;
        foreach (self::NOT_REACHED as $name) {
            $before = $this->written();
            foreach ($this->requests($this->ids[$name], $this->doRegional, 0) as $key => $request) {
                $path = 'manage/volunteers' . strstr($key, '/');
                if (is_string($request) ? !str_contains($request, '&id=') : !isset($request['id']) && !isset($request['items'][0]['id'])) {
                    continue;
                }
                $answer = is_string($request) ? $this->get($this->regional, "$path?prog=ZZSUB$request") : $this->post($this->regional, "$path?prog=ZZSUB", $request);
                $this->assertSame([403, 'forbidden'], [$answer->status, $answer->body['code'] ?? null], "$key, $name");
                $count++;
            }
            $this->assertSame($before, $this->written(), "$name: nothing changed, and nothing was read");
        }
        $this->assertGreaterThan(60, $count, 'the loop above found the endpoints');
    }

    /**
     * HR of the regional changes the photo of Ana, whom the regional reaches,
     * and not the one of Caio, whom it does not. Somebody who only reads the
     * volunteers of the regional changes neither. Nobody has a photo yet, so
     * in the end only Ana has one.
     */
    public function testChangingAPhoto(): void
    {
        $this->carregar(['programa' => self::PROGRAM, 'cadastro' => ['privacidade' => 'privacidade', 'foto' => 'opcional']]);
        $reader = $this->with('volunteer_reader', 'ZZSUB', 'consulta-regional');
        $change = fn(Caller $caller, string $name): Answer => $this->manage($caller, 'registration/change-photo', ['id' => $this->ids[$name], 'photo' => null, 'picture' => base64_encode(FotoTeste::lisa(300, 300)), 'reason' => 'Combinado por telefone.'], 'ZZSUB');

        foreach ([[$reader, 'Ana'], [$reader, 'Caio'], [$this->regional, 'Caio']] as [$caller, $name]) {
            $this->assertRefused(403, 'forbidden', $change($caller, $name));
        }
        $this->assertSame(0, $this->quantas('pessoa_foto'));
        $this->assertSame(200, $change($this->regional, 'Ana')->status);
        $this->assertSame([$this->people['Ana']], array_map(intval(...), $this->banco->coluna('SELECT pessoa_id FROM pessoa_foto')));
    }

    /** How much there is of whatever an action would write. @return int[] */
    private function written(): array
    {
        return array_map(fn(string $table): int => $this->quantas($table), ['voluntario_registro', 'voluntario_cadastro_mudanca', 'pessoa_acesso_restrito', 'pessoa_cargo', 'pessoa_relacao_avaliacao', 'voluntario_historico', 'voluntario_email', 'pessoa_email']);
    }

    /** One person the regional does not reach refuses the whole request, and nobody is approved. */
    public function testSeveralAtOnceWithSomebodyElse(): void
    {
        $sent = $this->page('Ana')['sent_at'];
        $items = array_map(fn(string $name): array => ['id' => $this->ids[$name], 'sent_at' => $sent], ['Ana', 'Caio']);
        $this->assertRefused(403, 'forbidden', $this->manage($this->regional, 'registrations/approve', ['items' => $items], 'ZZSUB'));
        $this->assertSame('em_analise', $this->state($this->ids['Ana']));
    }

    /**
     * Ana is approved by the regional, and then withdraws her only sign-up to
     * it. The regional does not see her any more. Her registration stays
     * approved, and the national HR reads who approved her.
     */
    public function testAPersonIsTheirsOnlyWhileTheTieStands(): void
    {
        $this->assertSame(200, $this->decision('approve', 'Ana')->status);
        $this->banco->executar("UPDATE voluntario_inscricao SET estado = 'cancelada' WHERE pessoa_id = ?", [$this->people['Ana']]);
        $this->assertSame(['Bia', 'Duda'], array_keys($this->lines($this->regional)));
        $this->assertRefused(403, 'forbidden', $this->record($this->regional, $this->ids['Ana'], 'ZZSUB'));
        $page = $this->page('Ana', $this->national, 'ZZEXEMPLO');
        $this->assertSame(['aprovado', $this->regional->user->getUsername()], [$page['state'], $page['changes'][array_key_last($page['changes'])]['by']]);
    }

    // ---- What it decides ---------------------------------------------------

    /** There is one registration, so what the regional decides counts for the national program too. */
    public function testAskingRefusingAndApproving(): void
    {
        $this->assertSame(200, $this->decision('ask', 'Ana', ['message' => 'Confira o telefone.'])->status);
        $this->assertSame(200, $this->decision('refuse', 'Bia', ['message' => 'Desta vez não.', 'note' => 'Teste'])->status);
        $this->assertSame(200, $this->decision('approve', 'Duda')->status);
        $states = array_column($this->lines($this->national, program: 'ZZEXEMPLO'), 'state', 'name');
        $this->assertSame(['falta_informacao', 'recusado', 'aprovado', 'em_analise'], [$states['Ana Teste'], $states['Bia Teste'], $states['Duda Teste'], $states['Caio Teste']]);
        // Duda has graduated: she starts with the first rank of a graduate, and nobody chose it.
        $this->assertSame('assessor', $this->page('Duda')['rank']['code']);
    }

    /** What only the national HR does: choosing a rank, opening a decided registration again, and refusing one that was approved. */
    public function testWhatOnlyTheNationalHrDoes(): void
    {
        $this->assertRefused(403, 'forbidden', $this->decision('approve', 'Ana', ['rank_id' => $this->rank('juiz')]));
        $this->assertSame('em_analise', $this->state($this->ids['Ana']));
        $this->assertSame(200, $this->decision('approve', 'Ana')->status);
        $this->assertRefused(403, 'forbidden', $this->decision('reopen', 'Ana', ['note' => 'Teste']));
        $this->assertRefused(409, 'not_possible_now', $this->decision('refuse', 'Ana', ['message' => 'Texto', 'note' => 'Teste']));
        $this->assertSame('aprovado', $this->state($this->ids['Ana']));
        $this->assertSame(200, $this->decision('reopen', 'Ana', ['note' => 'Teste'], $this->national, 'ZZEXEMPLO')->status);
        // She keeps the rank she got, and the regional approves her again without choosing one.
        $this->assertSame(200, $this->decision('approve', 'Ana')->status);
        $this->assertSame('assessor', $this->page('Ana')['rank']['code']);
    }

    /** With no education on file there is no rank to start with: nobody is approved, and the page offers to ask the person. */
    public function testWithoutEducation(): void
    {
        $this->banco->executar('DELETE FROM pessoa_formacao WHERE pessoa_id = ?', [$this->people['Ana']]);
        $this->assertContains('no_rank', $this->page('Ana')['to_check']);
        $refused = $this->decision('approve', 'Ana');
        $this->assertRefused(409, 'not_possible_now', $refused);
        $this->assertStringContainsString('formação', $refused->body['error']);
        $this->assertSame('em_analise', $this->state($this->ids['Ana']));
    }

    /**
     * An old spreadsheet says that Ana was of the committee, and that somebody
     * should look at her rank. The regional is told that the national HR
     * decides, and cannot approve her, alone or with others. The national HR
     * finds her under "needs attention", with the reason. Caio, whom no
     * regional waits for, is not there.
     */
    public function testARankSuggestedByAnOldSpreadsheet(): void
    {
        $this->banco->executar('UPDATE voluntario_cadastro SET cargo_sugerido_id = ? WHERE cadastro_id IN (?, ?)', [$this->rank('juiz'), $this->ids['Ana'], $this->ids['Caio']]);
        $lines = $this->lines($this->regional);
        $this->assertSame([['rank_elsewhere'], []], [$lines['Ana']['to_check'], $lines['Bia']['to_check']]);
        $this->assertRefused(409, 'not_possible_now', $this->decision('approve', 'Ana'));
        $items = array_map(static fn(array $line): array => ['id' => $line['id'], 'sent_at' => $line['sent_at']], [$lines['Ana'], $lines['Bia']]);
        $this->assertSame([false, true], array_column($this->manage($this->regional, 'registrations/approve', ['items' => $items], 'ZZSUB')->body['results'], 'approved'));

        $waiting = $this->lines($this->national, ['attention' => 'rank'], 'ZZEXEMPLO');
        $this->assertSame(['Ana'], array_keys($waiting));
        $this->assertSame([true, []], [$waiting['Ana']['waits_for_rank'], $waiting['Ana']['to_check']], 'the reason is there, and nothing stops the national HR');
        $this->assertSame(200, $this->decision('approve', 'Ana', ['rank_id' => $this->rank('juiz')], $this->national, 'ZZEXEMPLO')->status);
        $this->assertSame([], $this->lines($this->national, ['attention' => 'rank'], 'ZZEXEMPLO'));
        $this->assertSame('juiz', $this->page('Ana')['rank']['code']);
    }

    /** What the person answered about teams: the regional reads and evaluates it for whom it reaches, one at a time or several at once. */
    public function testRelationsWithTeams(): void
    {
        foreach (['Ana', 'Bia', 'Caio'] as $name) {
            $this->s->relacoes->declarar($this->people[$name], 'ZZEXEMPLO', true, "Oriento a equipe de $name");
        }
        $lines = $this->lines($this->regional, ['relation' => 'aguarda']);
        $this->assertSame(['Ana', 'Bia'], array_keys($lines));
        $this->assertSame(200, $this->manage($this->regional, 'registration/evaluate-relation', ['id' => $lines['Ana']['id'], 'relation' => $lines['Ana']['relation']['id'], 'seen' => null, 'result' => 'nao_elegivel', 'reason' => 'Teste'], 'ZZSUB')->status);
        $this->assertSame([true], array_column($this->manage($this->regional, 'relations/clear', ['items' => [['id' => $lines['Bia']['id'], 'relation' => $lines['Bia']['relation']['id']]]], 'ZZSUB')->body['results'], 'marked'));
        $all = $this->lines($this->national, program: 'ZZEXEMPLO');
        $this->assertSame(['nao_elegivel', 'sem_impedimento', null], [$all['Ana']['relation']['result'], $all['Bia']['relation']['result'], $all['Caio']['relation']['result']]);
        // The service refuses by itself too, whoever calls it.
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->relacoes->semImpedimento('ZZSUB', [$all['Caio']['relation']['id']], $this->regional->user));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->relacoes->naoElegivel($all['Caio']['relation']['id'], 'Teste', $this->regional->user));
    }

    /** The regional sees that somebody is suspended. The standing is the national program's, and so is the reason. */
    public function testTheStanding(): void
    {
        $this->s->ficha->mudarSituacao($this->people['Ana'], 'ZZEXEMPLO', 'suspenso', '2099-01-05', 'Motivo reservado', null, '2099-01-31');
        $standing = $this->page('Ana')['standing'];
        $this->assertSame(['suspenso', false], [$standing['state'], $standing['has_reason']]);
        $this->assertRefused(403, 'forbidden', $this->manage($this->regional, 'registration/read-standing-reason', ['id' => $this->ids['Ana'], 'purpose' => 'Teste'], 'ZZSUB'));
    }

    // ---- The history -------------------------------------------------------

    /** Duda worked at both events. The regional corrects the line of its own, and reads the other. */
    public function testTheLinesOfItsOwnEvents(): void
    {
        $this->con->exec("UPDATE evento SET ano = 2098 WHERE evento_id = '96ZX'");
        [$own, $other] = [$this->trabalhou($this->people['Duda'], '96ZS'), $this->trabalhou($this->people['Duda'], '96ZX')];
        $may = array_column($this->page('Duda')['history'], 'may_correct', 'id');
        $this->assertSame([true, false], [$may[$own], $may[$other]]);
        $this->assertSame([true, true], array_values(array_column($this->page('Duda', $this->national, 'ZZEXEMPLO')['history'], 'may_correct')));
        $reader = $this->with('volunteer_reader', 'ZZSUB', 'consulta-regional');
        $this->assertSame([false, false], array_values(array_column($this->page('Duda', $reader)['history'], 'may_correct')));

        $correct = fn(int $line, array $change): Answer => $this->manage($this->regional, 'registration/correct-history', ['id' => $this->ids['Duda'], 'fact' => $line, 'change' => $change, 'reason' => 'Teste'], 'ZZSUB');
        $this->assertRefused(403, 'forbidden', $correct($other, ['day' => '2098-03-05']));
        $this->assertRefused(403, 'forbidden', $this->manage($this->regional, 'registration/annul-history', ['id' => $this->ids['Duda'], 'fact' => $other, 'reason' => 'Teste'], 'ZZSUB'));
        // A line of its own stays in an event of its own, whatever way the other one is written.
        foreach ([['event' => '96ZX'], ['event' => null, 'event_text' => 'Outro evento', 'year' => 2097]] as $change) {
            $refused = $correct($own, $change);
            $this->assertRefused(422, 'invalid_fields', $refused);
            $this->assertSame(['event'], array_keys($refused->body['fields']));
        }
        $this->assertSame(200, $correct($own, ['day' => '2098-03-05'])->status);
    }

    /** What the regional chooses from: its own events, and none to type. */
    public function testTheEventsToChooseFrom(): void
    {
        $this->con->exec("UPDATE evento SET ano = 2098 WHERE evento_id = '96ZX'");
        $options = fn(Caller $caller, string $program): array => $this->get($caller, "manage/volunteers/history-options?prog=$program")->body;
        $regional = $options($this->regional, 'ZZSUB');
        $this->assertSame([['96ZS'], false], [array_column($regional['events'], 'code'), $regional['other_event']]);
        $this->assertNotEmpty($regional['activities']);
        $national = $options($this->national, 'ZZEXEMPLO');
        $this->assertSame([true, true], [count($national['events']) > 1, $national['other_event']]);
    }

    /** Duda says that something is wrong in both lines. Each is answered by who may correct it. */
    public function testAnsweringWhatThePersonSaysIsWrong(): void
    {
        foreach (['96ZS', '96ZX'] as $event) {
            $this->s->historicoProprio->apontarErro($this->people['Duda'], $this->trabalhou($this->people['Duda'], $event), 'Não foi assim.');
        }
        $mistakes = array_column($this->page('Duda')['history'], 'mistake', 'event_code');
        $answer = fn(string $event): Answer => $this->manage($this->regional, 'registration/mistake-is-right', ['id' => $this->ids['Duda'], 'mistake' => $mistakes[$event]['id']], 'ZZSUB');
        $this->assertSame(200, $answer('96ZS')->status);
        $this->assertRefused(403, 'forbidden', $answer('96ZX'));
    }

    // ---- Two records that may be one person --------------------------------

    /** A pair with both people reached is seen and decided. With one, the regional knows only that there is one. With none, not even that. */
    public function testAPairNeedsBothPeople(): void
    {
        $pair = fn(string $a, string $b): int => $this->banco->inserir('pessoa_duplicata', ['pessoa_a_id' => min($this->people[$a], $this->people[$b]), 'pessoa_b_id' => max($this->people[$a], $this->people[$b]), 'sinais' => 'nome', 'criado_em' => '2099-01-10 10:00:00']);
        [$both, $one] = [$pair('Ana', 'Bia'), $pair('Ana', 'Caio')];
        $pair('Caio', 'Eva');
        $list = $this->get($this->regional, 'manage/volunteers/duplicates?prog=ZZSUB')->body;
        $this->assertSame([[$both], 1], [array_column($list['pairs'], 'id'), $list['hidden']]);
        $duplicates = $this->page('Ana')['duplicates'];
        $this->assertSame([[$both], 1], [array_column($duplicates['pairs'], 'id'), $duplicates['hidden']]);
        // The national HR on the page of the regional gets the same; on their own, all three.
        $this->assertSame([[$both], 1], [array_column($this->get($this->national, 'manage/volunteers/duplicates?prog=ZZSUB')->body['pairs'], 'id'), $list['hidden']]);
        $this->assertCount(3, $this->get($this->national, 'manage/volunteers/duplicates?prog=ZZEXEMPLO')->body['pairs']);

        $this->assertRefused(403, 'forbidden', $this->get($this->regional, "manage/volunteers/duplicate?prog=ZZSUB&pair=$one"));
        $decide = fn(int $id): Answer => $this->manage($this->regional, 'duplicate/decide', ['pair' => $id, 'decision' => 'different', 'stays' => null], 'ZZSUB');
        $this->assertRefused(403, 'forbidden', $decide($one));
        $this->assertTrue($this->get($this->regional, "manage/volunteers/duplicate?prog=ZZSUB&pair=$both")->body['may_decide']);
        $this->assertSame(200, $decide($both)->status);
    }

    // ---- What the pages need -----------------------------------------------

    /** The program says whose registrations it works with. The national HR has no line for the regional: its people are among theirs. */
    public function testTheProgramSaysWhoKeepsTheRegistrations(): void
    {
        $programs = fn(Caller $caller): array => array_column($this->get($caller, 'manage/volunteers/programs')->body['programs'], null, 'id');
        $this->assertSame(['ZZSUB'], array_keys($programs($this->regional)));
        $this->assertSame([false, ['id' => 'ZZEXEMPLO', 'name' => 'Programa de teste']], [$programs($this->regional)['ZZSUB']['keeps_registrations'], $programs($this->regional)['ZZSUB']['registrations_of']]);
        $this->assertSame(['ZZEXEMPLO' => null], array_column($programs($this->national), 'registrations_of', 'id'));
    }

    /** In the list of who signed up to its event, the name of whom it reaches is a link. Fabio withdrew: his is not. */
    public function testTheLinksOfOtherLists(): void
    {
        $answer = $this->manage($this->regional, 'event/signups', ['event' => $this->doRegional, 'filters' => (object) [], 'page' => 1], 'ZZSUB');
        $links = array_column($answer->body['items'], 'registration_id', 'name');
        $this->assertSame([$this->ids['Ana'], null], [$links['Ana Teste'], $links['Fabio Teste']]);
    }
}
