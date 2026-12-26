<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The settings of a round, and its demand: how many people are needed, where
 * and when (BAJAAPP-119).
 *
 * THE HOURS OF A NORMAL DAY are typed by HR for each round. A demand line
 * with no hours of its own uses them, whatever they are at the moment:
 *
 *     normal day 08:00-18:00     Projeto, Wednesday            08:00-18:00
 *                                Final, Saturday, 09:00-12:00  09:00-12:00
 *     HR changes it to 07:00-19:00
 *                                Projeto, Wednesday            07:00-19:00
 *                                Final, Saturday, 09:00-12:00  09:00-12:00
 */
#[Group('voluntarios')]
final class AjustesDemandaTest extends SelecaoDbTestCase
{
    /** @return array{0: string, 1: string} start and end of a line, as "HH:MM" */
    private function horas(int $linha): array
    {
        $l = array_column($this->s->demandas->listar($this->rodada, $this->rh), null, 'demanda_id')[$linha];
        return [substr($l['inicio'], 11, 5), substr($l['fim'], 11, 5)];
    }

    /** Nobody chose hours for HR: a new round has none. The manager sets them, changes them, and each change is on record. */
    public function testTheManagerSetsAndChangesTheHours(): void
    {
        $this->assertNull($this->s->ajustes->ler($this->rodada, $this->gerente)['horas']);
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->gerente);
        $this->clock->moveTo('2099-01-11 09:00:00');
        $this->s->ajustes->mudarHoras($this->rodada, '07:00', '19:00', $this->rh);
        $this->s->ajustes->mudarHoras($this->rodada, '07:00', '19:00', $this->rh); // The same again is no change.

        $ajustes = $this->s->ajustes->ler($this->rodada, $this->gerente);
        $this->assertSame(['inicio' => '07:00', 'fim' => '19:00'], $ajustes['horas']);
        $this->assertSame([
            ['campo' => 'horas', 'de' => '08:00-18:00', 'para' => '07:00-19:00', 'quem' => 'zzrbac_rh', 'quando' => '2099-01-11 09:00:00'],
            ['campo' => 'horas', 'de' => null, 'para' => '08:00-18:00', 'quem' => 'zzrbac_gerente', 'quando' => self::ABERTA],
        ], $ajustes['mudancas']);
    }

    public function testHoursThatMakeNoSense(): void
    {
        foreach ([['18:00', '08:00'], ['08:00', '08:00'], ['8:00', '18:00'], ['08:00', '24:00'], ['08:00', null], [null, '18:00'], ["08:00\n", '18:00']] as [$inicio, $fim]) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->ajustes->mudarHoras($this->rodada, $inicio, $fim, $this->rh));
        }
        $this->assertSame(0, $this->quantas('voluntario_rodada_mudanca'));
    }

    /** Who manages another program, or leads one activity, does not touch the settings. The answer is the same as for a round that does not exist. */
    public function testWhoMayNotTouchTheSettings(): void
    {
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $lider = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $naoExiste = $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->ler(999999999, $this->rh))->getMessage();
        foreach ([$outro, $lider] as $usuario) {
            $this->assertSame($naoExiste, $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->ler($this->rodada, $usuario))->getMessage());
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->mudarLimite($this->rodada, 10, $usuario));
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->gerente), 'only who approves says how many must');
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->rh);
        $this->assertSame(2, $this->s->ajustes->ler($this->rodada, $this->rh)['aprovacoes_necessarias']);
    }

    /** One change of the setting reaches every line without hours, on every day, and no line that has its own. */
    public function testLinesWithoutHoursFollowTheRound(): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $quarta = $this->linha('projeto', self::QUA);
        $sabado = $this->linha('seguranca', self::SAB);
        $propria = $this->linha('final', self::SAB, 1, ['inicio' => '09:00', 'fim' => '12:00']);
        // Own hours that happen to be the same as the normal day are still its own.
        $iguais = $this->linha('final', self::SEX, 1, ['inicio' => '08:00', 'fim' => '18:00']);

        $this->assertSame(['linhas' => 2, 'pessoas_fora' => 0], $this->s->ajustes->mudarHoras($this->rodada, '07:00', '19:00', $this->gerente));

        $this->assertSame([['07:00', '19:00'], ['07:00', '19:00'], ['09:00', '12:00'], ['08:00', '18:00']], array_map($this->horas(...), [$quarta, $sabado, $propria, $iguais]));
        $this->assertSame(2, $this->s->ajustes->ler($this->rodada, $this->rh)['linhas_sem_horas']);
    }

    /** A line may give up its own hours, and then follows the round too. */
    public function testALineMayGoBackToTheNormalDay(): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $linha = $this->linha('final', self::SAB, 1, ['inicio' => '09:00', 'fim' => '12:00']);
        $this->s->demandas->salvar($this->rodada, $linha, ['atividades' => [$this->local('final')], 'dia' => self::SAB, 'quantidade' => 1], $this->rh);
        $this->s->ajustes->mudarHoras($this->rodada, '10:00', '17:00', $this->rh);
        $this->assertSame(['10:00', '17:00'], $this->horas($linha));
        $mudanca = $this->s->demandas->mudancas($linha, $this->rh)[0];
        $this->assertSame(['09:00-12:00', null], [$mudanca['antes']['horas'], $mudanca['depois']['horas']]);
    }

    /** The round has no hours yet: a line without hours is refused, and the message says what to do and where. A line with its own is fine. */
    public function testWithoutHoursALineNeedsItsOwn(): void
    {
        $recusa = $this->recusa(Recusado::ESTADO, fn() => $this->linha('projeto', self::QUA));
        $this->assertStringContainsString('"Competição" ainda não tem as horas de um dia normal', $recusa->getMessage());
        $this->assertStringContainsString('nos ajustes da rodada', $recusa->getMessage());
        $this->assertSame(0, $this->quantas('voluntario_demanda'));
        $this->assertSame(['09:00', '12:00'], $this->horas($this->linha('projeto', self::QUA, 1, ['inicio' => '09:00', 'fim' => '12:00'])));
    }

    /** The hours cannot be cleared while a line uses them, not even a closed line, which may be opened again. */
    public function testTheHoursCannotBeClearedWhileALineNeedsThem(): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $linha = $this->linha('projeto', self::QUA);
        $limpar = fn() => $this->s->ajustes->mudarHoras($this->rodada, null, null, $this->rh);
        $this->recusa(Recusado::EM_USO, $limpar);
        $this->s->demandas->fechar($linha, $this->rh);
        $this->recusa(Recusado::EM_USO, $limpar);
        $this->s->demandas->salvar($this->rodada, $linha, ['atividades' => [$this->local('projeto')], 'dia' => self::QUA, 'quantidade' => 1, 'inicio' => '09:00', 'fim' => '12:00'], $this->rh);
        $limpar();
        $this->assertNull($this->s->ajustes->ler($this->rodada, $this->rh)['horas']);
        $this->assertNull($this->s->ajustes->ler($this->rodada, $this->rh)['mudancas'][0]['para']);
    }

    /**
     * Once the result is out, people know when they work. Only who approves
     * may change the hours or the limit then, and is told how many can no
     * longer make it: Ana is free from 08:00 to 18:00 only.
     */
    public function testAfterPublishingOnlyWhoApproves(): void
    {
        $ana = $this->aprovada('Ana Teste', [[self::QUA . ' 08:00', self::QUA . ' 18:00']]);
        $this->preparar(1);
        $this->linha('projeto', self::QUA);
        $this->selecionarEPublicar();
        $this->assertSame('selecionado', $this->estado($ana));

        $this->assertFalse($this->s->ajustes->ler($this->rodada, $this->gerente)['pode_mudar_horas']);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->mudarHoras($this->rodada, '07:00', '18:00', $this->gerente));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->ajustes->mudarLimite($this->rodada, 5, $this->gerente));
        $this->assertTrue($this->s->ajustes->ler($this->rodada, $this->rh)['pode_mudar_horas']);
        $this->assertSame(['linhas' => 1, 'pessoas_fora' => 0], $this->s->ajustes->mudarHoras($this->rodada, '09:00', '18:00', $this->rh));
        $this->assertSame(['linhas' => 1, 'pessoas_fora' => 1], $this->s->ajustes->mudarHoras($this->rodada, '07:00', '18:00', $this->rh));
    }

    /** The limit cannot be less than who already knows that they have a place. */
    public function testTheLimit(): void
    {
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->ajustes->mudarLimite($this->rodada, 0, $this->rh));
        $this->aprovada('Ana Teste');
        $this->aprovada('Bia Teste');
        $this->preparar(2);
        $this->linha('projeto', self::QUA, 2);
        $this->selecionarEPublicar();
        $this->recusa(Recusado::EM_USO, fn() => $this->s->ajustes->mudarLimite($this->rodada, 1, $this->rh));
        $this->s->ajustes->mudarLimite($this->rodada, 3, $this->rh);
        $this->assertSame(['limite_pessoas', '2', '3'], array_slice(array_values($this->s->ajustes->ler($this->rodada, $this->rh)['mudancas'][0]), 0, 3));
    }

    /** One person's day may be several activities in order, and may end after midnight. */
    public function testALineOfTheDemand(): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $linha = $this->linha(['final', 'seguranca-1', 'projeto'], self::SEX, 3, ['inicio' => '20:00', 'fim' => '02:00', 'cargo_id' => $this->cargo('assessor'), 'nota' => ' à noite ']);
        [$l] = $this->s->demandas->listar($this->rodada, $this->rh);
        $this->assertSame([$linha, '2099-03-20 20:00:00', '2099-03-21 02:00:00', true, 3, 0, 'aberta', 'à noite', true], [$l['demanda_id'], $l['inicio'], $l['fim'], $l['horas_proprias'], $l['quantidade'], $l['ocupadas'], $l['estado'], $l['nota'], $l['pode_editar']]);
        $this->assertSame(['Final', 'Tenda 1', 'Projeto'], array_column($l['atividades'], 'nome'));
        $this->assertSame(['assessor', false], [$l['cargo']['codigo'], $l['cargo']['exato']]);

        $this->assertNull($this->s->demandas->mudancas($linha, $this->rh)[0]['antes']);
        $this->s->demandas->fechar($linha, $this->rh);
        $this->s->demandas->fechar($linha, $this->rh);
        $this->assertCount(2, $this->s->demandas->mudancas($linha, $this->rh), 'closing what is closed is no change');
        $this->assertSame('fechada', $this->s->demandas->mudancas($linha, $this->rh)[0]['depois']['estado']);
    }

    /** Each mistake in a line is refused, and nothing is written. */
    public function testLinesThatMakeNoSense(): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $projeto = $this->local('projeto');
        $deOutra = (int) $this->banco->valor('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ? LIMIT 1', [$this->s->rodadas->idDaRodada('exemplo-2098', 'presencial')]);
        $certa = ['atividades' => [$projeto], 'dia' => self::QUA, 'quantidade' => 1];
        foreach ([
            'no activity' => ['atividades' => []], 'twice the same' => ['atividades' => [$projeto, $projeto]], 'of another round' => ['atividades' => [$deOutra]], 'as text' => ['atividades' => [(string) $projeto]],
            'nobody' => ['quantidade' => 0], 'no day' => ['dia' => null], 'before the round' => ['dia' => '2099-03-17'], 'no such day' => ['dia' => '2099-03-32'],
            'only a start' => ['inicio' => '09:00'], 'no duration' => ['inicio' => '09:00', 'fim' => '09:00'], 'no such hour' => ['inicio' => '09:00', 'fim' => '25:00'],
            'no such rank' => ['cargo_id' => 999999999], 'unknown field' => ['horario' => 'manhã'], 'long note' => ['nota' => str_repeat('a', 201)],
        ] as $qual => $erro) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->demandas->salvar($this->rodada, null, $erro + $certa, $this->rh), $qual);
        }
        $this->assertSame(0, $this->quantas('voluntario_demanda'));
    }

    /** Reports are written at home: a line of such a round has no day and no hours, and needs no normal day. */
    public function testARoundOfReports(): void
    {
        $rodada = $this->s->rodadas->idDaRodada('exemplo-2098', 'relatorio-1');
        $relatorio = (int) $this->banco->valor('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ?', [$rodada]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->demandas->salvar($rodada, null, ['atividades' => [$relatorio], 'dia' => '2097-10-01', 'quantidade' => 5], $this->rh));
        $linha = $this->s->demandas->salvar($rodada, null, ['atividades' => [$relatorio], 'quantidade' => 5], $this->rh);
        $this->assertSame([$linha, null, null, null], array_slice(array_values($this->s->demandas->listar($rodada, $this->rh)[0]), 0, 4));
    }

    /**
     * Ana is counted on Projeto on Wednesday, because of what the line says.
     * The line may still get more people and another note. Its day, hours,
     * activity or rank may not change under her, and it cannot be closed.
     * After the result is published HR may do a little more: see
     * AlocacaoMudancasTest.
     */
    public function testALineWithPeopleOnIt(): void
    {
        $this->aprovada('Ana Teste');
        $this->preparar(1);
        $linha = $this->linha('projeto', self::QUA);
        $this->s->selecoes->aprovar($this->s->selecoes->rodar($this->rodada, $this->rh), $this->rh);
        $agora = ['atividades' => [$this->local('projeto')], 'dia' => self::QUA, 'quantidade' => 1];
        foreach ([['dia' => self::QUI], ['inicio' => '09:00', 'fim' => '12:00'], ['atividades' => [$this->local('final')]], ['cargo_id' => $this->cargo('juiz')]] as $mudanca) {
            $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->salvar($this->rodada, $linha, $mudanca + $agora, $this->rh));
        }
        $this->recusa(Recusado::EM_USO, fn() => $this->s->demandas->fechar($linha, $this->rh));
        $this->s->demandas->salvar($this->rodada, $linha, ['quantidade' => 2, 'nota' => 'precisamos de mais um'] + $agora, $this->rh);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->demandas->salvar($this->rodada, $linha, ['quantidade' => 0] + $agora, $this->rh));
        $l = $this->s->demandas->listar($this->rodada, $this->rh)[0];
        $this->assertSame([2, 1], [$l['quantidade'], $l['ocupadas']]);
    }

    /**
     * Leo leads Projeto, and so also Suspensão, below it.
     *
     *     Projeto                 edits
     *     Suspensão               edits
     *     Final, then Projeto     sees, because his activity is in it
     *     Final                   does not see
     *
     * He cannot move a line to an activity that is not his, either.
     */
    public function testWhoLeadsAnActivity(): void
    {
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $this->rh);
        $leo = $this->usuarioCom('leo', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        [$sua, $abaixo, $comum, $alheia] = [$this->linha('projeto', self::QUA), $this->linha('projeto-suspensao', self::QUI), $this->linha(['final', 'projeto'], self::SEX), $this->linha('final', self::SAB)];
        $this->assertSame([$sua => true, $abaixo => true, $comum => false], array_column($this->s->demandas->listar($this->rodada, $leo), 'pode_editar', 'demanda_id'));

        $dados = fn(string $atividade) => ['atividades' => [$this->local($atividade)], 'dia' => self::QUA, 'quantidade' => 4];
        $this->s->demandas->salvar($this->rodada, $sua, $dados('projeto-suspensao'), $leo);
        $this->s->demandas->salvar($this->rodada, null, $dados('projeto'), $leo);
        $this->s->demandas->fechar($abaixo, $leo);
        foreach ([
            fn() => $this->s->demandas->salvar($this->rodada, $sua, $dados('final'), $leo),
            fn() => $this->s->demandas->salvar($this->rodada, $comum, $dados('projeto'), $leo),
            fn() => $this->s->demandas->salvar($this->rodada, null, $dados('final'), $leo),
            fn() => $this->s->demandas->fechar($comum, $leo),
            fn() => $this->s->demandas->mudancas($alheia, $leo),
        ] as $tentar) {
            $this->recusa(Recusado::SEM_PERMISSAO, $tentar);
        }
        $this->assertCount(1, $this->s->demandas->mudancas($comum, $leo));
    }

    /** Leading an activity of one round opens nothing in another round, and a user with no role sees nothing. */
    public function testWhoSeesNoDemand(): void
    {
        $anterior = $this->s->rodadas->idDaRodada('exemplo-2098', 'presencial');
        $de2098 = (int) $this->banco->valor('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ? ORDER BY atividade_id LIMIT 1', [$anterior]);
        $ex = $this->usuarioCom('ex-lider', 'activity_leader', ScopeNode::atividade($de2098));
        $this->assertSame([], $this->s->demandas->listar($anterior, $ex));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->demandas->listar($this->rodada, $ex));
        $juiz = $this->usuarioCom('juiz-comum', 'judge', ScopeNode::evento('96ZX'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->demandas->listar($this->rodada, $juiz));
    }
}
