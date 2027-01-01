<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\Group;

/**
 * Signing up (BAJAAPP-119). InscricaoDbTestCase explains the campaign.
 *
 * respostas() is the form answered as Ana would: she can work on Saturday from noon, and prefers "projeto", then "final".
 */
#[Group('voluntarios')]
final class InscricoesTest extends InscricaoDbTestCase
{
    /** @return array<string, string> question => error */
    private function erros(callable $acao): array
    {
        try {
            $acao();
        } catch (RespostasInvalidas $e) {
            return $e->erros;
        }
        return [];
    }

    /**
     * What the page gets to show, before anybody answers: the open rounds as
     * options, and the round's activities by their full names. "Tenda 1"
     * and "Transmissão ao vivo" have "Aparece na inscrição" off in the
     * example, so nobody can choose them. Somebody may still be allocated
     * there, and then reads that name: see EnviosAlocacaoTest.
     */
    public function testTheFormAsShown(): void
    {
        $tela = $this->s->inscricoes->formulario($this->campanha, $this->novata('Ana Teste'));
        $perguntas = array_merge(...array_column($tela['formulario']['secoes'], 'perguntas'));
        $porCodigo = array_column($perguntas, null, 'codigo');
        $this->assertSame([['codigo' => 'presencial', 'rotulo' => 'Competição']], $porCodigo['rodadas']['opcoes']);
        $this->assertSame(['seguranca' => 'Segurança', 'projeto' => 'Projeto', 'projeto-suspensao' => 'Projeto › Suspensão', 'final' => 'Final'], array_column($porCodigo['preferencia']['opcoes'], 'rotulo', 'codigo'));
        $this->assertSame(['2099-03-18', '2099-03-21'], [$porCodigo['quando']['primeiro_dia'], $porCodigo['quando']['ultimo_dia']]);
        $this->assertSame('https://exemplo.invalid/privacidade', $tela['privacidade']['endereco']);
    }

    /**
     * "APARECE NA INSCRIÇÃO" DECIDES WHAT THE FORM OFFERS, and nothing else
     * does. HR turns it on for "Transmissão ao vivo", and it is there. HR
     * turns it off for Final, and Final is gone. Nobody may choose what the
     * form does not offer, also by writing it by hand.
     */
    public function testTheFormOffersOnlyWhatAppearsAtSignUp(): void
    {
        $ana = $this->novata('Ana Teste');
        $oferece = function () use ($ana): array {
            $secoes = $this->s->inscricoes->formulario($this->campanha, $ana)['formulario']['secoes'];
            return array_column(array_column(array_merge(...array_column($secoes, 'perguntas')), null, 'codigo')['preferencia']['opcoes'], 'codigo');
        };
        $this->assertSame(['seguranca', 'projeto', 'projeto-suspensao', 'final'], $oferece());
        $this->assertNotSame([], $this->erros(fn() => $this->inscrever($ana, ['preferencia' => ['transmissao']])));
        $mostrar = fn(string $codigo, int $sim) => $this->banco->executar('UPDATE voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) SET a.mostrar_ao_voluntario = ? WHERE a.rodada_id = ? AND k.codigo = ?', [$sim, $this->rodada, $codigo]);
        $mostrar('transmissao', 1);
        $mostrar('final', 0);
        $this->assertSame(['seguranca', 'projeto', 'projeto-suspensao', 'transmissao'], $oferece());
    }

    /**
     * Ana signs up. Everything is where the next stages will look for it: a
     * candidacy, her days, her order, the notice (once with the profile, once
     * with the sign-up) and the agreement with their
     * versions, and one e-mail. No login is created.
     */
    public function testSigningUp(): void
    {
        $logins = $this->quantas('user');
        $ana = $this->novata('Ana Teste');
        $candidatura = $this->inscrever($ana);

        $this->assertSame('inscrito', $this->estado($candidatura));
        $this->assertSame([['inicio' => '2099-03-20 12:00:00', 'fim' => '2099-03-21 00:00:00', 'nota' => null]], $this->s->candidaturas->disponibilidade($candidatura)->periodos);
        $this->assertSame(['projeto', 'final'], $this->banco->coluna('SELECT k.codigo FROM voluntario_preferencia p JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE p.candidatura_id = ? ORDER BY p.ordem', [$candidatura]));
        $this->assertSame([['privacidade', '2098-12-01', 'ciencia'], ['privacidade', '2098-12-01', 'ciencia'], ['compromisso', '1', 'aceite'], ['regras-voluntarios', '1', 'aceite']], array_map('array_values', $this->banco->linhas('SELECT t.codigo, t.versao, a.tipo FROM voluntario_aceite a JOIN voluntario_texto t USING (texto_id) WHERE a.pessoa_id = ? ORDER BY a.tipo DESC, t.codigo', [$ana])));
        $this->assertSame($logins, $this->quantas('user'));

        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertSame('Recebemos sua inscrição: Nacional 2099', $this->carteiro->enviados[0]['assunto']);
        $this->assertStringContainsString("Olá, Ana Teste!\n\nRecebemos sua inscrição para:\n- Competição\n", $this->carteiro->enviados[0]['corpo']);
        $this->assertSame(['nome' => 'Voluntários (exemplo)', 'responder_a' => 'voluntarios@exemplo.invalid'], $this->carteiro->enviados[0]['remetente']);
    }

    /**
     * Ana changes her mind the next day. The new answers replace the old
     * ones, and what she sent first is still on record.
     * One candidacy, and no second e-mail.
     */
    public function testChangingAnswers(): void
    {
        $ana = $this->novata('Ana Teste');
        $candidatura = $this->inscrever($ana);
        $this->esvaziarFila();
        $this->clock->moveTo('2099-01-11 10:00:00');
        $this->assertSame($candidatura, $this->inscrever($ana, ['preferencia' => ['final'], 'quando' => ['periodos' => [['inicio' => '2099-03-18 00:00', 'fim' => '2099-03-22 00:00']]]]));

        $this->assertSame(1, $this->quantas('voluntario_preferencia', "candidatura_id = $candidatura"));
        $this->assertTrue($this->s->candidaturas->disponibilidade($candidatura)->cobre('2099-03-18 08:00', '2099-03-21 18:00'));
        $this->assertSame(2, $this->quantas('voluntario_envio'));
        $this->assertSame([], $this->enviarFila());
    }

    /** Ana comes back to change a day and finds what she chose. "I agree" is never filled in for her. */
    public function testTheFormComesFilledIn(): void
    {
        $ana = $this->pronta('Ana Teste');
        $this->assertSame([], $this->s->inscricoes->formulario($this->campanha, $ana)['valores']);
        $this->inscrever($ana, ['observacoes' => 'Chego tarde']);
        $tela = $this->s->inscricoes->formulario($this->campanha, $ana);
        $this->assertSame(['rodadas', 'quando', 'preferencia', 'observacoes'], array_keys($tela['valores']));
        $this->assertSame(['projeto', 'final'], $tela['valores']['preferencia']);

        // What the page got can be sent back as it is.
        $enviar = fn(array $mais) => $this->s->inscricoes->inscrever($this->campanha, $ana, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $tela['valores'] + $mais, null);
        $this->assertSame(['compromisso'], array_keys($this->erros(fn() => $enviar([]))));
        $enviar(['compromisso' => true]);
        $this->assertSame([['inicio' => '2099-03-20 12:00:00', 'fim' => '2099-03-21 00:00:00', 'nota' => null]], $this->s->candidaturas->disponibilidade($this->candidatura($ana))->periodos);
    }

    /** The first page, with no login: the campaign, and the rounds that are open, with dates. The event's name appears once it is linked. */
    public function testOpenCampaigns(): void
    {
        $this->s->rodadas->salvarRodada($this->campanha, 'fechada', ['nome' => 'Rodada fechada', 'conclusao' => 'entrega', 'inicio' => '2099-02-01', 'fim' => '2099-02-10'], null);
        [$aberta] = $this->s->campanhas->abertas('ZZEXEMPLO');
        $this->assertSame('exemplo-2099', $aberta['codigo']);
        $this->assertSame([['rodada_id' => $this->rodada, 'codigo' => 'presencial', 'nome' => 'Competição', 'conclusao' => 'presenca', 'inicio' => '2099-03-18', 'fim' => '2099-03-21', 'evento' => 'Evento de teste']], $aberta['rodadas']);
        $this->clock->moveTo('2099-01-21 00:00:00');
        $this->assertSame([], $this->s->campanhas->abertas('ZZEXEMPLO'));
    }

    /** Some typing, saved as a draft: not a sign-up yet, no candidacy, no e-mail. Sending it replaces the draft. */
    public function testADraft(): void
    {
        $ana = $this->novata('Ana Teste');
        $primeiro = $this->s->inscricoes->salvarRascunho($this->campanha, $ana, ['observacoes' => 'Chego'], null)['envio_id'];
        $this->s->inscricoes->salvarRascunho($this->campanha, $ana, ['observacoes' => 'Chego tarde', 'rodadas' => ['presencial'], 'preferencia' => ['final']], $primeiro);
        $i = $this->s->inscricoes->ler($this->campanha, $ana);
        $this->assertSame(['rascunho', []], [$i['estado'], $i['candidaturas']]);
        $this->assertSame(['rodadas' => [['codigo' => 'presencial', 'rotulo' => 'Competição']], 'preferencia' => [['codigo' => 'final', 'rotulo' => 'Final']], 'observacoes' => 'Chego tarde'], array_column($this->s->envios->ler((int) $i['envio']['envio_id']), 'valor', 'codigo'));
        $this->assertSame([], $this->enviarFila());

        $this->inscrever($ana);
        $this->assertSame(['enviado'], $this->banco->coluna('SELECT estado FROM voluntario_envio'));
    }

    /** One wrong answer, and nothing at all is saved. The error says which question. */
    public function testAWrongAnswerSavesNothing(): void
    {
        $ana = $this->pronta('Ana Teste');
        $this->assertSame(['preferencia'], array_keys($this->erros(fn() => $this->inscrever($ana, ['preferencia' => ['nao-existe']]))));
        $this->assertSame(['rodadas'], array_keys($this->erros(fn() => $this->inscrever($ana, ['rodadas' => null, 'quando' => null, 'preferencia' => null]))));
        $this->assertSame([0, 0, 0], [$this->quantas('voluntario_inscricao'), $this->quantas('voluntario_envio'), $this->quantas('voluntario_email')]);
    }

    /** Open from 8 January 09:00 to 20 January 23:59:59. HR can also close it before. */
    public function testOnlyWhileOpen(): void
    {
        $ana = $this->novata('Ana Teste');
        foreach (['2099-01-08 08:59:59' => false, '2099-01-08 09:00:00' => true, '2099-01-20 23:59:59' => true, '2099-01-21 00:00:00' => false] as $quando => $aberta) {
            $this->clock->moveTo($quando);
            $aberta ? $this->inscrever($ana) : $this->recusa(Recusado::FECHADA, fn() => $this->inscrever($ana));
        }
        $this->clock->moveTo(self::ABERTA);
        $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', null);
        $this->recusa(Recusado::FECHADA, fn() => $this->s->inscricoes->salvarRascunho($this->campanha, $ana, [], null));
    }

    /** HR published another version of the form, or of the privacy notice, while Ana was typing: she is told to look again. */
    public function testTheFormChangedMeanwhile(): void
    {
        $ana = $this->pronta('Ana Teste');
        $tela = $this->s->inscricoes->formulario($this->campanha, $ana);
        $enviar = fn(int $versao, int $privacidade) => $this->s->inscricoes->inscrever($this->campanha, $ana, $versao, $privacidade, self::respostas(), null, (int) $tela['regras']['texto_id']);
        $this->recusa(Recusado::ESTADO, fn() => $enviar($tela['formulario']['versao_id'] - 1, (int) $tela['privacidade']['texto_id']));
        $this->recusa(Recusado::ESTADO, fn() => $enviar($tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'] + 1));
        $enviar($tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id']);
    }

    /**
     * Ana signs up and leaves before the e-mails go. "We got your sign-up to:"
     * with nothing after it would only confuse her, so it does not go. If she
     * comes back, she gets it, once.
     */
    public function testNoEmailAboutASignUpTheyLeft(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->inscrever($ana);
        $this->s->inscricoes->cancelar($this->campanha, $ana, null);
        $this->assertSame(['cancelado' => 1], $this->enviarFila());
        $this->assertSame([], $this->carteiro->enviados);

        $this->inscrever($ana);
        $this->assertSame(['enviado' => 1], $this->enviarFila());
        $this->assertStringContainsString("- Competição\n", $this->carteiro->enviados[0]['corpo']);
        $this->inscrever($ana, ['observacoes' => 'Chego tarde']);
        $this->assertSame([], $this->enviarFila());
    }

    /** Leaving, before and after being selected; signing up again while it is open. Every step is written down, with who and why. */
    public function testLeavingAndComingBack(): void
    {
        $ana = $this->novata('Ana Teste');
        $candidatura = $this->inscrever($ana);
        $this->s->inscricoes->cancelar($this->campanha, $ana, 'Prova no mesmo dia');
        $this->assertSame(['cancelada', 'desistiu'], [$this->s->inscricoes->ler($this->campanha, $ana)['estado'], $this->estado($candidatura)]);
        $this->clock->moveTo('2099-01-12 10:00:00');
        $this->assertSame($candidatura, $this->inscrever($ana));
        $rh = $this->user('rh');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'rh', 'Conferido', $rh);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->clock->moveTo('2099-02-20 10:00:00'); // Sign-up is long closed; leaving still works.
        $this->s->inscricoes->desistir($candidatura, $ana);

        $this->assertSame([
            [null, 'inscrito', 'pessoa', null, null, '2099-01-10 10:00:00'],
            ['inscrito', 'desistiu', 'pessoa', 'Prova no mesmo dia', null, '2099-01-10 10:00:00'],
            ['desistiu', 'inscrito', 'pessoa', null, null, '2099-01-12 10:00:00'],
            ['inscrito', 'elegivel', 'rh', 'Conferido', $rh, '2099-01-12 10:00:00'],
            ['elegivel', 'selecionado', 'selecao', null, null, '2099-01-12 10:00:00'],
            ['selecionado', 'desistiu', 'pessoa', null, null, '2099-02-20 10:00:00'],
        ], array_map('array_values', $this->banco->linhas('SELECT de, para, origem, motivo, autor_id, criado_em FROM voluntario_candidatura_mudanca WHERE candidatura_id = ? ORDER BY mudanca_id', [$candidatura])));
    }

    /** Bia types the number of Ana's candidacy into the address. The answer is the same as for a number that does not exist. */
    public function testSomebodyElsesCandidacy(): void
    {
        $deAna = $this->inscrever($this->novata('Ana Teste'));
        $bia = $this->novata('Bia Teste');
        $alheia = $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->inscricoes->desistir($deAna, $bia));
        $inexistente = $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->inscricoes->desistir(999999999, $bia));
        $this->assertSame($inexistente->getMessage(), $alheia->getMessage());
        $this->assertSame('inscrito', $this->estado($deAna));
        $this->assertNull($this->s->inscricoes->ler($this->campanha, $bia));
    }

    /**
     * Every one of the 14 x 14 changes, tried for real by the selection. Only
     * the ones in EstadoCandidatura go through, and "delivered" only fits a
     * round of reports, which this one is not.
     */
    public function testEveryChangeOfState(): void
    {
        $candidatura = $this->inscrever($this->novata('Ana Teste'));
        $rh = $this->user('rh');
        foreach (EstadoCandidatura::cases() as $de) {
            foreach (EstadoCandidatura::cases() as $para) {
                $this->banco->executar('UPDATE voluntario_candidatura SET estado = ? WHERE candidatura_id = ?', [$de->value, $candidatura]);
                $origem = $para === EstadoCandidatura::RECUSADO ? 'rh' : 'selecao'; // Refusing is never the selection's.
                $pode = in_array($para, $de->seguintes(), true) && !in_array($para->value, ['entregue', 'entregue_atrasado', 'nao_entregue'], true);
                if ($pode) {
                    $this->assertTrue($this->s->candidaturas->mudar($candidatura, $para, $origem, 'Teste', $rh));
                } elseif ($de === $para) {
                    $this->assertFalse($this->s->candidaturas->mudar($candidatura, $para, $origem, 'Teste', $rh));
                } else {
                    $this->recusa(Recusado::ESTADO, fn() => $this->s->candidaturas->mudar($candidatura, $para, $origem, 'Teste', $rh));
                }
                $this->assertSame($pode ? $para->value : $de->value, $this->estado($candidatura));
            }
        }
    }

    /** Volunteers cannot select themselves; HR has to say why; nobody is selected for a round with no event. */
    public function testWhoMayChangeAState(): void
    {
        $candidatura = $this->inscrever($this->novata('Ana Teste'));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'pessoa'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'rh', ' '));
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->banco->executar('UPDATE voluntario_rodada SET evento_id = NULL WHERE rodada_id = ?', [$this->rodada]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao'));
    }

    /** HR joined two records of Ana. Whichever one a page has, it finds the sign-up made with the other. */
    public function testJoinedRecords(): void
    {
        [$ana, $repetida] = [$this->novata('Ana Teste'), $this->pessoa('Ana T.')];
        $candidatura = $this->inscrever($ana);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $repetida]);
        $this->assertSame($candidatura, $this->inscrever($repetida));
        $this->assertSame(1, $this->quantas('voluntario_inscricao'));
    }

    /** What is missing is told to HR in a list when they open the campaign, all at once. */
    public function testACampaignThatIsNotReady(): void
    {
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $this->s->campanhas->mudarEstadoDaRodada($this->rodada, 'encerrada', null);
        $this->banco->executar("DELETE FROM voluntario_email_modelo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'lembrete'");
        $this->banco->executar('UPDATE voluntario_campanha SET privacidade_texto_id = NULL WHERE campanha_id = ?', [$this->campanha]);
        $mensagem = $this->recusa(Recusado::ESTADO, fn() => $this->s->campanhas->mudarEstado($this->campanha, 'aberta', null))->getMessage();
        foreach (['privacidade', 'Nenhuma rodada está aberta', 'lembrete'] as $falta) {
            $this->assertStringContainsString($falta, $mensagem);
        }
        $this->recusa(Recusado::FECHADA, fn() => $this->s->inscricoes->formulario($this->campanha, $this->novata('Ana Teste')));
    }

    /** Loading the same example again changes nothing, so HR can fix a line and load the whole file. */
    public function testLoadingTheFileTwice(): void
    {
        $fotografar = fn() => array_map(fn(string $t) => $this->banco->linhas("SELECT * FROM $t"), ['voluntario_formulario_versao', 'voluntario_pergunta', 'voluntario_item', 'voluntario_texto', 'voluntario_email_modelo', 'voluntario_campanha', 'voluntario_rodada', 'voluntario_programa']);
        $antes = $fotografar();
        $this->clock->moveTo('2099-01-11 10:00:00');
        $this->carregar(self::exemplo('inscricao.json'));
        $this->assertSame($antes, $fotografar());
    }

    /**
     * Sign-up closed on 20 January. Ana looks at her page in February: her
     * sign-up is still there, and stays until the last day of the event, 21
     * March. The next day it is gone. Nothing says that she was selected
     * before HR publishes the result.
     */
    public function testMySignUpsStayAfterSignUpCloses(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->assertSame([], $this->s->inscricoes->minhas($ana));
        $candidatura = $this->inscrever($ana);
        [$aberta] = $this->s->inscricoes->minhas($ana);
        $this->assertSame([$this->campanha, 'exemplo-2099', 'Nacional 2099', 'ZZEXEMPLO', '2099-01-20 23:59:59', true, 'enviada'], [$aberta['campanha_id'], $aberta['codigo'], $aberta['nome'], $aberta['programa_id'], $aberta['fecha_em'], $aberta['recebendo'], $aberta['estado']]);
        $this->assertSame([[
            'candidatura_id' => $candidatura, 'rodada_id' => $this->rodada, 'codigo' => 'presencial', 'nome' => 'Competição', 'estado' => 'inscrito', 'rotulo' => $aberta['candidaturas'][0]['rotulo'], 'contato' => null,
            'inicio' => '2099-03-18', 'fim' => '2099-03-21', 'conclusao' => 'presenca', 'evento' => 'Evento de teste', 'explicacao' => null,
        ]], $aberta['candidaturas']);
        $this->assertArrayNotHasKey('envio', $aberta);

        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        $this->clock->moveTo('2099-02-05 10:00:00');
        $this->assertSame([['recebendo' => false] + $aberta], array_map(static fn(array $i) => ['recebendo' => $i['recebendo']] + $i, $this->s->inscricoes->minhas($ana)));
        $this->publicar();
        $this->assertSame('selecionado', $this->s->inscricoes->minhas($ana)[0]['candidaturas'][0]['estado']);

        $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', null);
        $this->clock->moveTo('2099-03-21 23:00:00');
        $this->assertCount(1, $this->s->inscricoes->minhas($ana), 'HR closing it by hand changes nothing, and the last day still counts');
        $this->clock->moveTo('2099-03-22 00:00:00');
        $this->assertSame([], $this->s->inscricoes->minhas($ana));
    }

    /**
     * Ana signed up to two events, on two records that HR joined later. Bia
     * only began the form. Hers is on her page while she can still send it.
     * Nobody sees what is not theirs.
     */
    public function testMySignUpsInSeveralEvents(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->inscrever($ana);
        $regional = $this->s->rodadas->salvarCampanha('ZZEXEMPLO', 'zz-regional', 'Regional 2099', null, null, null);
        $dia = $this->s->rodadas->salvarRodada($regional, 'dia', ['nome' => 'Dia da prova', 'conclusao' => 'presenca', 'inicio' => '2099-02-14', 'fim' => '2099-02-14'], null);
        $outra = $this->pessoa('Ana Teste');
        $this->s->candidaturas->importar($outra, $dia, EstadoCandidatura::INSCRITO, null);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $outra]);
        $this->assertSame(['zz-regional', 'exemplo-2099'], array_column($this->s->inscricoes->minhas($ana), 'codigo'), 'in the order they happen');
        $this->assertNull($this->s->inscricoes->minhas($ana)[0]['candidaturas'][0]['evento'], 'HR has not linked this one to an event yet');

        $bia = $this->novata('Bia Teste');
        $this->s->inscricoes->salvarRascunho($this->campanha, $bia, ['observacoes' => 'Chego'], null);
        $this->assertSame([['exemplo-2099', 'rascunho', []]], array_map(static fn(array $i) => [$i['codigo'], $i['estado'], $i['candidaturas']], $this->s->inscricoes->minhas($bia)));
        $this->s->inscricoes->cancelar($this->campanha, $ana);
        $this->clock->moveTo('2099-02-15 10:00:00');
        $this->assertSame([], $this->s->inscricoes->minhas($bia));
        $this->assertSame([['exemplo-2099', 'cancelada']], array_map(static fn(array $i) => [$i['codigo'], $i['estado']], $this->s->inscricoes->minhas($ana)));
    }

    /** What the person reads when something is no longer possible has no name of an internal state in it. */
    public function testWhatTheyReadWhenItIsTooLate(): void
    {
        $candidatura = $this->selecionada('Ana Teste');
        $ana = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Ana Teste'");
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::DESISTIU, 'pessoa');
        $this->assertSame('Este item é só para quem tem lugar no evento.', $this->recusa(Recusado::ESTADO, fn() => $this->s->itens->confirmar($this->item('confirmar'), $candidatura))->getMessage());
        $this->banco->executar("UPDATE voluntario_candidatura SET estado = 'presente' WHERE candidatura_id = ?", [$candidatura]);
        $frases = [$this->recusa(Recusado::ESTADO, fn() => $this->s->inscricoes->desistir($candidatura, $ana))->getMessage()];
        $outra = $this->s->rodadas->salvarRodada($this->campanha, 'outra', ['nome' => 'Outra parte', 'conclusao' => 'entrega', 'inicio' => '2099-02-01', 'fim' => '2099-02-10'], null);
        $this->s->campanhas->mudarEstadoDaRodada($outra, 'aberta', null);
        $frases[] = $this->recusa(Recusado::ESTADO, fn() => $this->inscrever($ana, ['rodadas' => ['outra'], 'quando' => null, 'preferencia' => null]))->getMessage();
        foreach ($frases as $frase) {
            $this->assertStringContainsString('já terminou', $frase);
            $this->assertDoesNotMatchRegularExpression('/rodada|presente|desistiu/', $frase);
        }
    }
}
