<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Signing up to an event in one page (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * We already know the person, so the page asks only what belongs to this
 * event: the days, the preferences, whether the answer about teams is still
 * true, and the commitment. What makes that safe is tested here: nobody gets
 * in with a profile that has holes, and nobody is in two places on one day.
 */
#[Group('voluntarios')]
final class InscreverTest extends InscricaoDbTestCase
{
    /** Ana's profile is complete. One page, one button, and the e-mail goes. */
    public function testOnePageIsEnough(): void
    {
        $ana = $this->pronta('Ana Teste');
        $tela = $this->s->inscricoes->formulario($this->campanha, $ana);
        $this->assertSame([[], false], [$tela['faltas'], $tela['equipes']['tem_vinculo']]);

        $candidatura = $this->inscreverPelaPagina($ana);

        $this->assertSame('inscrito', $this->estado($candidatura));
        $this->assertSame(['enviada', self::ABERTA], array_values($this->banco->linha('SELECT estado, equipes_confirmada_em FROM voluntario_inscricao WHERE pessoa_id = ?', [$ana])));
        $this->assertSame(1, $this->quantas('pessoa_relacao_equipe', "pessoa_id = $ana"), '"Continua igual" is not a new answer for HR.');
        $this->enviarFila();
        $this->assertCount(1, $this->carteiro->enviados);
    }

    /** Somebody who never asked to be a volunteer, or whom HR refused, cannot sign up. */
    public function testItNeedsAVolunteer(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->s->historicoProprio->nuncaParticipei($ana, 'ZZEXEMPLO', true);
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana));

        $bruno = $this->pronta('Bruno Teste');
        $id = (int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$bruno]);
        $this->s->analiseCadastros->recusar($id, 'Nota.', 'Neste ano não.', $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO')));
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($bruno));
        $this->assertSame(0, $this->quantas('voluntario_inscricao'));
    }

    /** Before the first sign-up she adds an event or ticks "Nunca participei". It is asked once, and not when she becomes a volunteer. */
    public function testTheHistoryIsAskedOnce(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->pedirParaSer($ana);

        $faltas = $this->s->inscricoes->formulario($this->campanha, $ana)['faltas'];
        $this->assertSame([['historico', 'fatos', 'falta']], array_map(static fn(array $f) => [$f['cartao'], $f['campo'], $f['motivo']], $faltas));
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana));
        $this->assertNull($this->s->inscricoes->ler($this->campanha, $ana), 'Refused, and nothing was left behind.');

        $this->s->historicoProprio->nuncaParticipei($ana, 'ZZEXEMPLO', true);
        $this->inscreverPelaPagina($ana);
        $outra = $this->outraCampanha('exemplo-b', 'todos', [], '2099-05-01', '2099-05-03');
        $this->assertSame([], $this->s->inscricoes->formulario($outra, $ana)['faltas']);
    }

    /**
     * A program may have rules for its volunteers: a title, a text and a link,
     * shown at sign-up. Without them in the file there is nothing to show, and
     * people sign up all the same. A text without a link, or a link without a
     * text, is refused when the file is loaded.
     */
    public function testTheRulesForVolunteers(): void
    {
        $ana = $this->pronta('Ana Teste');
        $regras = fn(): ?array => $this->s->inscricoes->formulario($this->campanha, $ana)['regras'];
        $this->assertSame(
            ['regras-voluntarios', '1', 'Regras para voluntários', 'https://exemplo.invalid/regras', 'Leia as regras antes de se inscrever. (Texto de exemplo.)'],
            array_map(static fn(string $c) => $regras()[$c], ['codigo', 'versao', 'titulo', 'endereco', 'corpo'])
        );
        $arquivo = static fn(?string $codigo, array $texto = []): array => ['programa' => 'ZZEXEMPLO', 'cadastro' => ['privacidade' => 'privacidade'] + ($codigo === null ? [] : ['regras' => $codigo])]
            + ($texto === [] ? [] : ['textos' => [$texto + ['codigo' => $codigo, 'versao' => '1', 'titulo' => 'Regras']]]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->carregar($arquivo('so-corpo', ['corpo' => 'Texto'])));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->carregar($arquivo('privacidade')));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->carregar($arquivo('sem-https', ['corpo' => 'Texto', 'endereco' => 'http://exemplo.invalid/'])));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->carregar($arquivo('nao-existe')));
        $this->assertSame('regras-voluntarios', $regras()['codigo'], 'A refused file changes nothing.');

        $this->carregar($arquivo(null));
        $this->assertNull($regras());
        $this->inscreverPelaPagina($ana);
    }

    /**
     * Ana has to agree with the rules to send her registration. She forgets
     * the tick, and is told together with what else is wrong. Once she has
     * agreed, nobody asks again: not when she signs up, and not when she
     * corrects her answers, until HR publishes other rules.
     *
     * Bia has the page open at that moment, with the old ones. Her tick was
     * for a text that is not the rules any more, so she has to read again.
     */
    public function testTheRulesAreAcceptedOnceForEachVersion(): void
    {
        [$ana, $bia] = [$this->novata('Ana Teste'), $this->novata('Bia Teste')];
        $regras = fn(int $quem): array => $this->s->voluntariado->situacao($quem, 'ZZEXEMPLO')['regras'];
        $marcou = static fn(array $r): array => [$r['versao'], $r['aceita'], $r['mudaram']];
        $primeira = (int) $regras($ana)['texto_id'];
        $this->assertSame(['1', false, false], $marcou($regras($ana)));

        $pedir = fn(int $quem, ?int $regrasId, ?string $motivacao = null): array => $this->s->voluntariado->pedir($quem, 'ZZEXEMPLO', $this->aviso($quem), [], $motivacao, $regrasId);
        $erros = $this->errosDe(fn() => $pedir($ana, null, str_repeat('a', 1001)));
        $this->assertSame([true, true], [isset($erros['regras']), isset($erros['motivacao'])], 'Everything that is missing is told at once.');
        $this->assertSame(0, $this->quantas('voluntario_aceite', "tipo = 'aceite'"), 'Nothing was saved.');
        $this->completar($ana);
        $this->assertSame(['1', true, false], $marcou($regras($ana)));

        $enviar = function (int $quem, ?int $regrasId): void {
            $tela = $this->s->inscricoes->formulario($this->campanha, $quem);
            $this->s->inscricoes->inscrever($this->campanha, $quem, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], self::respostas(), null, $regrasId);
        };
        $enviar($ana, null);
        $enviar($ana, $primeira);
        $this->assertSame(1, $this->quantas('voluntario_aceite', "pessoa_id = $ana AND texto_id = $primeira"));

        $this->outrasRegras();
        $this->assertSame([['2', false, true], ['2', false, false]], [$marcou($regras($ana)), $marcou($regras($bia))], 'They changed for Ana. For Bia they are the first ones.');
        $this->recusa(Recusado::ESTADO, fn() => $pedir($bia, $primeira));
        $this->assertSame('em_analise', $this->cadastroDe($ana)['estado']);
        $this->assertSame(['regras'], array_keys($this->errosDe(fn() => $enviar($ana, null))));
        $enviar($ana, (int) $regras($ana)['texto_id']);
        $this->assertSame(['2', true, false], $marcou($regras($ana)));
        $this->assertSame(['1', '2'], $this->banco->coluna("SELECT t.versao FROM voluntario_aceite a JOIN voluntario_texto t USING (texto_id) WHERE a.pessoa_id = ? AND t.codigo = 'regras-voluntarios' ORDER BY a.aceite_id", [$ana]), 'What she accepted before stays on record.');

        // HR joins her two records. What she accepted on the other one is still hers.
        $outra = $this->novata('Ana Outra');
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$outra, $ana]);
        $this->novaRequisicao();
        $this->assertSame(['2', true, false], $marcou($regras($outra)));
    }

    /**
     * New rules take nothing away. Ana was approved and signed up under the
     * old ones: she keeps both, and can still leave. HR asks Bia for more
     * information, and she is asked about the new rules when she sends it.
     */
    public function testNewRulesTakeNothingAway(): void
    {
        [$ana, $bia] = [$this->pronta('Ana Teste'), $this->pronta('Bia Teste')];
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->s->analiseCadastros->aprovar((int) $this->cadastroDe($ana)['cadastro_id'], (int) $this->banco->valor("SELECT cargo_id FROM cargo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'juiz'"), $rh, semCpf: true);
        $candidatura = $this->inscreverPelaPagina($ana);
        $this->s->analiseCadastros->pedirInformacao((int) $this->cadastroDe($bia)['cadastro_id'], 'Falta algo', $rh);

        $this->outrasRegras();

        $this->assertSame(['aprovado', 'inscrito'], [$this->cadastroDe($ana)['estado'], $this->estado($candidatura)]);
        $this->s->inscricoes->cancelar($this->campanha, $ana, null);
        $pedir = fn(?int $regrasId): array => $this->s->voluntariado->pedir($bia, 'ZZEXEMPLO', $this->aviso($bia), [], null, $regrasId);
        $this->assertSame(['regras'], array_keys($this->errosDe(fn() => $pedir(null))));
        $this->assertSame('em_analise', $pedir((int) $this->s->programas->regras('ZZEXEMPLO')['texto_id'])['estado']);
    }

    /** HR publishes another version of the rules. */
    private function outrasRegras(): void
    {
        $this->carregar(['programa' => 'ZZEXEMPLO', 'cadastro' => ['privacidade' => 'privacidade', 'regras' => 'regras-voluntarios'],
            'textos' => [['codigo' => 'regras-voluntarios', 'versao' => '2', 'titulo' => 'Regras', 'corpo' => 'Outras.', 'endereco' => 'https://exemplo.invalid/regras-2']]]);
    }

    /** "Mudou": the new words go to HR. An empty answer is told together with what else is wrong. */
    public function testTheAnswerAboutTeamsChanged(): void
    {
        $ana = $this->pronta('Ana Teste');

        $erros = $this->errosDe(fn() => $this->inscreverPelaPagina($ana, null, ' ', ['compromisso' => null]));
        $this->assertSame(['equipes', 'compromisso'], array_keys($erros));

        $this->inscreverPelaPagina($ana, null, 'Entrei na equipe Exemplo.');
        $this->assertSame('Entrei na equipe Exemplo.', $this->s->perfil->cartao($ana, 'ZZEXEMPLO', 'equipes')['dados']['texto']);
        $this->assertSame(1, $this->quantas('pessoa_relacao_equipe', "pessoa_id = $ana"), 'HR had not read the first one, so there is one answer to read, and not two.');
    }

    /** An import approved her, and she never filled in anything here. Signing up is the first thing she does herself, and it is written down. */
    public function testSomebodyFromAnImport(): void
    {
        $ana = $this->pronta('Ana Teste');
        $this->banco->executar("UPDATE voluntario_cadastro SET estado = 'aprovado', enviado_em = NULL WHERE pessoa_id = ?", [$ana]);
        $this->banco->executar('DELETE FROM pessoa_relacao_equipe WHERE pessoa_id = ?', [$ana]);

        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana));
        $this->inscreverPelaPagina($ana, null, 'Não'); // She answers about teams on the same page.
        $this->assertSame(self::ABERTA, $this->banco->valor('SELECT enviado_em FROM voluntario_cadastro WHERE pessoa_id = ?', [$ana]));
    }

    /**
     * Two events on the same days. The second sign-up is refused, and the
     * message says which one to leave and how. After she leaves it, she gets in.
     */
    public function testTwoEventsOnTheSameDays(): void
    {
        $ana = $this->pronta('Ana Teste');
        $primeira = $this->inscreverPelaPagina($ana);
        $mesmosDias = $this->outraCampanha('exemplo-b', 'todos', [], '2099-03-21', '2099-03-23'); // Only the 21st is in both.
        $outrosDias = $this->outraCampanha('exemplo-c', 'todos', [], '2099-03-22', '2099-03-24');
        $noDia = ['quando' => ['periodos' => [['inicio' => '2099-03-22 12:00', 'fim' => '2099-03-22 18:00']]]];

        $mensagem = $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana, $mesmosDias, null, $noDia))->getMessage();
        $this->assertStringContainsString('"Nacional 2099", de 18/03/2099 a 21/03/2099', $mensagem);
        $this->assertStringContainsString('desista', $mensagem);
        $this->inscreverPelaPagina($ana, $outrosDias, null, $noDia);

        $this->s->inscricoes->desistir($primeira, $ana);
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana, $mesmosDias, null, $noDia)); // Now because of the third one.
        $this->s->inscricoes->cancelar($outrosDias, $ana);
        $this->inscreverPelaPagina($ana, $mesmosDias, null, $noDia);
        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana)); // And she cannot go back to the first.
    }

    /** HR's exception opens a campaign that is for others. It does not let anybody be in two places. */
    public function testAnExceptionDoesNotOpenTheSameDays(): void
    {
        $ana = $this->pronta('Ana Teste');
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $this->s->campanhas->abrirExcecao($naoFormados, $ana, 'Combinado.', $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO')));
        $this->inscreverPelaPagina($ana);

        $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana, $naoFormados));
    }

    /**
     * HR refused her in the other event and did not publish it yet. If she
     * could sign up here, she would find out. So she is told the same as
     * anybody else, until the result is out.
     */
    public function testARefusalNobodyPublishedDoesNotShow(): void
    {
        $bia = $this->selecionadaSemPublicar('Bia Teste');
        $ana = $this->pronta('Ana Teste');
        $candidatura = $this->inscreverPelaPagina($ana);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::RECUSADO, 'rh', 'Nota do RH.', $this->user('rh'));
        $outra = $this->outraCampanha('exemplo-b', 'todos');

        $daAna = $this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($ana, $outra))->getMessage();
        $this->assertSame($this->recusa(Recusado::ESTADO, fn() => $this->inscreverPelaPagina($bia, $outra))->getMessage(), $daAna);

        $this->publicar();
        $this->inscreverPelaPagina($ana, $outra);
        $this->assertCount(1, $this->s->inscricoes->ler($outra, $ana)['candidaturas']);
    }

    private function selecionadaSemPublicar(string $nome): int
    {
        $pessoa = $this->pronta($nome);
        $candidatura = $this->inscreverPelaPagina($pessoa);
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::SELECIONADO, 'selecao');
        return $pessoa;
    }
}
