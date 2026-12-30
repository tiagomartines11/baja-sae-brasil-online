<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The default activity of a day (BAJAAPP-119): where whoever has nothing
 * specific goes. Who gets a place is tested in MotorTest, without a database.
 * Here: choosing it, what a selection stores, and that changing it moves nobody.
 *
 * The competition is from 18 to 21 March 2099. A normal day is from 8:00 to 18:00.
 */
#[Group('voluntarios')]
final class LugaresPadraoTest extends SelecaoDbTestCase
{
    /** What HR sees of one day: the present activity (name, maximum, people), and the older ones (name, people). */
    private function dia(string $dia): array
    {
        $d = array_column($this->s->lugaresPadrao->ler($this->rodada, $this->rh), null, 'dia')[$dia];
        return [
            $d['atual'] === null ? null : [$d['atual']['atividade'], $d['atual']['maximo'], $d['atual']['pessoas']],
            array_map(static fn(array $a) => [$a['atividade'], $a['pessoas']], $d['anteriores']),
        ];
    }

    private function definir(string $dia, ?string $atividade, ?int $maximo = null): void
    {
        $this->s->lugaresPadrao->definir($this->rodada, $dia, $atividade === null ? null : $this->local($atividade), $maximo, $this->rh);
    }

    private function linhaPadrao(string $dia): int
    {
        return array_column($this->s->lugaresPadrao->ler($this->rodada, $this->rh), null, 'dia')[$dia]['atual']['demanda_id'];
    }

    /** No day has one until HR chooses. It can be changed, limited and taken away, and each change is written down with who did it. */
    public function testChoosing(): void
    {
        $this->preparar();
        $dias = $this->s->lugaresPadrao->ler($this->rodada, $this->rh);
        $this->assertSame([[self::QUA, self::QUI, self::SEX, self::SAB], [null]], [array_column($dias, 'dia'), array_unique(array_column($dias, 'atual'))]);

        $this->definir(self::SAB, 'seguranca');
        $this->assertSame([['Segurança', null, 0], []], $this->dia(self::SAB));
        $this->definir(self::SAB, 'seguranca', 30);
        $this->assertSame([['Segurança', 30, 0], []], $this->dia(self::SAB));
        $linha = $this->linhaPadrao(self::SAB);
        $this->definir(self::SAB, 'final');
        $this->assertSame([['Final', null, 0], []], $this->dia(self::SAB), 'nobody was in the one before, so it is not shown');
        $this->definir(self::SAB, 'seguranca', 30);
        $this->assertSame($linha, $this->linhaPadrao(self::SAB), 'back to the same one');
        $this->definir(self::SAB, null);
        $this->assertSame([null, []], $this->dia(self::SAB));
        $this->assertSame([null, []], $this->dia(self::SEX));

        $mudancas = $this->banco->linhas('SELECT depois, autor_id FROM voluntario_demanda_mudanca WHERE demanda_id = ? ORDER BY mudanca_id', [$linha]);
        $this->assertSame([[null, 'aberta'], [30, 'aberta'], [30, 'fechada'], [30, 'aberta'], [30, 'fechada']], array_map(static fn(array $m) => [json_decode($m['depois'], true)['quantidade'], json_decode($m['depois'], true)['estado']], $mudancas));
        $this->assertSame([$this->rh->getUserId()], array_values(array_unique(array_map('intval', array_column($mudancas, 'autor_id')))));
    }

    public function testWhatIsRefused(): void
    {
        $definir = fn(string $dia, int $atividade, ?int $maximo = null, ?int $rodada = null) => fn() => $this->s->lugaresPadrao->definir($rodada ?? $this->rodada, $dia, $atividade, $maximo, $this->rh);
        $projeto = $this->local('projeto');
        $this->assertStringContainsString('horas de um dia normal', $this->recusa(Recusado::ESTADO, $definir(self::SAB, $projeto))->getMessage());
        $this->preparar();
        $this->recusa(Recusado::VALOR_INVALIDO, $definir('2099-03-22', $projeto));
        $this->recusa(Recusado::VALOR_INVALIDO, $definir('sábado', $projeto));
        $this->recusa(Recusado::VALOR_INVALIDO, $definir(self::SAB, 999999999));
        $this->recusa(Recusado::VALOR_INVALIDO, $definir(self::SAB, $projeto, 0));
        $this->recusa(Recusado::VALOR_INVALIDO, $definir(self::SAB, $projeto, 5001));

        $relatorios = $this->s->rodadas->idDaRodada('exemplo-2098', 'relatorio-1');
        $this->recusa(Recusado::ESTADO, $definir(self::SAB, $projeto, null, $relatorios));
        $this->assertSame([], $this->s->lugaresPadrao->ler($relatorios, $this->rh));

        $outra = $this->usuarioCom('outra', 'volunteer_hr', ScopeNode::programa('BAJA'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lugaresPadrao->definir($this->rodada, self::SAB, $projeto, null, $outra));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lugaresPadrao->ler($this->rodada, $outra));
        $this->assertSame([null, []], $this->dia(self::SAB), 'nothing was saved');
    }

    /**
     * The Projeto only takes a Juiz, on Friday. Segurança is the default of
     * Saturday. Ana is an Assessora, so she comes only on Saturday, and it is
     * a stored place like any other. The demand does not see it: it needs one
     * person, as before, and nobody from the waitlist can be called for it.
     */
    public function testASelectionStoresThePlace(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $projeto = $this->linha('projeto', self::SEX, 1, ['cargo_id' => $this->cargo('juiz')]);
        $this->definir(self::SAB, 'seguranca');
        $padrao = $this->linhaPadrao(self::SAB);
        $selecao = $this->selecionarEPublicar();

        $this->assertSame([[$padrao], 'selecionado'], [$this->lugares($ana), $this->estado($ana)]);
        $this->assertSame([['Segurança', null, 1], []], $this->dia(self::SAB));
        $lida = $this->s->selecoes->ler($selecao, $this->rh);
        $this->assertSame([[$projeto], [['demanda_id' => $padrao, 'dia' => self::SAB, 'atividade' => 'Segurança', 'maximo' => null, 'pessoas' => 1]]], [array_column($lida['faltas'], 'demanda_id'), $lida['padrao']]);
        $item = $this->s->selecoes->candidatos($selecao, [], $this->rh)->itens[0];
        $this->assertSame([[$padrao, true]], array_map(static fn(array $l) => [$l['demanda_id'], $l['padrao']], $item['lugares']));
        $this->assertTrue($this->s->candidatos->daRodada($this->rodada, [], $this->rh)->itens[0]['lugares'][0]['padrao']);

        $this->assertSame([$projeto], array_column($this->s->demandas->listar($this->rodada, $this->rh), 'demanda_id'));
        $this->assertSame(1, array_sum(array_column($this->s->demandas->doEvento('96ZX', $this->rh)['total'], 'precisa')));
        $this->assertSame([$projeto], array_column($this->s->candidatos->vagas($this->rodada, $this->rh), 'demanda_id'));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->candidatos->quemCabe($padrao, $this->rh));
    }

    /** The page of the demand cannot change it by its number either. */
    public function testItIsNotALineOfTheDemand(): void
    {
        $this->preparar();
        $this->definir(self::SAB, 'seguranca');
        $padrao = $this->linhaPadrao(self::SAB);
        foreach ([
            fn() => $this->s->demandas->salvar($this->rodada, $padrao, ['atividades' => [$this->local('final')], 'dia' => self::SAB, 'quantidade' => 1], $this->rh),
            fn() => $this->s->demandas->fechar($padrao, $this->rh), fn() => $this->s->demandas->mudancas($padrao, $this->rh),
        ] as $acao) {
            $this->recusa(Recusado::SEM_PERMISSAO, $acao);
        }
        $this->assertContains('Cadastre a demanda da rodada.', $this->s->selecoes->falta($this->rodada, $this->rh));
    }

    /**
     * CHANGING THE DEFAULT. Before publishing, it undoes the approval, as any
     * other change of what a selection read. After it, Ana stays exactly where
     * she is: in Segurança, which is not the default any more.
     */
    public function testChangingItMovesNobody(): void
    {
        $ana = $this->aprovada('Ana Teste');
        $this->preparar();
        $this->linha('projeto', self::SEX, 1, ['cargo_id' => $this->cargo('juiz')]);
        $this->definir(self::SAB, 'seguranca');
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->aprovarSelecao($selecao, $this->rh);
        $this->definir(self::SAB, 'seguranca', 5);
        $this->assertSame(['A demanda mudou.'], $this->s->selecoes->ler($selecao, $this->rh)['desatualizada']);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->publicacao->publicar($this->rodada, $this->rh));

        $this->selecionarEPublicar();
        $todas = fn() => $this->banco->linhas('SELECT * FROM voluntario_alocacao ORDER BY alocacao_id');
        $antes = $todas();
        $this->definir(self::SAB, 'final');
        $this->assertSame([['Final', null, 0], [['Segurança', 1]]], $this->dia(self::SAB));
        $this->definir(self::SAB, null);
        $this->assertSame([null, [['Segurança', 1]]], $this->dia(self::SAB));
        $this->assertSame($antes, $todas());
        $this->assertCount(1, $this->lugares($ana));
    }

    /**
     * A SPECIFIC PLACE LEFT EMPTY BY THE LIMIT. The round takes one person.
     * Ana goes first and fits only the default. The Projeto stays empty, and
     * three Juízes who fit it wait. HR sees the place with their names, in the
     * order of the waitlist, without Davi, whom HR itself sent there. Then
     * HR selects Bia by hand: she takes the Projeto.
     */
    public function testAnEmptyPlaceAndWhoFitsIt(): void
    {
        $this->aprovada('Ana Teste', null, 'assessor');
        [$bia, $caio, $davi] = array_map(fn(string $n) => $this->aprovada($n, null, 'juiz'), ['Bia Teste', 'Caio Teste', 'Davi Teste']);
        $this->preparar(1, ['prioridades' => [['nome' => 'Assessores', 'formula' => "\$cargo == 'assessor'"]]]);
        $projeto = $this->linha('projeto', self::SEX, 2, ['cargo_id' => $this->cargo('juiz')]);
        $this->definir(self::SAB, 'seguranca');
        $selecao = $this->s->selecoes->rodar($this->rodada, $this->rh, 'semente');
        $this->s->selecoes->mudar($selecao, [$davi], 'espera', 'Pediu para ficar de reserva', $this->rh);

        [$falta] = $this->s->selecoes->ler($selecao, $this->rh)['faltas'];
        $this->assertSame([$projeto, 2, 2], [$falta['demanda_id'], $falta['faltam'], $falta['cabem_total']]);
        $this->assertSame([1, 2], array_column($falta['cabem'], 'ordem'));
        $this->assertEqualsCanonicalizing([[$bia, 'Bia Teste'], [$caio, 'Caio Teste']], array_map(static fn(array $c) => [$c['candidatura_id'], $c['nome']], $falta['cabem']));
        $this->assertSame(['candidatura_id', 'nome', 'ordem'], array_keys($falta['cabem'][0]), 'nothing else about them');

        $this->s->selecoes->mudar($selecao, [$bia], 'selecionar', 'Falta gente no Projeto', $this->rh);
        $lida = $this->s->selecoes->ler($selecao, $this->rh);
        $this->assertSame([1, 1, 1], [$lida['contagem']['selecionado'], $lida['faltas'][0]['faltam'], $lida['faltas'][0]['cabem_total']]);
    }
}
