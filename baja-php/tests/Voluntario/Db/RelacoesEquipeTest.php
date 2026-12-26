<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\ResultadoRelacao;
use PHPUnit\Framework\Attributes\Group;

/**
 * Does this volunteer have anything to do with a team? (BAJAAPP-119)
 *
 * BACKGROUND
 *
 * Volunteers judge university teams. Somebody who advises a team, or whose
 * brother is in it, should not judge that team. The registration form asks
 * one question, answered in the person's own words, and required:
 *
 *     Você tem algum vínculo com alguma equipe de baja
 *
 * The system does not try to understand the answer. "Não" and "Sou o
 * orientador da equipe" are the same to it: both wait until a person of HR
 * reads them and decides one of three things: no impediment, restricted
 * (away from some teams or activities), or not eligible.
 *
 * WHAT CAN GO WRONG, and is tested here: an answer nobody read counting as
 * read; HR's decision staying on an answer that changed; and a decision lost
 * because the form was sent again with nothing new in it.
 */
#[Group('voluntarios')]
final class RelacoesEquipeTest extends InscricaoDbTestCase
{
    private User $rh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
    }

    /** Somebody new, who registers with this answer. @return int the person */
    private function quemDisse(string $texto, string $nome = 'Ana Teste'): int
    {
        $pessoa = $this->novata($nome);
        $this->cadastrar($pessoa, ['vinculo-equipe' => $texto]);
        return $pessoa;
    }

    /** What HR's page about the person shows. */
    private function relacao(int $pessoa): ?array
    {
        return $this->s->analiseCadastros->ler($this->s->cadastroVoluntario->ler('ZZEXEMPLO', $pessoa)['cadastro_id'], $this->rh)['relacao'];
    }

    private function id(int $pessoa): int
    {
        return $this->relacao($pessoa)['relacao_id'];
    }

    /** @return string[] the names HR's list shows with this filter */
    private function nomes(string $relacao): array
    {
        return array_column($this->s->analiseCadastros->listar('ZZEXEMPLO', ['relacao' => $relacao], $this->rh)->itens, 'nome');
    }

    /** The question, word for word as João wrote it: one free text, required, and nothing about a kind of tie, a team or dates. */
    public function testTheQuestion(): void
    {
        $ana = $this->novata('Ana Teste');
        $perguntas = array_merge(...array_column($this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $ana)['formulario']['secoes'], 'perguntas'));
        [$p] = array_values(array_filter($perguntas, static fn(array $p) => $p['fato'] === 'relacao_equipes'));
        $this->assertSame(['Você tem algum vínculo com alguma equipe de baja', 'texto_longo', true], [$p['enunciado'], $p['tipo'], $p['obrigatoria']]);
        $this->assertSame([], preg_grep('/^vinculo/', array_filter(array_column($perguntas, 'fato'))));
        $this->expectException(\Baja\Voluntario\Formulario\RespostasInvalidas::class);
        $this->cadastrar($ana, ['vinculo-equipe' => '  ']);
    }

    /** Three people, three answers. To the system they are the same: all wait, "Não" too. HR's list has the words, so HR can read them there. */
    public function testEveryAnswerWaits(): void
    {
        $respostas = ['Ana Teste' => 'Não', 'Bia Teste' => 'nenhum', 'Caio Teste' => "Meu irmão é da Equipe Inventada.\nE eu já fui."];
        foreach ($respostas as $nome => $texto) {
            $this->quemDisse($texto, $nome);
        }
        $itens = $this->s->analiseCadastros->listar('ZZEXEMPLO', ['relacao' => 'aguarda'], $this->rh)->itens;
        $this->assertSame($respostas, array_combine(array_column($itens, 'nome'), array_column(array_column($itens, 'relacao'), 'texto')));
        foreach ($itens as $i) {
            $this->assertSame([true, null], [$i['relacao']['aguarda'], $i['relacao']['resultado']]);
        }
        $this->assertSame([], $this->nomes('sem_impedimento'));
        $this->assertSame(0, $this->quantas('pessoa_vinculo'), 'no tie is guessed from the words');
    }

    /** The three results, and the filter for each. Duda came from an old spreadsheet and was never asked. */
    public function testTheResultsAndTheFilters(): void
    {
        [$ana, $bia, $caio, $eva] = [$this->quemDisse('Não'), $this->quemDisse('Fui de uma', 'Bia Teste'), $this->quemDisse('Oriento a Equipe Inventada', 'Caio Teste'), $this->quemDisse('Não', 'Eva Teste')];
        $this->s->registroCadastro->completarImportados('ZZEXEMPLO', [$this->pessoa('Duda Teste')], null);
        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$this->id($ana)], $this->rh);
        $this->s->relacoes->restringir($this->id($bia), 'Ainda ajuda a equipe', $this->rh, ['Equipe Inventada', ' '], [$this->s->cadastros->idDoCodigo('atividade_catalogo', 'ZZEXEMPLO', 'projeto')]);
        $this->clock->moveTo('2099-01-11 09:00:00');
        $this->s->relacoes->naoElegivel($this->id($caio), 'Orienta uma equipe inscrita', $this->rh);

        $this->assertSame([['Ana Teste'], ['Bia Teste'], ['Caio Teste'], ['Eva Teste'], ['Duda Teste']], array_map($this->nomes(...), ['sem_impedimento', 'restrito', 'nao_elegivel', 'aguarda', 'nenhuma']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->nomes('talvez'));

        $b = $this->relacao($bia);
        $this->assertSame([false, 'restrito', 'Com restrição', 'Ainda ajuda a equipe', ['Equipe Inventada'], ['Projeto'], 'zzrbac_rh', self::ABERTA], [
            $b['aguarda'], $b['avaliacao']['resultado'], $b['avaliacao']['rotulo'], $b['avaliacao']['motivo'], $b['avaliacao']['equipes'], array_column($b['avaliacao']['atividades'], 'nome'), $b['avaliacao']['quem'], $b['avaliacao']['quando'],
        ]);
        $this->assertSame(['nao_elegivel', '2099-01-11 09:00:00'], [$this->relacao($caio)['avaliacao']['resultado'], $this->relacao($caio)['avaliacao']['quando']]);
        $this->assertSame([null, null], [$this->relacao($ana)['avaliacao']['motivo'], $this->relacao($eva)['avaliacao']]);
        $this->assertNull($this->relacao((int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Duda Teste'")));
    }

    /**
     * HR read a page of answers and marks them all. Meanwhile Bia changed
     * hers, and a colleague restricted Caio. Neither is marked: nobody read
     * Bia's new words, and Caio's restriction must not vanish unseen. With a
     * reason, HR may lift it.
     */
    public function testSeveralAtOnce(): void
    {
        [$ana, $bia, $caio, $eva] = [$this->quemDisse('Não'), $this->quemDisse('Não', 'Bia Teste'), $this->quemDisse('Fui de uma', 'Caio Teste'), $this->quemDisse('Não tenho', 'Eva Teste')];
        $naTela = array_map($this->id(...), [$ana, $bia, $caio, $eva]);
        $this->cadastrar($bia, ['vinculo-equipe' => 'Sim, com uma']);
        $this->s->relacoes->restringir($naTela[2], 'Ainda ajuda', $this->rh, ['Equipe Inventada']);

        $r = $this->s->relacoes->semImpedimento('ZZEXEMPLO', [...$naTela, $naTela[0], 999999999], $this->rh);
        $this->assertSame(['marcadas' => [$naTela[0], $naTela[3]], 'puladas' => [$naTela[1], $naTela[2], 999999999]], $r);
        $this->assertSame([['Ana Teste', 'Eva Teste'], ['Bia Teste'], ['Caio Teste']], array_map($this->nomes(...), ['sem_impedimento', 'aguarda', 'restrito']));

        // Marked twice, it is written once.
        $this->assertSame([$naTela[0]], $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$naTela[0]], $this->rh)['marcadas']);
        $this->assertSame(1, $this->quantas('pessoa_relacao_avaliacao', "relacao_id = {$naTela[0]}"));

        $this->assertSame([$naTela[2]], $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$naTela[2]], $this->rh, 'Deixou a equipe')['marcadas']);
        $this->assertSame(['sem_impedimento', 'Deixou a equipe', []], [$this->relacao($caio)['avaliacao']['resultado'], $this->relacao($caio)['avaliacao']['motivo'], $this->relacao($caio)['avaliacao']['equipes']]);
        $this->assertSame(2, $this->quantas('pessoa_relacao_avaliacao', "relacao_id = {$naTela[2]}"), 'what was decided before stays on record');
        $this->assertSame(['marcadas' => [], 'puladas' => []], $this->s->relacoes->semImpedimento('ZZEXEMPLO', [], $this->rh));
    }

    /** The other two results need a reason, and a restriction has to say what from. Refused, nothing is written. */
    public function testWhatADecisionNeeds(): void
    {
        $id = $this->id($this->quemDisse('Fui de uma'));
        $deOutro = $this->atividade('voo', programa: 'AERO');
        $r = $this->s->relacoes;
        foreach ([
            fn() => $r->naoElegivel($id, ' ', $this->rh), fn() => $r->naoElegivel($id, str_repeat('a', 1001), $this->rh),
            fn() => $r->restringir($id, '', $this->rh, ['Equipe Inventada']), fn() => $r->restringir($id, 'Motivo', $this->rh), fn() => $r->restringir($id, 'Motivo', $this->rh, [' ']),
            fn() => $r->restringir($id, 'Motivo', $this->rh, [str_repeat('e', 201)]), fn() => $r->restringir($id, 'Motivo', $this->rh, [], [$deOutro]),
            fn() => $r->semImpedimento('ZZEXEMPLO', [$id], $this->rh, str_repeat('a', 1001)),
        ] as $i => $ruim) {
            $this->assertNotSame('', $this->recusa(Recusado::VALOR_INVALIDO, $ruim)->getMessage(), (string) $i);
        }
        $this->assertSame(0, $this->quantas('pessoa_relacao_avaliacao'));
        $this->assertSame(['Aguarda'], [$this->relacao($this->donaDe($id))['aguarda'] ? 'Aguarda' : 'Decidida']);
    }

    private function donaDe(int $relacao): int
    {
        return (int) $this->banco->valor('SELECT pessoa_id FROM pessoa_relacao_equipe WHERE relacao_id = ?', [$relacao]);
    }

    /**
     * Ana sends her form again to correct her phone: HR's decision stays.
     * Then she writes something else: it waits again, and HR still sees what
     * was decided about the earlier words. Going back to those words is one
     * more change, so it waits too.
     */
    public function testAChangedAnswerWaitsAgain(): void
    {
        $ana = $this->quemDisse("Oriento a\r\nEquipe Inventada");
        $antes = $this->id($ana);
        $this->s->relacoes->naoElegivel($antes, 'Orienta uma equipe', $this->rh);

        $this->cadastrar($ana, ['telefone' => '11 92222-2222', 'vinculo-equipe' => "  Oriento a\nEquipe Inventada "]);
        $this->assertSame([$antes, false, 'nao_elegivel'], [$this->id($ana), $this->relacao($ana)['aguarda'], $this->relacao($ana)['avaliacao']['resultado']]);
        $this->assertSame("Oriento a\nEquipe Inventada", $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $ana)['valores']['vinculo-equipe']);

        $this->cadastrar($ana, ['vinculo-equipe' => 'Não']);
        $r = $this->relacao($ana);
        $this->assertSame([true, null, 'Não'], [$r['aguarda'], $r['avaliacao'], $r['texto']]);
        $this->assertSame(["Oriento a\nEquipe Inventada", 'nao_elegivel', 'Orienta uma equipe'], [$r['anterior']['texto'], $r['anterior']['avaliacao']['resultado'], $r['anterior']['avaliacao']['motivo']]);
        // HR had the page open since before: the decision would be about words that are gone.
        $this->recusa(Recusado::ESTADO, fn() => $this->s->relacoes->naoElegivel($antes, 'Tarde demais', $this->rh));

        $this->cadastrar($ana, ['vinculo-equipe' => "Oriento a\nEquipe Inventada"]);
        $this->assertTrue($this->relacao($ana)['aguarda']);
        $this->assertSame(2, $this->quantas('pessoa_relacao_equipe', "pessoa_id = $ana"), 'an answer HR never decided about is not kept');
    }

    /** A capital letter or an accent is a change too: the texts are compared exactly, not as MySQL compares words. */
    public function testAlmostTheSameIsAnotherAnswer(): void
    {
        $ana = $this->quemDisse('Não');
        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$this->id($ana)], $this->rh);
        $this->cadastrar($ana, ['vinculo-equipe' => 'nao']);
        $this->assertTrue($this->relacao($ana)['aguarda']);
    }

    /** Deciding needs voluntario.approve in this program. Gil only manages: the list shows the answers, and no decision is taken. An answer that does not exist gets the same words. */
    public function testWhoMayDecide(): void
    {
        $id = $this->id($this->quemDisse('Não'));
        $gil = $this->usuarioCom('gil', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $deFora = $this->usuarioCom('fora', 'volunteer_hr', ScopeNode::programa('AERO'));
        $r = $this->s->relacoes;
        foreach ([[$gil, $id], [$deFora, $id], [$this->rh, 999999999]] as [$quem, $qual]) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $r->naoElegivel($qual, 'Motivo', $quem));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $r->restringir($qual, 'Motivo', $quem, ['Equipe']));
        }
        foreach ([$gil, $deFora] as $quem) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $r->semImpedimento('ZZEXEMPLO', [$id], $quem));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $r->atividades('ZZEXEMPLO', $quem));
        }
        $this->assertSame([$id], $r->semImpedimento('AERO', [$id], $deFora)['puladas'], 'an answer of another program is like one that is gone');
        $this->assertSame(0, $this->quantas('pessoa_relacao_avaliacao'));
        $this->assertSame('Não', $this->s->analiseCadastros->listar('ZZEXEMPLO', [], $gil)->itens[0]['relacao']['texto']);
    }

    /** What HR chooses a restriction from: this program's activities as a tree, without one no longer used and without other programs'. */
    public function testTheActivitiesToChooseFrom(): void
    {
        $this->atividade('voo', programa: 'AERO');
        $this->s->cadastros->salvar('atividade_catalogo', 'ZZEXEMPLO', 'velha', ['nome' => 'Velha', 'ativo' => 0]);
        $lista = $this->s->relacoes->atividades('ZZEXEMPLO', $this->rh);
        $nomes = array_column($lista, 'nome');
        $projeto = array_slice($lista, (int) array_search('Projeto', $nomes, true), 3);
        $this->assertSame([['Projeto', 0], ['Avaliação dinâmica', 1], ['Suspensão', 2]], array_map(static fn(array $a) => [$a['nome'], $a['nivel']], $projeto), 'what is under an activity comes right after it');
        $this->assertSame([], array_intersect(['Voo', 'Velha'], $nomes));
    }

    /**
     * Ana has two records, with an answer on each, and HR joins them. One
     * still waits, so she waits. Once both are decided, the stricter one
     * counts. When she sends the form again, there is one answer.
     */
    public function testJoinedRecords(): void
    {
        [$ana, $outra] = [$this->quemDisse('Oriento uma'), $this->quemDisse('Não')];
        $this->s->relacoes->naoElegivel($this->id($ana), 'Orienta', $this->rh);
        $daOutra = $this->id($outra);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$ana, $outra]);
        $this->novaRequisicao();
        $this->assertSame([true, 'Não', 'Oriento uma'], [$this->relacao($ana)['aguarda'], $this->relacao($ana)['texto'], $this->relacao($ana)['anterior']['texto']]);
        $this->assertSame(['Ana Teste'], $this->nomes('aguarda'));

        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$daOutra], $this->rh);
        $this->assertSame([['Ana Teste'], [], []], [$this->nomes('nao_elegivel'), $this->nomes('sem_impedimento'), $this->nomes('aguarda')]);

        $this->cadastrar($ana, ['vinculo-equipe' => 'Não']);
        $this->assertSame([true, 'Não'], [$this->relacao($outra)['aguarda'], $this->relacao($outra)['texto']]);
        $this->assertSame(1, $this->quantas('pessoa_relacao_equipe', 'substituida_em IS NULL'));
    }

    /** The facts vinculo.* still record a tie, for a form or a spreadsheet that has them. They ask nothing of HR and are not mixed with the answer. */
    public function testATieIsOnlyARecord(): void
    {
        $dados = self::exemplo('inscricao.json');
        foreach ($dados['formularios'][0]['secoes'] as &$secao) {
            if ($secao['titulo'] === 'Equipes') {
                $secao['perguntas'] = [
                    ['codigo' => 'tipo', 'tipo' => 'escolha', 'enunciado' => 'Qual foi?', 'fato' => 'vinculo.tipo', 'opcoes' => [['codigo' => 'ex-membro', 'rotulo' => 'Fui membro']]],
                    ['codigo' => 'equipe', 'tipo' => 'texto_curto', 'enunciado' => 'Qual equipe?', 'fato' => 'vinculo.equipe', 'limites' => ['max' => 200]],
                ];
            }
        }
        unset($secao);
        $this->carregar(['programa' => 'ZZEXEMPLO', 'formularios' => [$dados['formularios'][0]]]);
        $ana = $this->novata('Ana Teste');
        $this->cadastrar($ana, ['vinculo-equipe' => null, 'tipo' => 'ex-membro', 'equipe' => 'Equipe Inventada']);
        $this->assertSame(['Equipe Inventada'], array_column($this->s->meusDados->ler($ana, 'ZZEXEMPLO')['vinculos'], 'equipe'));
        $this->assertNull($this->relacao($ana));
        $this->assertSame(['Ana Teste'], $this->nomes('nenhuma'));
        $this->cadastrar($ana, ['vinculo-equipe' => null]);
        $this->assertSame(0, $this->quantas('pessoa_vinculo'), 'left blank, the tie she declared goes away');
    }

    /** The three results have names for a page, all different. */
    public function testTheNamesOfTheResults(): void
    {
        $this->assertSame(['Sem impedimento', 'Com restrição', 'Não elegível enquanto durar'], array_map(static fn(ResultadoRelacao $r) => $r->rotulo(), ResultadoRelacao::cases()));
    }
}
