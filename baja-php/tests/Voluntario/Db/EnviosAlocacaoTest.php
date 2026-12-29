<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\Attributes\Group;

/**
 * Telling people what they will do, and what they answer (BAJAAPP-119).
 *
 * WHERE EACH PERSON IS, ON HR'S LIST
 *
 *     sem_atividade   nothing to do yet
 *     nunca_enviada   has something to do, and was not told
 *     sem_resposta    was told, and did not answer
 *     confirmada      "I will be there"
 *     nao_pode        "I cannot on Thursday"
 *     mudou           it is different now from what they last read
 *
 * People only ever read what HR sent. What HR is still moving around is not
 * on their page.
 */
#[Group('voluntarios')]
final class EnviosAlocacaoTest extends AlocacaoDbTestCase
{
    /** Ana from nothing to confirmed, and then HR changes her Wednesday. */
    public function testFromNothingToConfirmedAndBack(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->assertSame('sem_atividade', $this->situacao($ana));
        $this->por($ana, $projeto = $this->linha('projeto', self::QUA));
        $this->assertSame(['nunca_enviada', null], [$this->situacao($ana), $this->minha($ana)]);

        $this->assertSame(1, $this->mandar($ana));
        $this->assertSame(0, $this->mandar($ana), 'the same again is not sent');
        $this->assertSame('sem_resposta', $this->situacao($ana));
        $dia = ['atividades' => ['Projeto'], 'dia' => self::QUA, 'inicio' => self::QUA . ' 08:00:00', 'fim' => self::QUA . ' 18:00:00', 'feito' => []];
        $minha = $this->minha($ana);
        $this->assertEquals([1, [$dia + ['orientacoes' => []]], [], null, true], [$minha['numero'], $minha['dias'], $minha['mudancas'], $minha['resposta'], $minha['pode_responder']]);

        $this->confirmar($ana);
        $this->assertSame(['confirmada', 'confirmada'], [$this->situacao($ana), $this->minha($ana)['resposta']]);

        $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($this->linha('final', self::QUI)), new Mudanca($this->rh));
        $this->assertSame('mudou', $this->situacao($ana));
        $this->assertSame(['Projeto'], $this->minha($ana)['dias'][0]['atividades'], 'she still reads what she was sent');
        [$previa] = $this->s->enviosAlocacao->previa($this->rodada, 'mudou', $this->gerente)->itens;
        $this->assertSame([[self::QUA, ['Projeto'], null], [self::QUI, null, ['Final']]], array_map(static fn(array $m) => [$m['dia'], $m['antes']['atividades'] ?? null, $m['agora']['atividades'] ?? null], $previa['mudancas']));

        $this->mandar($ana);
        $minha = $this->minha($ana);
        $this->assertSame([2, null, [self::QUA, self::QUI]], [$minha['numero'], $minha['resposta'], array_column($minha['mudancas'], 'dia')]);
        $this->assertSame([2, 1], array_column($this->s->enviosAlocacao->versoes($ana, $this->gerente), 'numero'));
        $this->assertSame('zzrbac_rh', $this->s->enviosAlocacao->versoes($ana, $this->gerente)[0]['por']);
    }

    /** Confirming the work confirms the place in the event. Confirming the place first, with no work yet, goes on being possible, and the two do not mix. */
    public function testConfirmingTheWorkConfirmsThePlace(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->s->itens->confirmar($this->item('confirmar'), $bia);
        $this->assertSame(['selecionado', 'confirmado'], [$this->estado($ana), $this->estado($bia)]);

        $linha = $this->linha('projeto', self::QUA, 2);
        $this->por($ana, $linha);
        $this->por($bia, $linha);
        $this->mandar($ana, $bia);
        $this->assertSame('sem_resposta', $this->situacao($bia), 'she confirmed the event, and not yet this work');
        $this->confirmar($ana);
        $this->confirmar($bia);
        $this->assertSame(['confirmado', 'confirmado', 'confirmada', 'confirmada'], [$this->estado($ana), $this->estado($bia), $this->situacao($ana), $this->situacao($bia)]);
    }

    /**
     * Ana works on Wednesday and Thursday, and cannot on Thursday. That is
     * not leaving the event: she keeps both days, with a flag for HR, until HR
     * decides. Here HR takes Thursday away, and she confirms Wednesday.
     */
    public function testSomebodyWhoCannotOnOneDay(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $quarta = $this->linha('projeto', self::QUA));
        $this->por($ana, $quinta = $this->linha('projeto', self::QUI));
        $this->mandar($ana);
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->naoPosso($ana, []));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->naoPosso($ana, [self::SEX]));

        $this->naoPosso($ana, [self::QUI], ' Tenho prova ');
        $this->assertSame([[$quarta, $quinta], 'selecionado', 'nao_pode'], [$this->lugares($ana), $this->estado($ana), $this->situacao($ana)]);
        $this->assertSame([[self::QUI], 'Tenho prova'], [$this->minha($ana)['dias_que_nao_pode'], $this->minha($ana)['comentario']]);
        [$previa] = $this->s->enviosAlocacao->previa($this->rodada, 'nao_pode', $this->rh)->itens;
        $this->assertSame(['nao_posso', [self::QUI]], [$previa['resposta']['resposta'], $previa['resposta']['dias']]);

        $this->s->alocacoes->tirar($ana, $quinta, Lugar::nenhum(), new Mudanca($this->rh));
        $this->assertSame('mudou', $this->situacao($ana));
        $this->mandar($ana);
        $this->confirmar($ana);
        $this->assertSame(['confirmada', 'confirmado'], [$this->situacao($ana), $this->estado($ana)]);
        // If HR ever thinks of her for Thursday again, it is reminded.
        $aviso = $this->recusa(Recusado::CONFIRMAR, fn() => $this->s->alocacoes->colocar($ana, Lugar::linha($quinta), new Mudanca($this->rh)));
        $this->assertStringContainsString('A pessoa respondeu que não pode neste dia.', $aviso->getMessage());
    }

    /** People change their minds. The last answer is the one that counts, and all of them are kept. The same button twice is one answer. */
    public function testChangingTheirMind(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->naoPosso($ana, [self::QUA]);
        $this->naoPosso($ana, [self::QUA]);
        $this->confirmar($ana);
        $this->assertSame('confirmada', $this->situacao($ana));
        $this->assertSame(['confirmada', 'nao_posso'], array_column($this->s->enviosAlocacao->versoes($ana, $this->rh)[0]['respostas'], 'resposta'));
        $this->assertSame([], $this->s->alocacoes->quadro($this->rodada, $this->rh)['linhas'][0]['pessoas'][0]['avisos'], 'she can on Wednesday after all');
    }

    /**
     * "Tenda 1" is a name for HR only: volunteers read "Segurança". Moving
     * Ana from Segurança to Tenda 1, at the same hours, changes nothing she
     * reads, so she does not have to confirm again.
     */
    public function testAChangeThatIsNoneForThem(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $seguranca = $this->linha('seguranca', self::QUA));
        $this->mandar($ana);
        $this->confirmar($ana);
        $this->s->alocacoes->mover($ana, $seguranca, Lugar::linha($tenda = $this->linha(['seguranca-1', 'seguranca'], self::QUA)), new Mudanca($this->rh));
        $this->assertSame([[$tenda], 'confirmada'], [$this->lugares($ana), $this->situacao($ana)]);
        $this->assertSame([['Segurança']], array_column($this->minha($ana)['dias'], 'atividades'));
        // Another name for the same activity is not a change either.
        $this->banco->executar("UPDATE voluntario_atividade SET nome = 'Segurança e motor' WHERE atividade_id = ?", [$this->local('seguranca')]);
        $this->assertSame('confirmada', $this->situacao($ana));
    }

    /** HR looked at the list, and meanwhile somebody moved Bia. Nothing goes to anybody, so that HR looks again. */
    public function testTheListWasOld(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $linha = $this->linha('projeto', self::QUA, 2);
        $this->por($ana, $linha);
        $this->por($bia, $linha);
        $naTela = array_column($this->s->enviosAlocacao->previa($this->rodada, 'nunca_enviada', $this->rh)->itens, 'impressao', 'candidatura_id');
        $this->por($bia, $this->linha('final', self::QUI));
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->enviosAlocacao->enviar($this->rodada, $naTela, $this->rh));
        $this->assertSame([null, null], [$this->minha($ana), $this->minha($bia)]);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->enviosAlocacao->enviar($this->rodada, [], $this->gerente), 'only who approves sends');
    }

    /**
     * The page with all their sign-ups only says "there is something to read,
     * and to answer", so it asks for resumo() and not for every day. It must
     * never disagree with the whole page, or the button would lead to nothing.
     */
    public function testInShort(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $resumo = fn(): ?array => $this->s->minhaAlocacao->resumo($ana, $this->pessoaDe($ana));
        $this->por($ana, $projeto = $this->linha('projeto', self::QUA));
        $this->assertNull($resumo(), 'HR has not told her');

        $this->mandar($ana);
        $this->assertSame(['enviada_em' => $this->minha($ana)['enviada_em'], 'resposta' => null, 'pode_responder' => true, 'mudou' => false], $resumo());
        $this->confirmar($ana);
        $this->assertSame('confirmada', $resumo()['resposta']);

        // HR moves her. Nothing is different for her until HR sends it.
        $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($this->linha('final', self::QUI)), new Mudanca($this->rh));
        $this->assertSame(['confirmada', false], [$resumo()['resposta'], $resumo()['mudou']]);
        $this->mandar($ana);
        $this->assertSame([null, true], [$resumo()['resposta'], $resumo()['mudou']]);

        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->minhaAlocacao->resumo($ana, $this->pessoaDe($bia)), 'not hers');
        $this->clock->moveTo('2099-03-22 00:00:00');
        $this->assertFalse($resumo()['pode_responder'], 'it is over');
    }

    /** The same the other way: Ana answers a page that is old, or somebody else's. */
    public function testAnAnswerToAnOldPage(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->recusa(Recusado::ESTADO, fn() => $this->confirmar($ana, 1), 'nothing was sent');
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->por($ana, $this->linha('projeto', self::QUI));
        $this->mandar($ana);
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->confirmar($ana, 1));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->minhaAlocacao->confirmar($ana, $this->pessoaDe($bia), 2));
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->minhaAlocacao->ler($ana, $this->pessoaDe($bia)));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->naoPosso($ana, [self::QUA], str_repeat('a', 501)));
        $this->assertSame(0, $this->quantas('voluntario_alocacao_resposta'));
        // On the last day there is still time. The day after, there is not.
        $this->clock->moveTo(self::SAB . ' 23:00:00');
        $this->assertTrue($this->minha($ana)['pode_responder']);
        $this->clock->moveTo('2099-03-22 00:00:00');
        $this->assertFalse($this->minha($ana)['pode_responder']);
        $this->recusa(Recusado::ESTADO, fn() => $this->confirmar($ana));
    }

    /** Whom HR cannot send to: nobody without anything to do, and nobody on an activity they are kept away from. */
    public function testWhoCannotBeSentAnything(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $this->recusa(Recusado::ESTADO, fn() => $this->mandar($bia));
        $this->por($ana, $projeto = $this->linha('projeto', self::QUA));
        $this->s->relacoes->restringir($this->relacao($ana), 'Teste', $this->rh, [], [$this->catalogo('projeto')]);
        $this->assertStringContainsString('Mude-a de lugar', $this->s->enviosAlocacao->previa($this->rodada, 'nunca_enviada', $this->rh)->itens[0]['impede']);
        $this->recusa(Recusado::ESTADO, fn() => $this->mandar($ana));
        $this->s->alocacoes->mover($ana, $projeto, Lugar::linha($this->linha('final', self::QUA)), new Mudanca($this->rh));
        $this->assertSame(1, $this->mandar($ana));
    }

    /** Told that she works on Wednesday, Ana must also be told that she does not any more. There is nothing to confirm then. */
    public function testNothingToDoAnyMore(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $linha = $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->s->alocacoes->tirar($ana, $linha, Lugar::nenhum(), new Mudanca($this->rh));
        $this->assertSame(['mudou', 'pendente'], [$this->situacao($ana), $this->naLista($ana)['estado']]);
        $this->assertSame(1, $this->mandar($ana));
        $this->assertSame('feito', $this->naLista($ana)['estado']);
        $minha = $this->minha($ana);
        $this->assertSame([[], [self::QUA], false, 'sem_atividade'], [$minha['dias'], array_column($minha['mudancas'], 'dia'), $minha['pode_responder'], $this->situacao($ana)]);
    }

    /** Ana answered by telephone. HR writes it down, with what she said, and it counts as hers. */
    public function testAnAnswerByTelephone(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $registrar = fn(string $comentario, $quem) => fn() => $this->s->enviosAlocacao->registrar($ana, 'confirmada', [], $comentario, $quem);
        $this->recusa(Recusado::VALOR_INVALIDO, $registrar(' ', $this->rh));
        $this->recusa(Recusado::SEM_PERMISSAO, $registrar('Ligou', $this->gerente));
        $registrar('Ligou para a Rita', $this->rh)();
        $this->assertSame(['confirmada', 'confirmado'], [$this->situacao($ana), $this->estado($ana)]);
        [$resposta] = $this->s->enviosAlocacao->versoes($ana, $this->gerente)[0]['respostas'];
        $this->assertSame(['rh', 'zzrbac_rh', 'Ligou para a Rita'], [$resposta['origem'], $resposta['por'], $resposta['comentario']]);
        $this->assertSame(['confirmada', null], [$this->minha($ana)['resposta'], $this->minha($ana)['comentario']], 'the note is for HR');
        $mudanca = array_reverse($this->s->candidatos->mudancas($ana, $this->rh))[0];
        $this->assertSame(['confirmado', 'rh', 'zzrbac_rh'], [$mudanca['para'], $mudanca['origem'], $mudanca['quem']]);
    }

    /** Ana leaves, and later gets a place again. What she was told and what she answered before say nothing about the new place. */
    public function testLeavingAndComingBack(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $linha = $this->linha('projeto', self::QUA);
        $this->por($ana, $linha);
        $this->mandar($ana);
        $this->confirmar($ana);
        $this->s->candidatos->decidir($ana, EstadoCandidatura::LISTA_DE_ESPERA, 'Teste', $this->rh);
        $this->assertNull($this->minha($ana));
        $this->s->candidatos->chamar($ana, [$linha], 'Voltou', $this->rh);
        $this->assertSame([null, 'nunca_enviada'], [$this->minha($ana), $this->situacao($ana)]);
        $this->mandar($ana);
        $this->assertSame([2, null, []], [$this->minha($ana)['numero'], $this->minha($ana)['resposta'], $this->minha($ana)['mudancas']]);
        $this->assertCount(2, $this->s->enviosAlocacao->versoes($ana, $this->rh));
    }

    /** One e-mail for each time HR sends. Sent twice before the first one left, only the newest goes: it says "look at your page". */
    public function testTheEmails(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->por($ana, $this->linha('projeto', self::QUI));
        $this->mandar($ana);
        $this->enviarFila();
        $this->assertSame(['ana'], $this->para());
        $this->assertStringContainsString('Suas atividades', $this->carteiro->enviados[0]['assunto']);
        $this->assertStringNotContainsString('Projeto', $this->carteiro->enviados[0]['corpo']);
    }

    /** The item "Confirmar atividades e dias" of Ana's list, or null while it is not there. */
    private function naLista(int $candidatura): ?array
    {
        return array_column($this->s->itens->da($candidatura), null, 'codigo')['atividades'] ?? null;
    }

    /**
     * The same on her list of things to do, whose deadline is 5 March, with
     * reminders 3 days and 1 day before:
     *
     *     before HR sends      not on the list
     *     sent                 to do, and reminded on 2 March
     *     "I cannot"           she answered: no reminder, and never late
     *     sent again, 4 March  to do, with 3 more days
     *     confirmed            done
     */
    public function testOnTheListOfThingsToDo(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->s->itens->confirmar($this->item('confirmar'), $ana);
        $lembrados = function (string $dia): array {
            $this->clock->moveTo("$dia 08:00:00");
            return array_column($this->s->itens->aLembrar((int) $this->banco->valor("SELECT pessoa_id FROM pessoa WHERE nome = 'Ana Teste'"), $this->campanha), 'codigo');
        };
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->assertNull($this->naLista($ana));
        $this->mandar($ana);
        $this->assertSame(['pendente', false], [$this->naLista($ana)['estado'], $this->naLista($ana)['feito']]);
        $this->assertContains('atividades', $lembrados('2099-03-02'));

        $this->naoPosso($ana, [self::QUA]);
        $this->assertSame('nao_pode', $this->naLista($ana)['estado']);
        $this->assertNotContains('atividades', $lembrados('2099-03-04'));

        $this->por($ana, $this->linha('final', self::QUI));
        $this->mandar($ana);
        $this->assertSame(['pendente', '2099-03-07 23:59:59'], [$this->naLista($ana)['estado'], $this->naLista($ana)['prazo']]);
        $this->clock->moveTo('2099-03-08 08:00:00');
        $this->assertTrue($this->naLista($ana)['atrasado']);
        $this->naoPosso($ana, [self::QUA]);
        $this->assertFalse($this->naLista($ana)['atrasado']);
        $this->confirmar($ana);
        $this->assertSame('feito', $this->naLista($ana)['estado']);
    }

    /** What people wrote with an answer may be about their health. Some time after the event SAE has it deleted: that they could not come on Wednesday stays, and why does not. */
    public function testTheirWordsAreDeletedLater(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $this->linha('projeto', self::QUA));
        $this->mandar($ana);
        $this->naoPosso($ana, [self::QUA], 'Tenho consulta');
        $this->s->retencao->definir('logistica', 30, null);
        $this->clock->moveTo('2099-04-20 10:00:00');
        $this->assertSame(0, $this->s->retencao->aplicar(true)['logistica']['linhas']);
        $this->clock->moveTo('2099-04-21 10:00:00');
        $this->assertSame(1, $this->s->retencao->aplicar(true)['logistica']['linhas']);
        [$resposta] = $this->s->enviosAlocacao->versoes($ana, $this->rh)[0]['respostas'];
        $this->assertSame(['nao_posso', [self::QUA], null], [$resposta['resposta'], $resposta['dias'], $resposta['comentario']]);
    }

    /** The counts at the top of HR's page. */
    public function testTheCounts(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $linha = $this->linha('projeto', self::QUA, 2);
        $this->por($gente['Ana'], $linha);
        $this->por($gente['Bia'], $linha);
        $this->mandar($gente['Ana']);
        $this->assertSame(['sem_atividade' => 1, 'nunca_enviada' => 1, 'mudou' => 0, 'nao_pode' => 0, 'sem_resposta' => 1, 'confirmada' => 0, 'por_avisar' => 1, 'avisadas' => 1], $this->s->enviosAlocacao->resumo($this->rodada, $this->gerente));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->enviosAlocacao->previa($this->rodada, 'talvez', $this->gerente));
        $this->assertSame(3, $this->s->enviosAlocacao->previa($this->rodada, null, $this->gerente)->total);
    }
}
