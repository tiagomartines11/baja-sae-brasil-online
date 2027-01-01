<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Deleting what is no longer needed (BAJAAPP-119).
 *
 * The competition ends on 21 March 2099. The periods here are made up for
 * the tests: SAE has not decided the real ones.
 *
 * WHAT MUST STAY. That Ana signed up, how it ended, and what she accepted.
 */
#[Group('voluntarios')]
final class RetencaoTest extends InscricaoDbTestCase
{
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->selecionada('Ana Teste');
        $this->clock->moveTo('2099-02-01 10:00:00');
        foreach (['alimentacao' => ['restricao' => ['valor' => ['gluten'], 'consentimento' => true]], 'camiseta' => ['tamanho' => 'M']] as $item => $respostas) {
            $this->s->itens->responder($this->item($item), $this->ana, $this->s->itens->formulario($this->item($item), $this->ana)['versao_id'], $respostas);
        }
        $this->enviarFila();
        $this->s->candidaturas->mudar($this->ana, EstadoCandidatura::CONFIRMADO, 'pessoa');
    }

    /** @return array<string, int> kind => rows deleted, only where there were any */
    private function aplicar(string $quando, bool $gravar = true): array
    {
        $this->clock->moveTo($quando);
        return array_filter(array_column(array_map(static fn(string $t, array $r) => [$t, $r['linhas']], array_keys($r = $this->s->retencao->aplicar($gravar)), $r), 1, 0));
    }

    /** SAE set no period: years later everything is still there. */
    public function testWithoutAPeriodNothingIsDeleted(): void
    {
        $this->assertSame([], $this->aplicar('2120-01-01 10:00:00'));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->retencao->definir('sigilosas', 0, null));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->retencao->definir('tudo', 10, null));
    }

    /**
     * Food answers for 30 days after the event. On 20 April nothing goes; on
     * 21 April they do. Trying it out first deletes nothing. Ana's item is
     * still "done": deleted on purpose is not the same as lost.
     */
    public function testSensitiveAnswers(): void
    {
        $this->s->retencao->definir('sigilosas', 30, null);
        $this->assertSame([], $this->aplicar('2099-04-20 10:00:00'));
        $this->assertSame(['sigilosas' => 2], $this->aplicar('2099-04-21 10:00:00', gravar: false));
        $this->assertSame(2, $this->quantas('voluntario_resposta_sigilosa'));
        $this->assertSame(['sigilosas' => 2], $this->aplicar('2099-04-21 10:00:00'));
        $this->assertSame(0, $this->quantas('voluntario_resposta_sigilosa'));
        $this->assertTrue(array_column($this->s->itens->da($this->ana), 'feito', 'codigo')['alimentacao']);
        $this->assertSame([], $this->aplicar('2099-04-22 10:00:00'));
    }

    /** The other kinds, one after the other, each only its own. */
    public function testTheOtherKinds(): void
    {
        $this->s->retencao->definir('logistica', 60, null);
        $this->s->retencao->definir('inscricao', 200, null);
        $this->assertSame(['logistica' => 2], $this->aplicar('2099-06-01 10:00:00'));
        $this->assertSame(1, $this->quantas('voluntario_envio'));
        // The sign-up form, one period of availability and two preferences.
        $this->assertSame(['inscricao' => 4], $this->aplicar('2099-11-01 10:00:00'));
        $this->assertSame([0, 'em_analise'], [$this->quantas('voluntario_envio'), $this->banco->valor('SELECT estado FROM voluntario_cadastro')], 'her registration is not about the event: it stays');

        $this->assertSame('confirmado', $this->estado($this->ana));
        $this->assertSame(4, $this->quantas('voluntario_candidatura_mudanca', "candidatura_id = {$this->ana}"));
        $this->assertSame(5, $this->quantas('voluntario_aceite'));
        $this->assertSame(1, $this->quantas('pessoa', "nome = 'Ana Teste' AND telefone IS NOT NULL"));
    }

    /**
     * The selection: what was copied and decided about each person goes, and
     * so do the requests of head judges. That there was a run, with which
     * rules, and who approved it, stays. So does how it ended for Ana.
     */
    public function testTheSelection(): void
    {
        $agora = '2099-02-01 10:00:00';
        $versao = $this->banco->inserir('voluntario_regra_versao', ['rodada_id' => $this->rodada, 'numero' => 1, 'definicao' => '{}', 'criado_em' => $agora, 'atualizado_em' => $agora]);
        $selecao = $this->banco->inserir('voluntario_selecao', [
            'rodada_id' => $this->rodada, 'estado' => 'aprovada', 'algoritmo' => 1, 'semente' => 'x', 'regra_versao_id' => $versao, 'configuracao' => '{}', 'configuracao_sha256' => str_repeat('0', 64),
            'entrada_sha256' => str_repeat('0', 64), 'resultado_sha256' => str_repeat('0', 64), 'criado_em' => $agora, 'aprovada_em' => $agora,
        ]);
        $this->banco->inserir('voluntario_selecao_candidato', ['selecao_id' => $selecao, 'candidatura_id' => $this->ana, 'dados' => '{}', 'resultado' => 'selecionado', 'ordem' => 1, 'motivo' => 'x']);
        $this->banco->inserir('voluntario_selecao_alteracao', ['selecao_id' => $selecao, 'candidatura_id' => $this->ana, 'decisao' => 'selecionar', 'motivo' => 'x', 'criado_em' => $agora]);
        $pessoa = (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_inscricao');
        $this->banco->inserir('voluntario_pedido_chefe', ['rodada_id' => $this->rodada, 'pessoa_id' => $pessoa, 'solicitante' => 'Chefe', 'motivo' => 'x', 'criado_em' => $agora]);
        $this->s->retencao->definir('selecao', 100, null);
        $this->assertSame([], $this->aplicar('2099-06-29 10:00:00'));
        $this->assertSame(['selecao' => 3], $this->aplicar('2099-06-30 10:00:00'));
        $this->assertSame([1, 'confirmado'], [$this->quantas('voluntario_selecao'), $this->estado($this->ana)]);
    }

    /**
     * WHO HAS DONE NOTHING FOR LONG, 1000 days here. Ana was last at the
     * competition, 21 March 2099. Counting from there:
     *
     *     Ana     nothing since                                 erased, with everything
     *     Bia     the same, but signed in to the judge area     stays
     *     Caio    the same, but sits on a committee             stays
     *     Duda    signed up again, on her other record          stays, both records
     *     Eva     HR corrected her telephone later              stays
     *     Gabi    only saved her education again, later         stays
     */
    public function testInactivePeople(): void
    {
        [$bia, $caio, $duda, $duda2, $eva] = array_map($this->pessoa(...), ['Bia Teste', 'Caio Teste', 'Duda Teste', 'Duda Testes', 'Eva Teste']);
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE pessoa_id = ?', [$this->user('bia'), $bia]);
        $this->s->ficha->darAssento($caio, (int) $this->banco->valor("SELECT comite_id FROM comite WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'nacional'"), (int) $this->banco->valor("SELECT comite_funcao_id FROM comite_funcao WHERE codigo = 'membro'"), '2099-01-01', null, null);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$duda, $duda2]);
        $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $duda2, 'estado' => 'cancelada', 'origem' => 'pessoa', 'enviada_em' => '2101-06-01 10:00:00', 'criado_em' => '2101-06-01 10:00:00']);
        $this->banco->executar("UPDATE pessoa SET telefone = '1', atualizado_em = '2101-06-01 10:00:00' WHERE pessoa_id = ?", [$eva]);
        $gabi = $this->pronta('Gabi Teste');
        $this->clock->moveTo('2101-06-01 10:00:00');
        $this->salvarCartao($gabi, 'formacao', self::cartoes()['formacao']);
        $this->s->retencao->definir('pessoa', 1000, null);
        $codigo = $this->banco->valor("SELECT codigo FROM pessoa WHERE nome = 'Ana Teste'");
        $this->banco->executar("UPDATE pessoa SET outras_areas = 'Solda' WHERE nome = 'Ana Teste'");

        $this->assertSame([], $this->aplicar('2101-12-15 10:00:00'));
        $this->assertSame(['pessoa' => 1], $this->aplicar('2101-12-17 10:00:00', gravar: false));
        $this->assertSame(0, $this->quantas('exclusao_pessoa'), 'only trying');
        $this->assertSame(['pessoa' => 1], $this->aplicar('2101-12-17 10:00:00'));

        $this->assertSame(['Bia Teste', 'Caio Teste', 'Duda Teste', 'Duda Testes', 'Eva Teste', 'Gabi Teste'], $this->banco->coluna('SELECT nome FROM pessoa ORDER BY nome'));
        $this->assertSame(0, $this->quantas('pessoa', 'outras_areas IS NOT NULL'));
        $this->assertSame(0, $this->quantas('voluntario_candidatura'));
        $this->assertSame([['pedido' => 'retencao-2101-12-17', 'pessoa_codigo' => $codigo]], $this->s->exclusao->pendentes(), 'the operator still has to put it in the erasure log');
        $this->assertSame([], $this->aplicar('2101-12-18 10:00:00'));
    }

    /** Sent e-mails go; one that is still waiting stays, however old. */
    public function testMessages(): void
    {
        $this->s->retencao->definir('mensagens', 90, null);
        $this->s->fila->colocar('zz:1', 'conta_ligada', 'ZZEXEMPLO', $this->pessoa('Bia Teste'));
        $this->assertSame([], $this->aplicar('2099-04-01 10:00:00'));
        // "We got your sign-up" and "you were selected".
        $this->assertSame(['mensagens' => 2], $this->aplicar('2099-06-01 10:00:00'));
        $this->assertSame(['pendente'], $this->banco->coluna('SELECT estado FROM voluntario_email'));
    }
}
