<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use PHPUnit\Framework\Attributes\Group;

/**
 * What an event still needs before its sign-up opens, and opening and closing
 * it (BAJAAPP-134).
 *
 * THE EVENT is the example one, "Nacional 2099" (InscricaoDbTestCase): today is
 * 10 January 2099, and its sign-up is open from the 8th to the 20th. Most tests
 * first put it back to "rascunho", as an event HR is still preparing.
 *
 * TWO LISTS. "falta" stops the opening. "conferir" does not: HR reads it and
 * decides. $this->sobre() takes only what each line is ABOUT ("datas",
 * "emails"), because the words may be improved without breaking a test.
 */
#[Group('voluntarios')]
final class SituacaoTest extends SelecaoDbTestCase
{
    private function rascunho(): void
    {
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
    }

    /** The one campaign of the event, as the page gets it. */
    private function situacao(): array
    {
        return $this->s->situacao->ler($this->campanha, $this->rh)['campanhas'][0];
    }

    /** @return string[] */
    private function sobre(string $lista): array
    {
        return array_values(array_unique(array_column($this->situacao()[$lista], 'sobre')));
    }

    /** The example event has everything. HR opens it, and it is open. */
    public function testAnEventWithEverythingOpens(): void
    {
        $this->rascunho();
        $c = $this->situacao();
        $this->assertSame([[], true, false], [$c['falta'], $c['pode_abrir'], $c['pode_encerrar']]);
        $this->s->situacao->abrir($this->campanha, $this->rh);
        $c = $this->situacao();
        $this->assertSame(['aberta', false, true], [$c['estado'], $c['pode_abrir'], $c['pode_encerrar']]);
    }

    /** The closing date passed. Sign-up closed by itself, so there is nothing to close: to open it again, HR changes the date. */
    public function testWhatClosedByItsDateIsNotClosedAgain(): void
    {
        $this->assertTrue($this->situacao()['pode_encerrar']);
        $this->clock->moveTo('2099-01-21 08:00:00'); // It closed yesterday.
        $this->assertSame(['aberta', false, false], [$this->situacao()['estado'], $this->situacao()['pode_encerrar'], $this->situacao()['pode_abrir']]);
    }

    /**
     * Without the privacy notice, or after the closing date, nobody could sign
     * up. The page says what is missing, and opening is refused with the same
     * words. Nothing is opened by half.
     */
    public function testWhatIsMissingStopsTheOpening(): void
    {
        $this->rascunho();
        $this->s->campanhas->configurar($this->campanha, 'inscricao', null, null);
        $this->clock->moveTo('2099-01-21 08:00:00'); // It closed yesterday.
        $this->assertSame(['datas', 'privacidade'], $this->sobre('falta'));
        $this->assertFalse($this->situacao()['pode_abrir']);
        $recusa = $this->recusa(Recusado::ESTADO, fn() => $this->s->situacao->abrir($this->campanha, $this->rh));
        foreach (array_column($this->situacao()['falta'], 'texto') as $texto) {
            $this->assertStringContainsString($texto, $recusa->getMessage());
        }
        $this->assertSame('rascunho', $this->situacao()['estado']);
    }

    /**
     * Without an item of the kind "confirmacao" the selection does not run, and
     * without the e-mails of the result it cannot be published. Sign-up does
     * not need them yet: HR is told, and may open.
     */
    public function testWhatIsNeededLaterIsToldAndDoesNotStopTheOpening(): void
    {
        $this->rascunho();
        $this->assertSame([], $this->sobre('conferir'));
        $this->banco->executar("UPDATE voluntario_item SET ativo = 0 WHERE rodada_id = ? AND tipo = 'confirmacao'", [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'resultado_publicado'");
        $this->assertSame(['confirmacao', 'evento', 'emails'], $this->sobre('conferir'));
        $this->assertSame([], $this->sobre('falta'));
        $this->s->situacao->abrir($this->campanha, $this->rh);
        $this->assertSame('aberta', $this->situacao()['estado']);
    }

    /**
     * The event of 2100 is a copy of the one of 2099, and an e-mail says "em
     * março de 2099". HR forgot it. The page says so, until it is corrected.
     */
    public function testATextThatStillSpeaksOfLastYear(): void
    {
        $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Venha ao Nacional 2099', 'Venha! {link} {link_parar}', null, $this->campanha);
        $mais = static fn(string $q) => date('Y-m-d H:i:s', (int) strtotime("$q +364 days"));
        $nova = $this->s->copiaEvento->criar('Nacional 2100', [[
            'campanha_id' => $this->campanha, 'nome' => 'Nacional 2100', 'abre_em' => $mais('2099-01-08 09:00:00'), 'fecha_em' => $mais('2099-01-20 23:59:59'), 'rodadas' => [$this->rodada => ['inicio' => '2100-03-17', 'fim' => '2100-03-20']], 'prazos' => [],
        ]], false, $this->rh)['campanhas'][0];
        $avisos = fn() => array_values(array_filter(array_column($this->s->situacao->ler($nova, $this->rh)['campanhas'][0]['conferir'], 'texto'), static fn(string $t) => str_contains($t, '2099') && str_contains($t, 'Convite')));
        $this->assertCount(1, $avisos());
        $this->s->modelos->salvar('ZZEXEMPLO', 'convite', 'Venha ao Nacional 2100', 'Venha! {link} {link_parar}', null, $nova);
        $this->assertSame([], $avisos());
    }

    /** Closed before its time. Who signed up stays. It can open again, until the result is published. */
    public function testClosingEarlyAndOpeningAgain(): void
    {
        $ana = $this->inscrita('Ana Teste');
        $this->s->situacao->encerrar($this->campanha, $this->rh);
        $this->assertSame(['encerrada', 1], [$this->situacao()['estado'], $this->situacao()['inscritas']]);
        $this->assertSame('inscrito', $this->estado($ana));
        $this->s->situacao->abrir($this->campanha, $this->rh);
        $this->assertSame('aberta', $this->situacao()['estado']);

        $this->s->situacao->encerrar($this->campanha, $this->rh);
        $this->selecionadaAgora($ana);
        $this->assertFalse($this->situacao()['pode_abrir']);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->situacao->abrir($this->campanha, $this->rh));
    }

    private function selecionadaAgora(int $candidatura): void
    {
        foreach (['ELEGIVEL', 'SELECIONADO'] as $estado) {
            $this->s->candidaturas->mudar($candidatura, constant("Baja\\Voluntario\\EstadoCandidatura::$estado"), 'selecao');
        }
        $this->publicar();
    }

    /** "gerente" prepares an event, and does not decide: HR of volunteers opens and closes it. */
    public function testWhoOnlyPreparesDoesNotOpenOrClose(): void
    {
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->situacao->encerrar($this->campanha, $this->gerente));
        $this->rascunho();
        $c = $this->s->situacao->ler($this->campanha, $this->gerente)['campanhas'][0];
        $this->assertSame([[], true, false], [$c['falta'], $c['pode_mudar'], $c['pode_abrir']]);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->situacao->abrir($this->campanha, $this->gerente));
    }
}
