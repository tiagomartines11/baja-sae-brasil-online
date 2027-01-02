<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\AlcadaLider;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who leads an activity moves people among the activities they lead
 * (BAJAAPP-174). The scene is the one of LiderDbTestCase:
 *
 *     Segurança (Leo leads it)
 *       Tenda 1        2 asked for:  Ana, Bia
 *       Tenda 2        1 asked for:  Caio
 *     Projeto          1 asked for:  Davi
 *
 * Each change is first rehearsed ("ensaio"): nothing is saved, and the answer
 * says what would happen. Then the same is sent again to save it.
 *
 * The tests come in four groups: what Leo can do, who is told, what he cannot
 * do, and what he is not told.
 */
#[Group('voluntarios')]
final class AlocacaoLiderTest extends LiderDbTestCase
{
    use AcoesSimultaneas;

    // ---- What he can do ----------------------------------------------------

    /**
     * It rains at Tenda 2, and Leo needs one more person there. Both tents have
     * everybody that was asked for, and that does not stop him: Ana goes to an
     * extra place. He reads the new numbers before saying yes, and gives no reason.
     */
    public function testBothTentsAreFull(): void
    {
        $previa = $this->mover('Ana', 'seguranca-2', ensaio: true);
        $this->assertSame([false, [], true], [$previa['salvou'], $previa['confirmar'], $previa['a_mao']]);
        $this->assertSame([['Tenda 1', '2 de 2', '1 de 2'], ['Tenda 2', '1 de 1', '2 de 1']], array_map(static fn(array $c) => [$c['atividade'], $c['antes'], $c['depois']], $previa['contagens']));
        $this->assertSame(['Tenda 1'], $this->onde('Ana'), 'a rehearsal saves nothing');

        $this->assertTrue($this->mover('Ana', 'seguranca-2', impressao: $previa['impressao'])['salvou']);
        $this->assertSame(['Tenda 2'], $this->onde('Ana'));
        $this->assertSame([['lider', null]], array_map(static fn(array $a) => [$a['origem'], $a['motivo']], $this->banco->linhas('SELECT origem, motivo FROM voluntario_alocacao WHERE candidatura_id = ? AND encerrada_em IS NULL', [$this->gente['Ana']])));
        // HR sees who did it, and can undo it.
        $this->assertSame('zzrbac_leo', $this->s->alocacoes->mudancas($this->gente['Ana'], $this->rh)[1]['quem']);
        $this->rhMove('Ana', 'seguranca-1');
        $this->assertSame([$this->tenda1], $this->lugares($this->gente['Ana']));
    }

    /** A place that somebody asked for is free in Tenda 2. Ana fills it, and no extra place is made. */
    public function testAFreePlaceIsUsedFirst(): void
    {
        $this->rhMove('Caio', 'final');
        $this->mover('Ana', 'seguranca-2');
        $this->assertSame([$this->tenda2], $this->lugares($this->gente['Ana']));
    }

    /** Tenda 2 is where people with nothing else to do go on Wednesday. It is full, so Ana joins those people. */
    public function testTheDefaultActivityOfTheDay(): void
    {
        $this->s->lugaresPadrao->definir($this->rodada, self::QUA, $this->local('seguranca-2'), 1, $this->rh);
        $feito = $this->mover('Ana', 'seguranca-2');
        $this->assertFalse($feito['a_mao']);
        $this->assertSame('padrao', $this->banco->valor('SELECT tipo FROM voluntario_demanda WHERE demanda_id = ?', [$this->lugares($this->gente['Ana'])[0]]));
        // It takes one person only. Bia gets an extra place.
        $this->assertTrue($this->mover('Bia', 'seguranca-2')['a_mao']);
    }

    /** Bia and Caio change places. Nobody new is needed, and the numbers stay. */
    public function testASwap(): void
    {
        $trocar = fn(Mudanca $como) => $this->s->alocacaoLider->trocar($this->gente['Bia'], $this->tenda1, $this->gente['Caio'], $this->tenda2, $como);
        $previa = $trocar(Mudanca::doLider($this->leo, ensaio: true));
        $this->assertSame([['2 de 2', '2 de 2'], ['1 de 1', '1 de 1']], array_map(static fn(array $c) => [$c['antes'], $c['depois']], $previa['contagens']));
        $trocar(Mudanca::doLider($this->leo, impressao: $previa['impressao']));
        $this->assertSame([['Tenda 2'], ['Tenda 1']], [$this->onde('Bia'), $this->onde('Caio')]);
    }

    /** It is noon on Wednesday, and Ana has been in Tenda 1 since 08:00. Leo says until when, as HR would, and her morning stays with her. */
    public function testAPlaceThatHasStarted(): void
    {
        $this->as('12:00');
        $this->assertSame('12:00', $this->mover('Ana', 'seguranca-2', ensaio: true)['pessoas'][0]['ate_sugerido']);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->mover('Ana', 'seguranca-2'));
        $this->mover('Ana', 'seguranca-2', trabalhouAte: [$this->gente['Ana'] => '11:30']);
        $this->assertSame(self::QUA . ' 11:30:00', $this->banco->valor('SELECT trabalhou_ate FROM voluntario_alocacao WHERE candidatura_id = ? AND demanda_id = ?', [$this->gente['Ana'], $this->tenda1]));
        $this->assertSame([self::QUA . ' 11:30:00'], array_column(array_merge(...array_column($this->quadroDe('Ana'), 'pessoas')), 'inicio'), 'on his page she is in Tenda 2 from then on');
    }

    /** Tenda 2 asks for a judge, and Ana is an assessor. It is for Leo to decide: he reads it and says yes. HR reads what he confirmed. */
    public function testWhatHeReadsAndConfirms(): void
    {
        $this->rhMove('Caio', 'final');
        $this->s->demandas->fechar($this->tenda2, $this->rh);
        $this->linha('seguranca-2', self::QUA, 1, ['cargo_id' => $this->cargo('juiz')]);
        $previa = $this->mover('Ana', 'seguranca-2', ensaio: true);
        $this->assertCount(1, $previa['confirmar']);
        $recusa = $this->recusa(Recusado::CONFIRMAR, fn() => $this->mover('Ana', 'seguranca-2'));
        $this->assertStringContainsString($previa['confirmar'][0], $recusa->getMessage());
        $this->mover('Ana', 'seguranca-2', confirmou: true);
        $this->assertSame("[Confirmado: {$previa['confirmar'][0]}]", $this->motivoDe('Ana'));
    }

    // ---- Who is told -------------------------------------------------------

    /**
     * Ana said that she is coming. Leo moves her from Tenda 1 to Tenda 2, and she
     * is told at once: a new version on her page, and an e-mail. It is still
     * Segurança, on the same day and at the same hours, so her "confirmada" stays
     * and nobody asks her again. HR has nobody left to tell.
     */
    public function testThePersonIsToldAtOnceAndKeepsTheAnswer(): void
    {
        $this->confirmar($this->gente['Ana']);
        $previa = $this->mover('Ana', 'seguranca-2', ensaio: true)['pessoas'][0];
        $this->assertSame([true, null, 1], [$previa['a_avisar'], $previa['nao_avisa'], count($previa['mudancas'])]);
        $this->assertSame(1, $this->minha($this->gente['Ana'])['numero'], 'a rehearsal tells nobody');

        $this->assertTrue($this->mover('Ana', 'seguranca-2')['pessoas'][0]['avisada']);
        $minha = $this->minha($this->gente['Ana']);
        $this->assertSame([2, ['Tenda 2'], ['Segurança']], [$minha['numero'], $minha['dias'][0]['atividades'], $minha['dias'][0]['topos']]);
        $this->assertSame(['confirmada', 'confirmada'], [$minha['resposta'], $this->situacao($this->gente['Ana'])]);
        $this->assertSame(1, $this->quantas('voluntario_email', "estado = 'pendente' AND chave LIKE 'alocacao:%'"));
        $this->assertSame(0, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar']);
    }

    /** Bia had not answered, and Caio cannot come on Wednesday. They change places: both are told, and what each of them said, or did not say, is the same as before. */
    public function testASwapKeepsBothAnswers(): void
    {
        $this->naoPosso($this->gente['Caio'], [self::QUA], 'Tenho prova');
        $feito = $this->s->alocacaoLider->trocar($this->gente['Bia'], $this->tenda1, $this->gente['Caio'], $this->tenda2, Mudanca::doLider($this->leo, confirmou: true));
        $this->assertSame([true, true], array_column($feito['pessoas'], 'avisada'));
        $this->assertSame(['sem_resposta', 'nao_pode'], [$this->situacao($this->gente['Bia']), $this->situacao($this->gente['Caio'])]);
        $this->assertSame([['Tenda 2'], ['Tenda 1']], [$this->minha($this->gente['Bia'])['dias'][0]['atividades'], $this->minha($this->gente['Caio'])['dias'][0]['atividades']]);
    }

    /**
     * What Ana answered was about a day, its hours and a main activity. When one
     * of them is another now, she is asked again. Leo leads Projeto too: from
     * Tenda 1 to Projeto it is another main activity. And at noon, with her
     * morning done in Tenda 1, Tenda 2 is only for the afternoon: other hours.
     */
    #[DataProvider('perguntadasDeNovo')]
    public function testSomebodyWhoIsAskedAgain(string $hora, string $dia, string $para, array $trabalhouAte): void
    {
        $this->s->lideres->nomear($this->local('projeto'), (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_atividade_lider'), $this->rh);
        $this->confirmar($this->gente['Ana']);
        $this->as($hora, $dia);
        $this->assertTrue($this->mover('Ana', $para, trabalhouAte: $trabalhouAte === [] ? [] : [$this->gente['Ana'] => $trabalhouAte[0]])['pessoas'][0]['avisada']);
        $minha = $this->minha($this->gente['Ana']);
        $this->assertSame([2, null, 'sem_resposta'], [$minha['numero'], $minha['resposta'], $this->situacao($this->gente['Ana'])]);
    }

    public static function perguntadasDeNovo(): array
    {
        return [
            'another main activity' => ['10:00', '2099-03-17', 'projeto', []],
            'the same one, in the middle of the day' => ['12:00', self::QUA, 'seguranca-2', ['12:00']],
        ];
    }

    /**
     * HR swapped Bia and Caio and did not tell them yet. Leo swaps them back. Both
     * are again where their page always said, so there is nothing to send. Nor does
     * Leo read "fale com ela", because nobody has anything new to hear. And HR, which
     * had two people to tell, has nobody now.
     */
    public function testASwapBackToWhatTheyHadRead(): void
    {
        $porAvisar = fn(): int => $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar'];
        $leem = fn(): array => array_map(fn(string $nome): array => [$this->minha($this->gente[$nome])['numero'], $this->minha($this->gente[$nome])['dias'][0]['atividades']], ['Bia', 'Caio']);
        $this->s->alocacoes->trocar($this->gente['Bia'], $this->tenda1, $this->gente['Caio'], $this->tenda2, new Mudanca($this->gerente));
        $this->assertSame([2, [[1, ['Tenda 1']], [1, ['Tenda 2']]]], [$porAvisar(), $leem()], 'they are somewhere else now, and do not know it');

        foreach ([true, false] as $ensaio) {
            $feito = $this->s->alocacaoLider->trocar($this->gente['Bia'], $this->tenda2, $this->gente['Caio'], $this->tenda1, Mudanca::doLider($this->leo, ensaio: $ensaio));
            $this->assertSame([[false, false, null], [false, false, null]], array_map(static fn(array $p) => [$p['a_avisar'], $p['avisada'], $p['nao_avisa']], $feito['pessoas']));
        }
        $this->assertSame([['Tenda 1'], ['Tenda 2']], [$this->onde('Bia'), $this->onde('Caio')]);
        $this->assertSame([0, [[1, ['Tenda 1']], [1, ['Tenda 2']]]], [$porAvisar(), $leem()], 'what they read was right all the time');
    }

    /**
     * HR moved Ana on Thursday and did not send it yet. A message now would
     * tell her about Thursday too, and when to do that is for HR to say. So Leo's
     * change is saved, she is not told, he reads that, and HR has her on the list
     * of who has to be told. The same for somebody HR never told anything.
     */
    #[DataProvider('naoAvisadas')]
    public function testSomebodyWhoIsNotTold(Closure $antes): void
    {
        $antes->call($this);
        $enviadas = $this->quantas('voluntario_alocacao_envio');
        $previa = $this->mover('Ana', 'seguranca-2', ensaio: true)['pessoas'][0];
        $this->assertSame([false, AlcadaLider::NAO_AVISADA, []], [$previa['a_avisar'], $previa['nao_avisa'], $previa['outras_mudancas']], 'he does not read what HR has not sent');
        $feito = $this->mover('Ana', 'seguranca-2');
        $this->assertSame([true, false], [$feito['salvou'], $feito['pessoas'][0]['avisada']]);
        $this->assertSame([['Tenda 2'], $enviadas], [array_slice($this->onde('Ana'), -1), $this->quantas('voluntario_alocacao_envio')]);
        $porAvisar = $this->s->enviosAlocacao->previa($this->rodada, 'por_avisar', $this->rh)->itens;
        $this->assertContains($this->gente['Ana'], array_column($porAvisar, 'candidatura_id'));
    }

    public static function naoAvisadas(): array
    {
        return [
            'HR has a change that it did not send' => [function (): void {
                $this->por($this->gente['Ana'], $this->linha('final', self::QUI));
            }],
            'HR told her nothing so far' => [function (): void {
                $this->banco->executar('DELETE FROM voluntario_alocacao_envio WHERE candidatura_id = ?', [$this->gente['Ana']]);
            }],
        ];
    }

    /** The telephone is there only for who said that they are coming, on his page and in the answer to a change. */
    public function testTheTelephone(): void
    {
        $telefones = fn() => [$this->mover('Ana', 'seguranca-2', ensaio: true)['pessoas'][0]['telefone'], $this->quadroDe('Ana')[0]['pessoas'][0]['telefone']];
        $this->assertSame([null, null], $telefones());
        $this->confirmar($this->gente['Ana']);
        $this->assertNotContains(null, $telefones());
    }

    // ---- What he cannot do -------------------------------------------------

    /**
     * Each of these is refused by the service itself, whatever page or program
     * asks for it. After each one, everybody is where they were.
     */
    #[DataProvider('foraDoAlcance')]
    public function testWhatIsNotHis(string $motivo, Closure $tentativa): void
    {
        $antes = $this->banco->linhas('SELECT * FROM voluntario_alocacao ORDER BY alocacao_id');
        foreach ([true, false] as $ensaio) {
            $this->recusa($motivo, fn() => $tentativa->call($this, $this->s->alocacoes, Mudanca::doLider($this->leo, true, [], $ensaio)));
        }
        $this->assertSame($antes, $this->banco->linhas('SELECT * FROM voluntario_alocacao ORDER BY alocacao_id'));
    }

    public static function foraDoAlcance(): array
    {
        $nao = Recusado::SEM_PERMISSAO;
        return [
            'somebody of another area' => [$nao, fn($a, $como) => $a->mover($this->gente['Davi'], $this->projeto, Lugar::atividade($this->local('seguranca-1'), self::QUA), $como)],
            'to another area' => [$nao, fn($a, $como) => $a->mover($this->gente['Ana'], $this->tenda1, Lugar::atividade($this->local('projeto'), self::QUA), $como)],
            'to another area, same hours' => [$nao, fn($a, $como) => $a->mover($this->gente['Ana'], $this->tenda1, Lugar::mesmasHoras($this->local('final')), $como)],
            'a swap with another area' => [$nao, fn($a, $como) => $a->trocar($this->gente['Ana'], $this->tenda1, $this->gente['Davi'], $this->projeto, $como)],
            'the same swap, the other way round' => [$nao, fn($a, $como) => $a->trocar($this->gente['Davi'], $this->projeto, $this->gente['Ana'], $this->tenda1, $como)],
            'an activity that does not exist' => [Recusado::NAO_EXISTE, fn($a, $como) => $a->mover($this->gente['Ana'], $this->tenda1, Lugar::mesmasHoras(999999), $como)],
            'a place that does not exist' => [$nao, fn($a, $como) => $a->mover($this->gente['Ana'], 999999, Lugar::mesmasHoras($this->local('seguranca-2')), $como)],
            'somebody who is not there any more' => [Recusado::ESTADO, fn($a, $como) => $a->mover($this->gente['Caio'], $this->tenda1, Lugar::mesmasHoras($this->local('seguranca-2')), $como)],
            'somebody who does not exist' => [$nao, fn($a, $como) => $a->mover(999999, $this->tenda1, Lugar::mesmasHoras($this->local('seguranca-2')), $como)],
            'another day' => [Recusado::VALOR_INVALIDO, fn($a, $como) => $a->mover($this->gente['Ana'], $this->tenda1, Lugar::atividade($this->local('seguranca-2'), self::QUI), $como)],
            'other hours' => [Recusado::VALOR_INVALIDO, fn($a, $como) => $a->mover($this->gente['Ana'], $this->tenda1, Lugar::atividade($this->local('seguranca-2'), self::QUA, '10:00', '12:00'), $como)],
            'the activity they are in already' => [Recusado::VALOR_INVALIDO, fn($a, $como) => $a->mover($this->gente['Ana'], $this->tenda1, Lugar::mesmasHoras($this->local('seguranca-1')), $como)],
            'off the day' => [$nao, fn($a, $como) => $a->tirar($this->gente['Ana'], $this->tenda1, Lugar::nenhum(), $como)],
            'on a day with nothing' => [$nao, fn($a, $como) => $a->colocar($this->gente['Ana'], Lugar::atividade($this->local('seguranca-2'), self::QUI), $como)],
            'somebody in the place of another' => [$nao, fn($a, $como) => $a->substituir($this->gente['Ana'], $this->tenda1, $this->gente['Davi'], Lugar::nenhum(), $como)],
            'everybody who has nothing to do' => [$nao, fn($a, $como) => $a->colocarQuemSobrou($this->rodada, self::QUI, [$this->gente['Ana']], $como)],
        ];
    }

    /** One line for Segurança and Projeto together: half of it is another area's. Leo sees Caio there, and why he cannot move him. */
    public function testASharedPlace(): void
    {
        $junta = $this->linha(['seguranca-2', 'projeto'], self::QUI);
        $this->por($this->gente['Caio'], $junta);
        $mover = fn(int $de, Lugar $para) => fn() => $this->s->alocacoes->mover($this->gente['Caio'], $de, $para, Mudanca::doLider($this->leo, true));
        $this->recusa(Recusado::SEM_PERMISSAO, $mover($junta, Lugar::mesmasHoras($this->local('seguranca-1'))));
        $quinta = array_column($this->s->alocacaoLider->quadro($this->rodada, $this->leo)['dias'], null, 'dia')[self::QUI];
        $this->assertSame('Este lugar também é de outra área. Quem muda é o RH.', $quinta['atividades'][0]['pessoas'][0]['porque']);
        // Nor can he put somebody there.
        $this->por($this->gente['Ana'], $sua = $this->linha('seguranca-1', self::QUI));
        $this->rhTira('Caio', $junta);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->alocacoes->mover($this->gente['Ana'], $sua, Lugar::linha($junta), Mudanca::doLider($this->leo, true)));
    }

    /** Eva is on the waitlist. She has no place, so there is nothing of hers to move, and nobody can be swapped with her. */
    public function testSomebodyOfTheWaitlist(): void
    {
        $eva = $this->gente['Davi'];
        $this->rhTira('Davi', $this->projeto);
        $this->banco->executar("UPDATE voluntario_candidatura SET estado = 'lista_de_espera' WHERE candidatura_id = ?", [$eva]);
        foreach ([$this->tenda1, $this->tenda2] as $linha) {
            $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->mover($eva, $linha, Lugar::mesmasHoras($this->local('seguranca')), Mudanca::doLider($this->leo, true)));
        }
        $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacoes->trocar($this->gente['Ana'], $this->tenda1, $eva, $this->tenda2, Mudanca::doLider($this->leo, true)));
        $this->assertStringNotContainsString('Davi', json_encode($this->s->alocacaoLider->quadro($this->rodada, $this->leo), JSON_UNESCAPED_UNICODE));
    }

    /** Otto leads Segurança too, in another part of the same event, and Olga in the event of another year. Neither sees or moves anybody here. */
    public function testWhoLeadsTheSameActivityInAnotherRound(): void
    {
        $r = $this->s->rodadas;
        $datas = ['nome' => 'Outra parte', 'conclusao' => 'presenca', 'inicio' => self::QUA, 'fim' => self::SAB];
        foreach (['otto' => $this->campanha, 'olga' => $r->salvarCampanha('ZZEXEMPLO', 'zz-outro-ano', 'Outro ano', null, null, null)] as $nome => $campanha) {
            $deles = $r->salvarAtividade($r->salvarRodada($campanha, 'outra', $datas, null), $this->catalogo('seguranca'), [], null);
            $usuario = $this->usuarioCom($nome, 'activity_leader', ScopeNode::atividade($deles));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->mover('Ana', 'seguranca-2', quem: $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->alocacaoLider->quadro($this->rodada, $usuario));
            // And from here nobody is sent there.
            $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->alocacaoLider->mover($this->gente['Ana'], $this->tenda1, $deles, Mudanca::doLider($this->leo)));
        }
    }

    /** Rui leads something in another competition, and Nina nothing at all. HR's own role does not make anybody a leader: HR has its own page. */
    public function testWhoLeadsNothingHere(): void
    {
        $outra = $this->usuarioCom('rui', 'activity_leader', ScopeNode::atividade(999999));
        foreach ([$outra, $this->usuarioCom('nina', 'volunteer_manager', ScopeNode::programa('BAJA'))] as $ninguem) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->mover('Ana', 'seguranca-2', quem: $ninguem));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->alocacaoLider->quadro($this->rodada, $ninguem));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->alocacaoLider->ultimas($this->rodada, [$this->gente['Ana']], $ninguem));
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->mover('Ana', 'seguranca-2', quem: $this->rh));
        // And a leader is not HR: without saying that the change is a leader's, it is refused.
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->alocacoes->mover($this->gente['Ana'], $this->tenda1, Lugar::atividade($this->local('seguranca-2'), self::QUA), new Mudanca($this->leo, 'Chuva', mesmoAssim: true)));
    }

    /** Lia leads only Tenda 1. Tenda 2 is beside it, not below it, so she cannot send anybody there. */
    public function testSomebodyWhoLeadsOnlyOneTent(): void
    {
        $lia = $this->lider('Lia', 'seguranca-1');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->mover('Ana', 'seguranca-2', quem: $lia));
        $this->assertSame(['Tenda 1'], array_column($this->s->alocacaoLider->quadro($this->rodada, $lia)['atividades'], 'nome'));
    }

    /**
     * It starts when HR tells somebody what they do, for the first time in the
     * round, and ends with the last day of the event. Sara's role has no end, so
     * that here only the service itself can say no.
     */
    public function testWhen(): void
    {
        $sara = $this->usuarioCom('sara', 'activity_leader', ScopeNode::atividade($this->local('seguranca')));
        $porque = fn() => $this->s->alocacaoLider->quadro($this->rodada, $sara)['porque'];
        $this->assertNull($porque());
        $this->as('20:00', self::SAB);
        $this->assertNull($porque(), 'the last day counts until midnight');
        $this->as('00:01', '2099-03-22');
        $this->assertSame('O evento terminou em 21/03. Se algo precisa mudar, fale com o RH.', $porque());
        $this->recusa(Recusado::ESTADO, fn() => $this->mover('Ana', 'seguranca-2', quem: $sara));

        $this->as('10:00', '2099-03-17');
        $this->banco->executar('DELETE FROM voluntario_alocacao_envio');
        $this->assertStringContainsString('O RH ainda não avisou ninguém', $porque());
        $this->assertStringContainsString('O RH ainda não avisou ninguém', $this->recusa(Recusado::ESTADO, fn() => $this->mover('Ana', 'seguranca-2', quem: $sara))->getMessage());
        // One person is enough, also somebody of another area.
        $this->mandar($this->gente['Davi']);
        $this->mover('Ana', 'seguranca-2', quem: $sara);
        $this->assertSame(['Tenda 2'], $this->onde('Ana'));
    }

    /** At 19:00 Wednesday's work is over. What is done is not for him to change. */
    public function testAPlaceThatIsOver(): void
    {
        $this->as('19:00');
        $this->assertStringContainsString('já terminou', $this->recusa(Recusado::ESTADO, fn() => $this->mover('Ana', 'seguranca-2'))->getMessage());
    }

    /** Wednesday night Ana works in Final until 04:00, and on Thursday in Tenda 1 from 02:00 (HR confirmed it). Leo cannot make that again in Tenda 2. He is told, because he can see it himself. */
    public function testTheyWorkSomewhereElseAtThatTime(): void
    {
        $this->rhTira('Ana', $this->tenda1);
        $this->por($this->gente['Ana'], $this->linha('final', self::QUA, 1, ['inicio' => '20:00', 'fim' => '04:00']));
        $cedo = $this->linha('seguranca-1', self::QUI, 1, ['inicio' => '02:00', 'fim' => '10:00']);
        $this->s->alocacoes->colocar($this->gente['Ana'], Lugar::linha($cedo), new Mudanca($this->rh, 'Ela pediu', mesmoAssim: true));
        $recusa = $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacaoLider->mover($this->gente['Ana'], $cedo, $this->local('seguranca-2'), Mudanca::doLider($this->leo, true)));
        $this->assertStringContainsString('já trabalha em outro neste horário', $recusa->getMessage());
    }

    /** HR moved Caio while Leo was reading. What Leo read ("1 de 1") is not true any more, so he has to look again. */
    public function testSomethingChangedMeanwhile(): void
    {
        $previa = $this->mover('Ana', 'seguranca-2', ensaio: true);
        $this->rhMove('Caio', 'final');
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->mover('Ana', 'seguranca-2', impressao: $previa['impressao']));
        $this->assertSame(['Tenda 1'], $this->onde('Ana'));
    }

    /** Leo and HR press the button for Ana at the same instant. One of them is first. The other one is refused, because she is not there any more. */
    public function testHeAndHrAtTheSameTime(): void
    {
        $leo = $this->usuarioCom('leonardo', 'activity_leader', ScopeNode::atividade($this->local('seguranca')));
        $this->clock->moveTo('2099-01-10 10:00:00'); // The hour it is in acao.php.
        $fim = $this->aoMesmoTempo([
            ['alocacaoLider', 'mover', [$this->gente['Ana'], $this->tenda1, $this->local('seguranca-2'), '@lider'], $leo],
            ['alocacoes', 'tirar', [$this->gente['Ana'], $this->tenda1, ['nenhum' => true], '@mudanca']],
        ]);
        $this->assertSame(['estado' => 1, 'ok' => 1], $fim);
        $this->assertLessThanOrEqual(1, count($this->lugares($this->gente['Ana'])));
    }

    // ---- What he is not told -----------------------------------------------

    /**
     * HR decided that Ana stays away from Tenda 2, because of a team. Leo reads
     * that it is not possible, and to ask HR. Not why, and in a swap not because
     * of whom.
     */
    public function testSomebodyHrKeepsAway(): void
    {
        $this->s->relacoes->restringir($this->relacao($this->gente['Ana']), 'A irmã corre lá', $this->rh, ['Equipe Inventada'], [$this->catalogo('seguranca-2')]);
        foreach ([true, false] as $ensaio) {
            $como = Mudanca::doLider($this->leo, true, [], $ensaio);
            $this->assertSame(AlcadaLider::FALE_COM_O_RH, $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacaoLider->mover($this->gente['Ana'], $this->tenda1, $this->local('seguranca-2'), $como))->getMessage());
            $this->assertSame(AlcadaLider::FALE_COM_O_RH, $this->recusa(Recusado::ESTADO, fn() => $this->s->alocacaoLider->trocar($this->gente['Caio'], $this->tenda2, $this->gente['Ana'], $this->tenda1, $como))->getMessage());
        }
        $this->assertSame([['Tenda 1'], ['Tenda 2']], [$this->onde('Ana'), $this->onde('Caio')]);
    }

    /** What Ana answered about teams waits for HR, and her registration was opened again. Leo's change goes on, he reads neither, and HR reads both. */
    public function testWhatIsOnlyForHr(): void
    {
        $this->responderEquipes($this->gente['Ana'], 'Meu irmão corre numa equipe');
        $this->banco->executar("UPDATE voluntario_cadastro SET estado = 'em_analise' WHERE pessoa_id = ?", [$this->pessoaDe($this->gente['Ana'])]);
        $previa = $this->mover('Ana', 'seguranca-2', ensaio: true);
        $this->assertSame([], $previa['confirmar']);
        $feito = json_encode($this->mover('Ana', 'seguranca-2', impressao: $previa['impressao']), JSON_UNESCAPED_UNICODE);
        foreach (['equipe', 'cadastro', 'aprovado'] as $palavra) {
            $this->assertStringNotContainsStringIgnoringCase($palavra, $feito . json_encode($this->s->alocacaoLider->quadro($this->rodada, $this->leo), JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame('[Quem lidera não leu: Falta avaliar o que a pessoa respondeu sobre vínculo com equipes. O cadastro de voluntário não está aprovado.]', $this->motivoDe('Ana'));
    }

    // ---- His page ----------------------------------------------------------

    /** The page has one day, with the two tents and who is in each. Not Projeto, and not Segurança itself, where nobody is. */
    public function testHisPage(): void
    {
        $quadro = $this->s->alocacaoLider->quadro($this->rodada, $this->leo);
        $this->assertNull($quadro['porque']);
        $this->assertSame([['Segurança', 0, true], ['Tenda 1', 1, true], ['Tenda 2', 1, true]], array_map(static fn(array $a) => [$a['nome'], $a['nivel'], $a['lidera']], $quadro['atividades']));
        $this->assertSame([self::QUA], array_column($quadro['dias'], 'dia'));
        $this->assertSame([['2 de 2', ['Ana Teste', 'Bia Teste']], ['1 de 1', ['Caio Teste']]], array_map(static fn(array $a) => [$a['conta'], array_column($a['pessoas'], 'nome')], $quadro['dias'][0]['atividades']));
        // HR reads all of it here, and changes it on its own page.
        $rh = $this->s->alocacaoLider->quadro($this->rodada, $this->rh);
        $this->assertSame([[false], 3], [array_values(array_unique(array_column($rh['atividades'], 'lidera'))), count($rh['dias'][0]['atividades'])]);
        $this->assertStringContainsString('página da alocação', $rh['porque']);
    }

    /** The signal went away while Leo was saving. His page asks whether it worked. Somebody else's change does not count as his. */
    public function testWasItSaved(): void
    {
        $todos = array_values($this->gente);
        $this->assertSame([], $this->s->alocacaoLider->ultimas($this->rodada, $todos, $this->leo));
        $this->mover('Ana', 'seguranca-2');
        $this->rhMove('Caio', 'final');
        $this->assertSame([$this->gente['Ana'] => ['mudou' => '2099-03-17 10:00:00', 'avisou' => '2099-03-17 10:00:00']], $this->s->alocacaoLider->ultimas($this->rodada, $todos, $this->leo));
        $this->assertSame([], $this->s->alocacaoLider->ultimas($this->rodada, [], $this->leo));
    }

    /** HR takes somebody off this place, and tells nobody. */
    private function rhTira(string $nome, int $linha): void
    {
        $this->s->alocacoes->tirar($this->gente[$nome], $linha, Lugar::nenhum(), new Mudanca($this->gerente));
    }

    /** What HR reads about the change that put this person where they are. */
    private function motivoDe(string $nome): ?string
    {
        return $this->banco->valor('SELECT motivo FROM voluntario_alocacao WHERE candidatura_id = ? AND encerrada_em IS NULL', [$this->gente[$nome]]);
    }

    /** The activities of Leo's page on Wednesday with this person, and with nobody else in them. */
    private function quadroDe(string $nome): array
    {
        $so = fn(array $a) => ['pessoas' => array_values(array_filter($a['pessoas'], fn(array $p) => $p['candidatura_id'] === $this->gente[$nome]))] + $a;
        return array_values(array_filter(array_map($so, $this->s->alocacaoLider->quadro($this->rodada, $this->leo)['dias'][0]['atividades']), static fn(array $a) => $a['pessoas'] !== []));
    }
}
