<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Voluntario\EstadoCandidatura;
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

    private function export(Caller $hr, array $filters = []): Answer
    {
        return $this->manage($hr, 'event/signups/export', ['event' => $this->campanha, 'filters' => (object) $filters]);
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
        $this->assertSame(['Ana Teste', 'enviada', 'em_analise', $this->registrationOf($ana), null], [$line['name'], $line['state'], $line['registration'], $line['registration_id'], $line['rank']]);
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
    }

    /** Two people, one of them only on the 20th. A day counts whoever can work at some time of it. */
    public function testHowManyPerDayAndRank(): void
    {
        $this->signedUp('Ana Teste');
        [$round] = $this->get($this->hr(), "manage/volunteers/event/totals?prog=ZZEXEMPLO&event={$this->campanha}")->body['rounds'];
        $days = array_column($round['days'], 'people', 'day');
        $this->assertSame([1, 0, 1], [$round['people'], $days['2099-03-18'], $days['2099-03-20']]);
        $this->assertSame([['code' => null, 'name' => null, 'people' => 1]], $round['by_rank'], 'she has no rank until HR approves her');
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

        // Three hours later nothing was sent: the page can say since when.
        $this->assertNotNull($event['queue']['late_since']);
        $this->esvaziarFila();
        $event = $this->get($this->hr(), "manage/volunteers/event?prog=ZZEXEMPLO&event={$this->campanha}")->body;
        $this->assertSame([1, 0, null], [array_column($event['emails'], null, 'kind')['inscricao_recebida']['sent'], $event['queue']['waiting'], $event['queue']['late_since']]);
    }

    /**
     * The spreadsheet. Ana has a CPF, a diet, an e-mail and a telephone on
     * file, and none of the four is in it: files are copied, and forgotten in
     * folders. Each person who downloads gets what the list shows.
     */
    public function testTheSpreadsheetHasNothingRestricted(): void
    {
        $ana = $this->newcomer('Ana Teste');
        $this->sendForm($ana, 'registration', self::doCadastro(['tem-cpf' => true, 'cpf' => self::cpf('123123123')]));
        $signup = $this->sendForm($ana, 'signup?event=' . self::EVENT, self::respostas());
        $this->assertSame(200, $signup->status, (string) json_encode($signup->body));
        $file = $this->export($this->hr())->body;
        $this->assertSame('inscricoes-exemplo-2099-2099-01-10.csv', $file['file_name']);
        $lines = array_map(static fn(string $l): array => str_getcsv($l, ';', '"', ''), explode("\r\n", trim(substr($file['content'], 3))));
        $this->assertSame(['Nome', 'Apelido', 'Cargo', 'Cadastro', 'Inscrição', 'Enviada em', 'Parte do evento', 'Situação', 'Disponibilidade', 'Observações', 'Preferências'], $lines[0]);
        $this->assertSame(['Ana Teste', 'Em análise', 'Inscrito', '20/03 12:00 às 24:00'], [$lines[1][0], $lines[1][3], $lines[1][7], $lines[1][8]]);
        $cpf = self::cpf('123123123');
        foreach ([$cpf, substr($cpf, -3), '91111', '@exemplo.invalid'] as $secret) {
            $this->assertStringNotContainsString($secret, $file['content']);
        }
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
