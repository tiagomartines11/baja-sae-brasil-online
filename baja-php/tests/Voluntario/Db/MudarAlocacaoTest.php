<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Closure;
use PHPUnit\Framework\Attributes\Group;

/**
 * The allocation is never finished: HR changes it until the last hour of the
 * event, and a small change stays small (BAJAAPP-119).
 *
 *     colocar      gives a place to somebody who has none that day
 *     mover        from one place to another
 *     tirar        off a place: to the default activity, or to nothing
 *     trocar       two people take each other's place
 *     substituir   somebody takes the place of somebody else
 *
 * An activity always has room. When the demand has no free place there, HR
 * makes an extra one, for one person, and says why. It is counted apart, so
 * what was planned can still be read: "10 pedidas, mais 1 à mão".
 *
 * What happens to a day that has already begun is in MeioDoDiaTest.
 */
#[Group('voluntarios')]
final class MudarAlocacaoTest extends AlocacaoDbTestCase
{
    /** The total of an activity on Wednesday. @return array{0: int, 1: int, 2: int, 3: int} asked for, of these with somebody, by hand, on the default */
    private function total(string $atividade): array
    {
        foreach ($this->s->alocacoes->quadro($this->rodada, $this->gerente)['totais'] as $t) {
            if ($t['atividade_id'] === $this->local($atividade) && $t['dia'] === self::QUA) {
                return [$t['pedidas'], $t['ocupadas'], $t['a_mao'], $t['no_padrao']];
            }
        }
        return [0, 0, 0, 0];
    }

    private function aqui(string $atividade, ?string $inicio = null, ?string $fim = null): Lugar
    {
        return Lugar::atividade($this->local($atividade), self::QUA, $inicio, $fim);
    }

    // ------------------------------------------------- 1. by hand, anywhere

    /**
     * Projeto asks for one person on Wednesday, and Ana is that one. HR also
     * wants Bia there, so she gets an extra place, with a reason. The demand
     * still reads "1". When Bia leaves, the extra place is gone.
     */
    public function testAnExtraPlace(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $linha = $this->linha('projeto', self::QUA);

        $feito = $this->s->alocacoes->colocar($ana, $this->aqui('projeto'), new Mudanca($this->gerente));
        $this->assertSame([false, [$linha], [1, 1, 0, 0]], [$feito['a_mao'], $this->lugares($ana), $this->total('projeto')], 'the free place of the demand');

        $this->recusa(Recusado::EM_USO, fn() => $this->s->alocacoes->colocar($bia, Lugar::linha($linha), new Mudanca($this->gerente, 'x', mesmoAssim: true)));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($bia, $this->aqui('projeto'), new Mudanca($this->gerente)), 'no reason');
        $feito = $this->s->alocacoes->colocar($bia, $this->aqui('projeto'), new Mudanca($this->gerente, 'Muita fila na prova'));
        $this->assertSame([true, true, []], [$feito['salvou'], $feito['a_mao'], $feito['confirmar']]);
        $this->assertSame([1, 1, 1, 0], $this->total('projeto'));
        [$extra] = $this->lugares($bia);
        $linhas = array_column($this->s->alocacoes->quadro($this->rodada, $this->gerente)['linhas'], null, 'demanda_id');
        $this->assertSame(['mao', 1, 0, ['Bia Teste']], [$linhas[$extra]['tipo'], $linhas[$extra]['quantidade'], $linhas[$extra]['faltam'], array_column($linhas[$extra]['pessoas'], 'nome')]);
        $this->assertSame(['Muita fila na prova', 'mao'], [$this->s->alocacoes->mudancas($bia, $this->rh)[0]['motivo'], $this->s->alocacoes->mudancas($bia, $this->rh)[0]['tipo']]);
        $this->assertSame([[$linha, 1, 1]], array_map(static fn(array $l) => [$l['demanda_id'], $l['quantidade'], $l['ocupadas']], $this->s->demandas->listar($this->rodada, $this->rh)), 'the demand does not have it');

        $this->s->alocacoes->tirar($bia, $extra, Lugar::nenhum(), new Mudanca($this->gerente));
        $this->assertSame([[1, 1, 0, 0], [$linha]], [$this->total('projeto'), array_column($this->s->alocacoes->quadro($this->rodada, $this->gerente)['linhas'], 'demanda_id')]);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->alocacoes->colocar($caio, Lugar::linha($extra), new Mudanca($this->gerente, 'x')));

        // Also when it is the person who leaves the event.
        $this->s->alocacoes->colocar($caio, $this->aqui('projeto'), new Mudanca($this->gerente, 'Muita fila na prova'));
        $this->s->inscricoes->desistir($caio, $this->pessoaDe($caio));
        $this->assertSame([1, 1, 0, 0], $this->total('projeto'));
    }

    /** Where nobody planned anything, at hours of its own. An extra place never takes the free place of the demand at other hours. */
    public function testWithoutAnyDemandAndAtOtherHours(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->s->alocacoes->colocar($ana, $this->aqui('final', '18:00', '02:00'), new Mudanca($this->rh, 'Montagem'));
        $this->mandar($ana);
        $this->assertSame([self::QUA . ' 18:00:00', self::QUI . ' 02:00:00', ['Final']], array_map(fn(string $c) => $this->minha($ana)['dias'][0][$c], ['inicio', 'fim', 'atividades']));
        $this->assertSame([0, 0, 1, 0], $this->total('final'));

        $this->linha('projeto', self::QUA);
        $this->assertTrue($this->s->alocacoes->colocar($bia, $this->aqui('projeto', '08:00', '12:00'), new Mudanca($this->rh, 'Só de manhã'))['a_mao']);

        foreach ([['25:00', '26:00'], ['08:00', '08:00'], ['08:00', null]] as [$inicio, $fim]) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($bia, Lugar::atividade($this->local('final'), self::QUI, $inicio, $fim), new Mudanca($this->rh, 'x')));
        }
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($bia, Lugar::atividade($this->local('final'), '2099-04-01'), new Mudanca($this->rh, 'x')));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->alocacoes->colocar($bia, Lugar::atividade(999999999, self::QUI), new Mudanca($this->rh, 'x')));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($bia, Lugar::nenhum(), new Mudanca($this->rh, 'x')));
    }

    /** By hand is not a way around the rules: Ana is no Juiz, cannot come on Wednesday, and HR keeps Bia away from Projeto. */
    public function testWhatByHandDoesNotGetAround(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => [self::QUI], 'Bia' => null]);
        $linha = $this->linha('projeto', self::QUA, 1, ['cargo_id' => $this->cargo('juiz')]);
        $this->s->relacoes->restringir($this->relacao($bia), 'Irmã na equipe', $this->rh, ['Equipe Inventada'], [$this->catalogo('projeto')]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->colocar($bia, $this->aqui('projeto'), new Mudanca($this->rh, 'porque sim', mesmoAssim: true)));

        $recusa = $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->alocacoes->colocar($ana, $this->aqui('projeto'), new Mudanca($this->rh, 'Falta gente')));
        $this->assertStringContainsString('Fora dos dias ou horários que a pessoa informou. Não tem o cargo que o lugar pede.', $recusa->getMessage());
        $this->s->alocacoes->colocar($ana, $this->aqui('projeto'), new Mudanca($this->rh, 'Falta gente', mesmoAssim: true));
        $this->assertNotContains($linha, $this->lugares($ana), 'the place for a Juiz stays free for one');
        $this->assertSame([1, 0, 1, 0], $this->total('projeto'));
    }

    // ------------------------------------------------ 2. swap and replace

    /** Ana on Projeto and Bia on Final, both lines full. They swap in one step. If one of the two cannot, neither moves. */
    public function testASwap(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        [$projeto, $final, $quinta] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA), $this->linha('final', self::QUI)];
        $this->por($ana, $projeto);
        $this->por($bia, $final);
        $this->por($caio, $quinta);
        $this->s->alocacoes->trocar($ana, $projeto, $bia, $final, new Mudanca($this->gerente));
        $this->assertSame([[$final], [$projeto]], [$this->lugares($ana), $this->lugares($bia)]);

        $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->trocar($ana, $projeto, $bia, $final, new Mudanca($this->gerente)), 'the page was old');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->trocar($ana, $final, $caio, $quinta, new Mudanca($this->gerente)), 'another day');
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->trocar($ana, $final, $ana, $final, new Mudanca($this->gerente)));
        $this->s->relacoes->restringir($this->relacao($ana), 'Teste', $this->rh, [], [$this->catalogo('projeto')]);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->trocar($ana, $final, $bia, $projeto, new Mudanca($this->gerente)));
        $this->assertSame([[$final], [$projeto]], [$this->lugares($ana), $this->lugares($bia)], 'neither moved');
    }

    /** A swap needs no room anywhere: Ana is on an extra place, and Bia on a default activity that is over its maximum and is not the default any more. */
    public function testASwapNeedsNoRoom(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca'), null, $this->rh);
        $this->s->alocacoes->colocarQuemSobrou($this->rodada, self::QUA, [$bia, $caio], new Mudanca($this->rh));
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('final'), null, $this->rh);
        $this->s->alocacoes->colocar($ana, $this->aqui('projeto'), new Mudanca($this->rh, 'Teste'));
        [[$extra], [$padrao]] = [$this->lugares($ana), $this->lugares($bia)];
        $this->s->alocacoes->trocar($ana, $extra, $bia, $padrao, new Mudanca($this->rh));
        $this->assertSame([[$padrao], [$extra], [0, 0, 1, 0], [0, 0, 0, 2]], [$this->lugares($ana), $this->lugares($bia), $this->total('projeto'), $this->total('seguranca')]);
    }

    /**
     * Ana did not come, and Bia takes her place on Projeto. Bia was on Final,
     * which is now empty: HR is told, and says yes. Ana goes to the default.
     */
    public function testAReplacement(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        [$projeto, $final] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUA)];
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca'), null, $this->rh);
        $this->por($ana, $projeto);
        $this->por($bia, $final);
        $trocar = fn(Mudanca $como) => $this->s->alocacoes->substituir($ana, $projeto, $bia, Lugar::padrao(self::QUA), $como);
        $this->assertStringContainsString('Quem entra deixa vago o seu lugar em Final.', $this->recusa(Recusado::CONFIRMAR, fn() => $trocar(new Mudanca($this->rh)))->getMessage());
        $trocar(new Mudanca($this->rh, 'Ana avisou que chega tarde', mesmoAssim: true));
        $this->assertSame([[$projeto], [0, 0, 0, 1], [1, 0, 0, 0]], [$this->lugares($bia), $this->total('seguranca'), $this->total('final')]);

        // Somebody with nothing to do, or on the default, leaves nothing empty.
        $this->s->alocacoes->substituir($bia, $projeto, $caio, Lugar::nenhum(), new Mudanca($this->rh));
        $this->s->alocacoes->substituir($caio, $projeto, $ana, Lugar::nenhum(), new Mudanca($this->rh));
        $this->assertSame([[$projeto], [], []], array_map($this->lugares(...), [$ana, $bia, $caio]));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->substituir($ana, $projeto, $ana, Lugar::nenhum(), new Mudanca($this->rh)));
    }

    // -------------------------------------------- 3. change, and tell them

    /**
     * EVERYTHING WAS SENT, and four people confirmed. HR then makes each of
     * the changes, and tells whom it touches. In the database, not one row of
     * the others may change: their places, versions and answers.
     */
    public function testNobodyElseChanges(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio, 'Davi' => $davi, 'Eva' => $eva] = $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null, 'Davi' => null, 'Eva' => null]);
        [$projeto, $final] = [$this->linha('projeto', self::QUA, 2), $this->linha('final', self::QUA, 2)];
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca'), null, $this->rh);
        foreach ([[$ana, $projeto], [$bia, $projeto], [$caio, $final], [$davi, $final]] as [$quem, $linha]) {
            $this->por($quem, $linha);
            $this->por($quem, $this->linha('final', self::QUI));
        }
        $this->por($eva, $this->linha('final', self::QUI));
        $this->mandar(...array_values($gente));
        array_map(fn(int $c) => $this->confirmar($c), [$ana, $bia, $caio, $davi]);

        $tudo = fn(int $c): array => [
            $this->banco->linhas('SELECT * FROM voluntario_alocacao WHERE candidatura_id = ? ORDER BY 1', [$c]), $this->banco->linhas('SELECT * FROM voluntario_alocacao_envio WHERE candidatura_id = ? ORDER BY 1', [$c]),
            $this->banco->linhas('SELECT r.* FROM voluntario_alocacao_resposta r JOIN voluntario_alocacao_envio USING (envio_id) WHERE candidatura_id = ? ORDER BY 1', [$c]), $this->banco->linhas('SELECT * FROM voluntario_candidatura WHERE candidatura_id = ?', [$c]),
            $this->banco->linhas('SELECT * FROM voluntario_email WHERE candidatura_id = ? ORDER BY 1', [$c]), $this->minha($c), $this->situacao($c),
        ];
        $onde = fn(int $c): int => (int) $this->banco->valor('SELECT demanda_id FROM voluntario_alocacao a JOIN voluntario_demanda USING (demanda_id) WHERE candidatura_id = ? AND dia = ? AND encerrada_em IS NULL', [$c, self::QUA]);
        $como = fn(): Mudanca => new Mudanca($this->rh, 'Teste', mesmoAssim: true, avisar: true);
        $a = $this->s->alocacoes;
        /** @var array<string, array{0: int[], 1: Closure}> $mudancas who each one touches */
        $mudancas = [
            'colocar' => [[$eva], fn() => $a->colocar($eva, $this->aqui('projeto'), $como())],
            'mover' => [[$ana], fn() => $a->mover($ana, $onde($ana), $this->aqui('seguranca'), $como())],
            'trocar' => [[$ana, $bia], fn() => $a->trocar($ana, $onde($ana), $bia, $onde($bia), $como())],
            'substituir' => [[$caio, $eva], fn() => $a->substituir($caio, $onde($caio), $eva, Lugar::nenhum(), $como())],
            'tirar' => [[$davi], fn() => $a->tirar($davi, $onde($davi), Lugar::padrao(self::QUA), $como())],
            'colocarQuemSobrou' => [[$caio], fn() => $a->colocarQuemSobrou($this->rodada, self::QUA, [$caio], $como())],
        ];
        foreach ($mudancas as $nome => [$tocadas, $mudar]) {
            $outros = array_diff($gente, $tocadas);
            $antes = array_map($tudo, $outros);
            $versoes = array_map(fn(int $c) => $this->minha($c)['numero'], $tocadas);
            $feito = $mudar();
            $this->assertSame($antes, array_map($tudo, $outros), $nome);
            $this->assertEqualsCanonicalizing($tocadas, array_column($feito['pessoas'], 'candidatura_id'), $nome);
            $this->assertSame(array_fill(0, count($tocadas), true), array_column($feito['pessoas'], 'avisada'), $nome);
            $this->assertSame(array_map(static fn(int $v) => $v + 1, $versoes), array_map(fn(int $c) => $this->minha($c)['numero'], $tocadas), $nome);
            foreach ($tocadas as $c) {
                $this->assertSame('sem_resposta', $this->situacao($c), $nome);
            }
        }
    }

    /**
     * Changing without telling goes on being possible. Later HR changes
     * something else about Ana and tells her. She gets one version with both,
     * and HR reads before which other changes go along.
     */
    public function testEarlierChangesGoAlong(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        [$quarta, $quinta] = [$this->linha('projeto', self::QUA), $this->linha('projeto', self::QUI)];
        $this->por($ana, $quarta);
        $this->por($ana, $quinta);
        $this->mandar($ana);
        $dias = static fn(array $mudancas) => array_map(static fn(array $m) => [$m['dia'], $m['antes']['atividades'] ?? null, $m['agora']['atividades'] ?? null], $mudancas);

        $um = $this->s->alocacoes->mover($ana, $quarta, $this->aqui('final'), new Mudanca($this->rh, 'Teste'));
        $this->assertSame([[[self::QUA, ['Projeto'], ['Final']]], [], false], [$dias($um['pessoas'][0]['mudancas']), $um['pessoas'][0]['outras_mudancas'], $um['pessoas'][0]['avisada']]);
        $this->assertSame([1, ['Projeto']], [$this->minha($ana)['numero'], $this->minha($ana)['dias'][0]['atividades']]);
        $dois = $this->s->alocacoes->tirar($ana, $quinta, Lugar::nenhum(), new Mudanca($this->rh, avisar: true));
        $this->assertSame([[[self::QUI, ['Projeto'], null]], [[self::QUA, ['Projeto'], ['Final']]], true], [$dias($dois['pessoas'][0]['mudancas']), $dias($dois['pessoas'][0]['outras_mudancas']), $dois['pessoas'][0]['avisada']]);
        $this->assertSame([2, [self::QUA]], [$this->minha($ana)['numero'], array_column($this->minha($ana)['dias'], 'dia')]);
        $this->assertSame(1, $this->quantas('voluntario_email', "chave LIKE 'alocacao:%' AND estado = 'pendente' AND candidatura_id = $ana AND chave = (SELECT CONCAT('alocacao:', MAX(envio_id)) FROM voluntario_alocacao_envio)"));
    }

    /** To another place in the same activity, at the same hours: there is nothing to tell her. */
    public function testNothingToTell(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $linha = $this->linha('seguranca', self::QUA));
        $this->mandar($ana);
        $this->confirmar($ana);
        [$p] = $this->s->alocacoes->mover($ana, $linha, Lugar::linha($this->linha('seguranca', self::QUA)), new Mudanca($this->rh, avisar: true))['pessoas'];
        $this->assertSame([[], false, null, 'confirmada'], [$p['mudancas'], $p['avisada'], $p['nao_avisa'], $this->situacao($ana)]);
    }

    /** Whoever may not send may still change. What needs a telephone call has the number and the name. */
    public function testWhoMayTell(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $linha = $this->linha('projeto', self::QUA);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($linha), new Mudanca($this->gerente, avisar: true)));
        $this->assertSame([], $this->lugares($ana));
        [$p] = $this->s->alocacoes->colocar($ana, Lugar::linha($linha), new Mudanca($this->gerente))['pessoas'];
        $this->assertSame(['Ana Teste', $this->pessoaDe($ana), $this->banco->valor('SELECT telefone FROM pessoa WHERE pessoa_id = ?', [$this->pessoaDe($ana)]), null], [$p['nome'], $p['pessoa_id'], $p['telefone'], $p['foto']]);
    }

    /**
     * HR decided that Ana stays away from Projeto, and she is still there on
     * Thursday. A new version would tell her to go. So she cannot be told
     * about the swap on Wednesday: nothing is saved, and HR reads who and why.
     * HR may save it and tell only Bia.
     */
    public function testSomebodyWhoCannotBeTold(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        [$final, $seguranca] = [$this->linha('final', self::QUA), $this->linha('seguranca', self::QUA)];
        $this->por($ana, $final);
        $this->por($bia, $seguranca);
        $this->por($ana, $this->linha('projeto', self::QUI));
        $this->mandar($ana, $bia);
        $this->s->relacoes->restringir($this->relacao($ana), 'Teste', $this->rh, [], [$this->catalogo('projeto')]);

        $feito = $this->s->alocacoes->trocar($ana, $final, $bia, $seguranca, new Mudanca($this->rh, avisar: true));
        $porque = array_column($feito['pessoas'], 'nao_avisa', 'nome');
        $this->assertSame([false, null, [$final]], [$feito['salvou'], $porque['Bia Teste'], $this->lugares($ana) === [] ? [] : [$this->lugares($ana)[0]]]);
        $this->assertStringContainsString('o RH decidiu que ela fica fora', $porque['Ana Teste']);
        $this->assertSame([1, 1], [$this->minha($ana)['numero'], $this->minha($bia)['numero']]);

        $feito = $this->s->alocacoes->trocar($ana, $final, $bia, $seguranca, new Mudanca($this->rh, avisar: true, semAvisar: [$ana]));
        $this->assertSame([true, ['Ana Teste' => false, 'Bia Teste' => true]], [$feito['salvou'], array_column($feito['pessoas'], 'avisada', 'nome')]);
        $this->assertSame([1, 2, 'mudou'], [$this->minha($ana)['numero'], $this->minha($bia)['numero'], $this->situacao($ana)]);
    }

    /** The page shows what will happen first. That saves nothing. If somebody else changed Ana meanwhile, the button is refused. */
    public function testThePreview(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => [self::QUA], 'Bia' => null]);
        [$projeto, $quinta] = [$this->linha('projeto', self::QUA), $this->linha('final', self::QUI)];
        $this->por($ana, $projeto);
        $linhas = $this->quantas('voluntario_demanda');
        $mover = fn(Mudanca $como) => $this->s->alocacoes->mover($ana, $projeto, Lugar::atividade($this->local('projeto'), self::QUI), $como);
        $previa = $mover(new Mudanca($this->rh, avisar: true, ensaio: true));
        $this->assertSame([false, ['Fora dos dias ou horários que a pessoa informou.'], true, '10:00'], [$previa['salvou'], $previa['confirmar'], $previa['a_mao'], $previa['agora']]);
        $this->assertSame([[self::QUA], [self::QUI], $previa['confirmar']], [array_column($previa['pessoas'][0]['antes'], 'dia'), array_column($previa['pessoas'][0]['agora'], 'dia'), $previa['pessoas'][0]['confirmar']]);
        $this->assertSame([[$projeto], $linhas, null], [$this->lugares($ana), $this->quantas('voluntario_demanda'), $this->minha($ana)]);

        // Bia gets something else to do, which says nothing about Ana.
        $this->por($bia, $quinta);
        $this->assertSame($previa['impressao'], $mover(new Mudanca($this->rh, avisar: true, ensaio: true))['impressao']);
        $this->s->alocacoes->colocar($ana, Lugar::atividade($this->local('final'), self::SEX), new Mudanca($this->rh, 'Teste', mesmoAssim: true));
        $this->recusa(Recusado::DESATUALIZADO, fn() => $mover(new Mudanca($this->rh, 'Teste', mesmoAssim: true, impressao: $previa['impressao'])));
        $de_novo = $mover(new Mudanca($this->rh, ensaio: true));
        $this->assertTrue($mover(new Mudanca($this->rh, 'Teste', mesmoAssim: true, impressao: $de_novo['impressao']))['salvou']);
    }

    /** Who changed and was not told. Bia said that she cannot, and HR moved her: "nao_pode" alone would hide that she has to be told. */
    public function testWhoIsStillToBeTold(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $linha = $this->linha('projeto', self::QUA, 3);
        $this->por($ana, $linha);
        $this->por($bia, $linha);
        $this->mandar($ana, $bia);
        $this->naoPosso($bia, [self::QUA]);
        $porAvisar = fn() => array_column($this->s->enviosAlocacao->previa($this->rodada, 'por_avisar', $this->gerente)->itens, 'candidatura_id');
        $this->assertSame([], $porAvisar());
        $this->s->alocacoes->mover($bia, $linha, $this->aqui('final'), new Mudanca($this->rh, 'Teste', mesmoAssim: true));
        $this->por($caio, $linha);
        $this->assertSame([[$bia, $caio], 'nao_pode'], [$porAvisar(), $this->situacao($bia)]);
        $resumo = $this->s->enviosAlocacao->resumo($this->rodada, $this->gerente);
        $this->assertSame([2, 2], [$resumo['por_avisar'], $resumo['avisadas']]);
    }

    // -------------------------------------------- 4. the default activity

    /**
     * Segurança is the default on Wednesday, with room for two. Ana and Bia
     * have nothing to do. HR keeps Davi away from Segurança, and Eva cannot
     * come that day. HR sees all of that, and says yes to the first two.
     *
     * Pressed twice, the second time is told to look at the list again, and
     * not that Segurança is full: it is full of these same people.
     */
    public function testWhoeverIsLeft(): void
    {
        ['Ana' => $ana, 'Bia' => $bia, 'Davi' => $davi, 'Eva' => $eva] = $this->comLugar(['Ana' => null, 'Bia' => null, 'Davi' => null, 'Eva' => [self::QUI]]);
        $this->banco->executar('UPDATE voluntario_disponibilidade SET fim = ? WHERE candidatura_id = ?', [self::QUI . ' 00:00:00', $davi]);
        $this->s->relacoes->restringir($this->relacao($davi), 'Teste', $this->rh, [], [$this->catalogo('seguranca')]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->quemSobrou($this->rodada, self::QUA, $this->gerente));
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca'), 2, $this->rh);

        $sobrou = $this->s->alocacoes->quemSobrou($this->rodada, self::QUA, $this->gerente);
        $this->assertSame(['Segurança', 2, 2, [$ana, $bia], [$davi], 1], [$sobrou['atividade'], $sobrou['maximo'], $sobrou['vagas'], array_column($sobrou['cabem'], 'candidatura_id'), array_column($sobrou['nao'], 'candidatura_id'), $sobrou['outros_dias']]);
        $this->assertSame(['O RH decidiu que a pessoa fica fora desta atividade.'], $sobrou['nao'][0]['motivos']);
        $this->assertSame([], $this->lugares($ana), 'nobody moved');

        $colocar = fn(array $quem, bool $avisar = false) => $this->s->alocacoes->colocarQuemSobrou($this->rodada, self::QUA, $quem, new Mudanca($this->rh, avisar: $avisar));
        $this->recusa(Recusado::DESATUALIZADO, fn() => $colocar([$ana, $davi]));
        $this->recusa(Recusado::DESATUALIZADO, fn() => $colocar([$ana, $eva]));
        $this->assertSame([], $this->lugares($ana), 'all of them or nobody');
        $feito = $colocar([$ana, $bia], avisar: true);
        $this->assertSame([[true, true], [0, 0, 0, 2], ['Segurança']], [array_column($feito['pessoas'], 'avisada'), $this->total('seguranca'), $this->minha($ana)['dias'][0]['atividades']]);
        $this->recusa(Recusado::DESATUALIZADO, fn() => $colocar([$ana]));

        // It is not demand: never missing, never suggested, and not in what the demand page adds up.
        $quadro = $this->s->alocacoes->quadro($this->rodada, $this->gerente);
        $this->assertSame([['padrao', 2, 0], []], [[$quadro['linhas'][0]['tipo'], $quadro['linhas'][0]['quantidade'], $quadro['linhas'][0]['faltam']], $quadro['faltam']]);
        $this->assertSame([], $this->s->demandas->listar($this->rodada, $this->rh));
    }

    /** Ana is on Segurança, the default. Then HR makes Final the default. Ana stays where she is, Bia goes to Final, and "to the default" now takes Ana to Final too. */
    public function testTheDefaultOfBefore(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $padrao = fn(string $atividade) => $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local($atividade), null, $this->rh);
        $padrao('seguranca');
        $this->s->alocacoes->colocar($ana, Lugar::padrao(self::QUA), new Mudanca($this->gerente));
        $padrao('final');
        $this->s->alocacoes->colocar($bia, Lugar::padrao(self::QUA), new Mudanca($this->gerente));
        $this->assertSame([[0, 0, 0, 1], [0, 0, 0, 1]], [$this->total('seguranca'), $this->total('final')]);
        $this->s->alocacoes->tirar($ana, $this->lugares($ana)[0], Lugar::padrao(self::QUA), new Mudanca($this->gerente));
        $this->assertSame([[0, 0, 0, 0], [0, 0, 0, 2]], [$this->total('seguranca'), $this->total('final')]);
    }

    /** Its maximum counts for whoever is put there by hand too. Off the default, to a place of the demand, is one step. */
    public function testTheDefaultByHand(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca'), 1, $this->rh);
        $this->por($ana, $projeto = $this->linha('projeto', self::QUA));
        $this->s->alocacoes->tirar($ana, $projeto, Lugar::padrao(self::QUA), new Mudanca($this->gerente));
        $this->recusa(Recusado::EM_USO, fn() => $this->s->alocacoes->colocar($bia, Lugar::padrao(self::QUA), new Mudanca($this->gerente, 'x', mesmoAssim: true)));
        $this->recusa(Recusado::EM_USO, fn() => $this->s->alocacoes->colocarQuemSobrou($this->rodada, self::QUA, [$bia], new Mudanca($this->gerente)));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->colocar($bia, Lugar::padrao(self::QUI), new Mudanca($this->gerente)));
        $this->assertSame([$projeto], array_column($this->s->alocacoes->sugerir($this->rodada, $this->gerente), 'demanda_id'), 'only the place of the demand is suggested');
        [$padrao] = $this->lugares($ana);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->alocacoes->tirar($ana, $padrao, Lugar::padrao(self::QUA), new Mudanca($this->gerente)));
        $this->s->alocacoes->mover($ana, $padrao, Lugar::linha($projeto), new Mudanca($this->gerente));
        $this->assertSame([[$projeto], [0, 0, 0, 0]], [$this->lugares($ana), $this->total('seguranca')]);
    }
}
