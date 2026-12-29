<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Validacao\Telefone;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Formulario\Formularios;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR and who signed up for an event: the list, the totals, the spreadsheet,
 * and how the invitations are going. The counting itself is tested in
 * AnaliseInscricoesTest; here, what the page gets.
 *
 * The event is the made-up "Nacional 2099", from 18 to 21 March 2099.
 */
#[Group('voluntarios')]
final class EventsTest extends HrApiTestCase
{
    /** @param array<string, string> $filters */
    private function signups(Caller $hr, array $filters = []): array
    {
        $answer = $this->manage($hr, 'event/signups', ['event' => $this->campanha, 'filters' => (object) $filters, 'page' => 1]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body['items'];
    }

    /** @param array<string, mixed> $more */
    private function export(Caller $hr, array $filters = [], array $more = []): Answer
    {
        return $this->manage($hr, 'event/signups/export', ['event' => $this->campanha, 'filters' => (object) $filters] + $more);
    }

    /** @return list<list<string>> the cells of the file, the header first */
    private static function cells(Answer $file): array
    {
        return array_map(static fn(string $l): array => str_getcsv($l, ';', '"', ''), explode("\r\n", trim(substr($file->body['content'], 3))));
    }

    /**
     * Ana signed up for 20 March, in the afternoon, and prefers "projeto".
     * HR sees that, and a link to her registration. HR also sees the state
     * inside ("elegivel"), which Ana herself does not.
     */
    public function testWhoSignedUpAndForWhat(): void
    {
        $ana = $this->signedUp('Ana Teste');
        $this->decideInside($ana, EstadoCandidatura::ELEGIVEL);
        [$line] = $this->signups($this->hr());
        $this->assertSame(['Ana Teste', 'enviada', 'em_analise', $this->registrationOf($ana), null], [$line['name'], $line['state'], $line['registration'], $line['registration_id'], $line['role']]);
        [$round] = $line['rounds'];
        $this->assertSame('elegivel', $round['state']);
        $this->assertStringStartsWith('2099-03-20T12:00:00', $round['available'][0]['from']);
        $this->assertCount(2, $round['preferences']);
        $this->assertStringNotContainsString('elegivel', (string) json_encode($this->get($ana)->body));
    }

    /** Each filter, with one person who fits and one who does not. A name goes in the body, never in the address. */
    public function testFilters(): void
    {
        $this->signedUp('Ana Teste');
        $bia = $this->registered('Bia Teste');
        $this->sendForm($bia, 'signup?event=' . self::EVENT, self::respostas(['quando' => ['periodos' => [['inicio' => '2099-03-18 08:00', 'fim' => '2099-03-18 12:00']]]]));
        $hr = $this->hr();
        $names = fn(array $filters): array => array_column($this->signups($hr, $filters), 'name');
        $this->assertSame(['Ana Teste', 'Bia Teste'], $names([]));
        $this->assertSame(['Bia Teste'], $names(['text' => 'bia']));
        $this->assertSame(['Bia Teste'], $names(['day' => '2099-03-18']));
        $this->assertSame(['Ana Teste'], $names(['day' => '2099-03-20', 'round' => 'presencial']));
        $this->assertSame([], $names(['registration' => 'aprovado']));
        $this->assertSame(422, $this->manage($hr, 'event/signups', ['event' => $this->campanha, 'filters' => ['cpf' => '1'], 'page' => 1])->status, 'there is no filter by CPF');
        // A header of the table was clicked. "-" is the other way round.
        $sorted = fn(string $sort): Answer => $this->manage($hr, 'event/signups', ['event' => $this->campanha, 'filters' => (object) [], 'sort' => $sort, 'page' => 1]);
        $this->assertSame(['Bia Teste', 'Ana Teste'], array_column($sorted('-name')->body['items'], 'name'));
        $this->assertSame(422, $sorted('cpf')->status, 'only by what the table shows');
    }

    /** Two people, one of them only on the 20th. A day counts whoever can work at some time of it. */
    public function testHowManyPerDayAndRank(): void
    {
        $this->signedUp('Ana Teste');
        [$round] = $this->get($this->hr(), "manage/volunteers/event/totals?prog=ZZEXEMPLO&event={$this->campanha}")->body['rounds'];
        $days = array_column($round['days'], 'people', 'day');
        $this->assertSame([1, 0, 1], [$round['people'], $days['2099-03-18'], $days['2099-03-20']]);
        $this->assertSame([['code' => null, 'name' => null, 'people' => 1]], $round['by_role'], 'she has no rank until HR approves her');
    }

    /**
     * Ana has a seat in the national committee, and this is its event. HR
     * reads "Comitê" on every page about the event, where a rank would be: in
     * the list, in its filter, in the numbers and in the spreadsheet. Bia has
     * neither. Ana reads her committee at the top of her profile.
     */
    public function testWhoIsComiteAtTheEvent(): void
    {
        $registration = $this->registrationOf($ana = $this->signedUp('Ana Teste'));
        $person = $this->personOf($registration);
        $this->signedUp('Bia Teste');
        $id = fn(string $table, string $code): int => (int) $this->s->cadastros->idDoCodigo($table, self::PROGRAM, $code);
        $this->s->ficha->darAssento($person, $id('comite', 'nacional'), $id('comite_funcao', 'coordenador'), '2099-01-01', null, null);

        $hr = $this->hr();
        $this->assertSame([['Ana Teste', 'Comitê']], array_map(static fn(array $l): array => [$l['name'], $l['role']], $this->signups($hr, ['role' => 'comite'])));
        $this->assertSame([['Bia Teste', null]], array_map(static fn(array $l): array => [$l['name'], $l['role']], $this->signups($hr, ['role' => 'sem'])));
        [$round] = $this->get($hr, "manage/volunteers/event/totals?prog=ZZEXEMPLO&event={$this->campanha}")->body['rounds'];
        $this->assertSame([['comite', 'Comitê', 1], [null, null, 1]], array_map(array_values(...), $round['by_role']));
        $lines = self::cells($this->export($hr));
        $this->assertSame(['Papel', 'Comitê', ''], array_column(array_slice($lines, 0, 3), 7));
        $this->assertSame('', $lines[1][2], 'a seat is not a rank');

        $record = $this->record($hr, $registration)->body;
        $this->assertSame([['name' => 'Comitê nacional', 'position' => 'Coordenador', 'from' => '2099-01-01', 'to' => null]], $record['committees']);
        $this->assertNull($record['rank']);
        $this->assertSame(['Comitê nacional (Coordenador)'], $this->get($ana, 'profile')->body['top']['roles']);
    }

    /** Ana signed up, and Bia began and did not send. HR sees numbers: whose draft it is, nobody is told. */
    public function testHowTheEventIsGoing(): void
    {
        $this->signedUp('Ana Teste');
        $bia = $this->registered('Bia Teste');
        $this->assertSame(200, $this->saveDraft($bia, 'signup?event=' . self::EVENT, ['preferencia' => ['projeto']])->status);
        $answer = $this->get($this->hr(), "manage/volunteers/event?prog=ZZEXEMPLO&event={$this->campanha}");
        $event = $answer->body;
        $this->assertSame([0, 1, 1, 0], [$event['invited'], $event['signed_up'], $event['started'], $event['withdrew']]);
        $this->assertSame('aberta', $event['state']);
        $this->assertStringNotContainsString('Bia', (string) json_encode($event));
        $received = array_column($event['emails'], null, 'kind')['inscricao_recebida'];
        $this->assertSame([0, 1, 0], [$received['sent'], $received['waiting'], $received['not_sent']]);

        // The service that sends was never started here, and the page says so.
        $this->assertSame(['waiting' => 1, 'service' => ['state' => 'stopped', 'since' => null]], $event['queue']);
        $this->esvaziarFila();
        $event = $this->get($this->hr(), "manage/volunteers/event?prog=ZZEXEMPLO&event={$this->campanha}")->body;
        $this->assertSame([1, 0], [array_column($event['emails'], null, 'kind')['inscricao_recebida']['sent'], $event['queue']['waiting']]);
    }

    /**
     * The spreadsheet. Ana has a CPF, a diet, an e-mail and a telephone on
     * file, and none of the four is in it: files are copied, and forgotten in
     * folders. Each person who downloads gets what the list shows. (Asking for
     * the e-mail and the telephone: the tests below.)
     */
    public function testTheSpreadsheetHasNothingRestricted(): void
    {
        $ana = $this->registered('Ana Teste', ['cpf' => self::cpf('123123123')]);
        $signup = $this->sendForm($ana, 'signup?event=' . self::EVENT, self::respostas());
        $this->assertSame(200, $signup->status, (string) json_encode($signup->body));
        $answer = $this->export($this->hr());
        $file = $answer->body;
        $this->assertSame('inscricoes-exemplo-2099-2099-01-10.csv', $file['file_name']);
        $lines = self::cells($answer);
        $this->assertSame(['Nome', 'Apelido', 'Cargo', 'Cadastro', 'Inscrição', 'Enviada em', 'Parte do evento', 'Papel', 'Situação', 'Disponibilidade', 'Observações', 'Preferências', 'Fora do público'], $lines[0]);
        $this->assertSame(['Ana Teste', 'Em análise', 'Inscrito', '20/03 12:00 às 24:00'], [$lines[1][0], $lines[1][3], $lines[1][8], $lines[1][9]]);
        $cpf = self::cpf('123123123');
        foreach ([$cpf, substr($cpf, -3), '91111', '@exemplo.invalid'] as $secret) {
            $this->assertStringNotContainsString($secret, $file['content']);
        }
    }

    /**
     * HR has to write to everybody, and ticks "Incluir e-mail e telefone". The
     * file has two columns more, and still no CPF and no diet. Who downloaded
     * it, when and of which event is written down for each person in it.
     *
     * Bia has two records, joined by HR: her main address is on the old one,
     * and her telephone on the other. Both are found.
     */
    public function testTheSpreadsheetWithContacts(): void
    {
        $ana = $this->registered('Ana Teste', ['cpf' => self::cpf('123123123')]);
        $this->assertSame(200, $this->sendForm($ana, 'signup?event=' . self::EVENT, self::respostas())->status);
        // Ana also asked us to keep her diet for the next event.
        $this->con->exec("INSERT INTO voluntario_retencao (tipo, dias, atualizado_em) VALUES ('sigilosas_guardadas', 730, '2099-01-01 00:00:00')");
        $diet = Formularios::perguntas($this->s->formularios->montar($this->s->formularios->versaoAtual($this->s->formularios->id(self::PROGRAM, 'alimentacao'))));
        $this->s->guardadas->trocar($this->personOf($this->registrationOf($ana)), self::PROGRAM, $diet, ['restricao' => [['codigo' => 'vegana', 'rotulo' => 'Vegana']]], true);
        $bia = $this->personOf($this->registrationOf($this->signedUp('Bia Teste')));
        $old = $this->s->pessoas->criar(['nome' => 'Bia Antiga'], 'manual');
        $this->s->pessoas->adicionarEmail($old, 'bia.antiga@exemplo.invalid');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$bia, $old]);
        $this->s->pessoas->tornarPrincipal($bia, 'bia.antiga@exemplo.invalid');
        $hr = $this->hr();

        $this->export($hr);
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito'), 'a file without contacts is not written down');

        $file = $this->export($hr, more: ['with_contacts' => true]);
        $this->assertSame(200, $file->status, (string) json_encode($file->body));
        [$header, $anasLine, $biasLine] = self::cells($file);
        $this->assertSame(['E-mail', 'Telefone'], array_slice($header, -2));
        foreach ([[$ana, $anasLine], [null, $biasLine]] as [$caller, $line]) {
            $person = $caller === null ? $bia : $this->personOf($this->registrationOf($caller));
            $this->assertNotNull($this->s->pessoas->dados($person)['telefone']);
            $this->assertSame([$this->s->pessoas->emailPrincipal($person)['email'], Telefone::mostrar($this->s->pessoas->dados($person)['telefone'])], array_slice($line, -2));
            $this->assertCount(count($header), $line);
        }
        $this->assertSame('bia.antiga@exemplo.invalid', $biasLine[count($header) - 2]);
        $cpf = self::cpf('123123123');
        foreach ([$cpf, substr($cpf, -3), 'Vegana', 'vegana'] as $secret) {
            $this->assertStringNotContainsString($secret, $file->body['content']);
        }
        $this->assertEquals([
            [$this->personOf($this->registrationOf($ana)), 'contato', 'Planilha de inscrições: ' . self::EVENT, $hr->user?->getUserId(), self::ABERTA],
            [$bia, 'contato', 'Planilha de inscrições: ' . self::EVENT, $hr->user?->getUserId(), self::ABERTA],
        ], array_map('array_values', $this->banco->linhas('SELECT pessoa_id, tipo, finalidade, autor_id, criado_em FROM pessoa_acesso_restrito ORDER BY pessoa_id')));
    }

    /** Only the people the filter shows are in the file, so only theirs are written down as read. */
    public function testContactsOfWhomTheListShows(): void
    {
        $this->signedUp('Ana Teste');
        $bia = $this->personOf($this->registrationOf($this->signedUp('Bia Teste')));
        $this->assertSame(422, $this->export($this->hr(), more: ['with_contacts' => 'sim'])->status);
        $file = $this->export($this->hr(), ['text' => 'bia'], ['with_contacts' => true]);
        $this->assertCount(2, self::cells($file));
        $this->assertSame([$bia], array_map('intval', $this->banco->coluna('SELECT pessoa_id FROM pessoa_acesso_restrito')));
    }

    /**
     * Somebody called "=HYPERLINK(...)" would make a spreadsheet program run
     * it on HR's computer. With a ' before it, it is only text.
     */
    public function testATextCannotBecomeAFormula(): void
    {
        $ana = $this->signedUp('Ana Teste');
        $this->banco->executar("UPDATE pessoa SET nome = '=1+1' WHERE pessoa_id = ?", [$this->personOf($this->registrationOf($ana))]);
        $this->assertStringContainsString("\r\n'=1+1;", $this->export($this->hr())->body['content']);
    }

    /**
     * The event is for everybody. HR says that it is for people without
     * a finished degree. Ana, who has one, had already signed up: she stays,
     * and HR sees that she is not in the audience. Bia, another graduate, is
     * not offered it.
     */
    public function testChangingWhoTheEventIsFor(): void
    {
        $this->signedUp('Ana Teste');
        $bia = $this->registered('Bia Teste');
        $hr = $this->with('volunteer_manager');
        $event = fn(): array => $this->get($hr, "manage/volunteers/event?prog=ZZEXEMPLO&event={$this->campanha}")->body;
        $this->assertSame(['todos', 0], [$event()['audience'], $event()['out_of_audience']]);
        $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'event/audience', ['event' => $this->campanha, 'audience' => 'professores']));
        $this->assertSame('nao_formados', $this->manage($hr, 'event/audience', ['event' => $this->campanha, 'audience' => 'nao_formados'])->body['audience']);

        $this->assertSame(['nao_formados', 1, 1], [$event()['audience'], $event()['signed_up'], $event()['out_of_audience']]);
        [$line] = $this->signups($hr, ['out_of_audience' => 'sim']);
        $this->assertSame(['Ana Teste', true], [$line['name'], $line['is_out_of_audience']]);
        $this->assertSame('Sim', self::cells($this->export($hr))[1][12]);
        $this->assertSame([], $this->get($bia)->body['open_events']);
    }

    /** HR lets Bia in, with a reason only HR reads. Then takes it back, and she is not offered the event any more. */
    public function testLettingOnePersonIn(): void
    {
        $bia = $this->registered('Bia Teste');
        $id = $this->registrationOf($bia);
        $hr = $this->with('volunteer_manager');
        $this->manage($hr, 'event/audience', ['event' => $this->campanha, 'audience' => 'nao_formados']);
        $this->assertRefused(422, 'invalid_fields', $this->manage($hr, 'event/exceptions/add', ['event' => $this->campanha, 'id' => $id, 'reason' => ' ']));
        $added = $this->manage($hr, 'event/exceptions/add', ['event' => $this->campanha, 'id' => $id, 'reason' => 'Combinado com o comitê'])->body['exceptions'];
        $this->assertSame([['Bia Teste', $id, 'Combinado com o comitê']], array_map(static fn(array $e): array => [$e['name'], $e['registration_id'], $e['reason']], $added));
        $this->assertCount(1, $this->get($bia)->body['open_events']);
        $this->assertStringNotContainsString('comitê', (string) json_encode($this->get($bia)->body));

        $this->assertSame([], $this->manage($hr, 'event/exceptions/remove', ['event' => $this->campanha, 'id' => $id])->body['exceptions']);
        $this->assertSame([], $this->get($bia)->body['open_events']);
    }

    /** With 51 people the list has two pages, and the spreadsheet has everybody. */
    public function testTheSpreadsheetIsNotJustTheFirstPage(): void
    {
        $now = self::ABERTA;
        for ($i = 0; $i < 51; $i++) {
            $person = $this->s->pessoas->criar(['nome' => "Pessoa $i"], 'manual');
            $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $person, 'estado' => 'enviada', 'origem' => 'importacao', 'criado_em' => $now]);
        }
        $hr = $this->hr();
        $this->assertCount(50, $this->signups($hr));
        $this->assertSame(1 + 51, substr_count($this->export($hr)->body['content'], "\r\n"));
    }
}
