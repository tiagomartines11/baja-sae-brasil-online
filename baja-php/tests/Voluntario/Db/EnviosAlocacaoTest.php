<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Alocacao\Conteudo;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Cli\CadastroBaseComando;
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
        $dia = ['atividades' => ['Projeto'], 'topos' => [null], 'dia' => self::QUA, 'inicio' => self::QUA . ' 08:00:00', 'fim' => self::QUA . ' 18:00:00', 'feito' => []];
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
     * WHATEVER SOMEBODY IS ALLOCATED TO, THEY READ, by its own name, and with
     * the activity at the top above it when that is another one. "Aparece na
     * inscrição" only decides what the sign-up form offers. Ana works on:
     *
     *     Wednesday   Transmissão ao vivo   not offered, and nothing above it
     *     Thursday    Tenda 1               not offered, under Segurança, which is
     *     Friday      Suspensão             offered, under Projeto
     *     Saturday    Final                 offered, and nothing above it
     */
    public function testEachActivityByItsOwnName(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        foreach ([self::QUA => 'transmissao', self::QUI => 'seguranca-1', self::SEX => 'projeto-suspensao', self::SAB => 'final'] as $dia => $atividade) {
            $this->por($ana, $this->linha($atividade, $dia));
        }
        $certo = [[['Transmissão ao vivo'], [null]], [['Tenda 1'], ['Segurança']], [['Suspensão'], ['Projeto']], [['Final'], [null]]];
        $nomes = static fn(array $dias): array => array_map(static fn(array $d): array => [$d['atividades'], $d['topos']], $dias);
        $this->assertSame($certo, $nomes($this->s->enviosAlocacao->previa($this->rodada, null, $this->rh)->itens[0]['agora']), 'what HR sees in "Avisos" before sending');
        $this->mandar($ana);
        $this->assertSame($certo, $nomes($this->minha($ana)['dias']), 'what she reads on her page');
        $this->assertSame($certo, $nomes($this->s->enviosAlocacao->versoes($ana, $this->rh)[0]['dias']), 'what HR sees of what she was told');
        $this->assertStringNotContainsString('a combinar', (string) $this->banco->valor('SELECT conteudo FROM voluntario_alocacao_envio'));
    }

    /**
     * FROM ONE TENT TO ANOTHER. Ana, Bia and Caio work at Tenda 1, which is
     * part of Segurança. Ana confirmed, Bia said that she cannot, and Caio did
     * not answer. HR moves them to Tenda 2, on the same day, at the same hours.
     *
     * They read something new, so each of them gets a version and an e-mail.
     * But they still go to Segurança, on the same day and at the same hours. So
     * what Ana and Bia answered is still true, and nobody asks them again.
     */
    public function testAMoveUnderTheSameActivityKeepsTheAnswer(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $gente;
        $this->s->rodadas->salvarAtividade($this->rodada, $this->catalogo('seguranca-2'), ['mostrar_ao_voluntario' => false], null);
        [$uma, $outra] = [$this->linha('seguranca-1', self::QUA, 3), $this->linha('seguranca-2', self::QUA, 3)];
        array_map(fn(int $quem) => $this->por($quem, $uma), $gente);
        $this->mandar(...array_values($gente));
        $this->confirmar($ana);
        $this->naoPosso($bia, [self::QUA], 'Tenho prova');
        $emails = fn(): int => $this->quantas('voluntario_email', "chave LIKE 'alocacao:%'");
        $antes = $emails();

        foreach ($gente as $quem) {
            $this->s->alocacoes->mover($quem, $uma, Lugar::linha($outra), new Mudanca($this->rh, 'Teste', mesmoAssim: true)); // Bia said no to that day: HR has to say why.
        }
        $this->assertSame(['mudou', 'nao_pode', 'mudou'], array_map($this->situacao(...), array_values($gente)));
        $this->assertSame(3, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar'], 'all three have something new to read');
        $this->assertSame(['Tenda 1'], $this->minha($ana)['dias'][0]['atividades'], 'until HR sends it, what she was told');

        $this->assertSame(3, $this->mandar(...array_values($gente)));
        $this->assertSame(3, $emails() - $antes);
        $this->assertSame([2, ['Tenda 2'], ['Segurança'], [self::QUA]], [$this->minha($ana)['numero'], $this->minha($ana)['dias'][0]['atividades'], $this->minha($ana)['dias'][0]['topos'], array_column($this->minha($ana)['mudancas'], 'dia')]);
        $this->assertSame(['confirmada', 'nao_pode', 'sem_resposta'], array_map($this->situacao(...), array_values($gente)));
        $this->assertSame(['nao_posso', [self::QUA], 'Tenho prova'], [$this->minha($bia)['resposta'], $this->minha($bia)['dias_que_nao_pode'], $this->minha($bia)['comentario']]);
        $this->assertSame(0, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar']);
        // Bia changes her mind: what she answers now counts, as always.
        $this->confirmar($bia);
        $this->assertSame('confirmada', $this->situacao($bia));
    }

    /** Ana confirmed Tenda 1 on Wednesday. Another day, other hours, or another activity at the top is something else, and she is asked again. */
    public function testAnythingElseIsAskedAgain(): void
    {
        $mais = ['outro dia' => ['seguranca', self::QUI, []], 'outras horas' => ['seguranca', self::QUA, ['inicio' => '09:00', 'fim' => '18:00']], 'outra atividade principal' => ['transmissao', self::QUA, []]];
        $gente = $this->comLugar(array_fill_keys(['Ana', 'Bia', 'Caio'], null));
        foreach (array_combine($gente, $mais) as $quem => [$atividade, $dia, $horas]) {
            $this->por($quem, $tenda = $this->linha('seguranca-1', self::QUA));
            $this->mandar($quem);
            $this->confirmar($quem);
            $this->s->alocacoes->mover($quem, $tenda, Lugar::linha($this->linha($atividade, $dia, 1, $horas)), new Mudanca($this->rh));
            $this->mandar($quem);
            $this->assertSame([2, null, 'sem_resposta'], [$this->minha($quem)['numero'], $this->minha($quem)['resposta'], $this->situacao($quem)], "$atividade, $dia");
        }
    }

    /** What does not change what they read: another place in the same activity, on the same day and at the same hours. */
    public function testAChangeThatIsNoneForThem(): void
    {
        ['Ana' => $ana] = $this->comLugar(['Ana' => null]);
        $this->por($ana, $uma = $this->linha('seguranca', self::QUA));
        $this->mandar($ana);
        $this->confirmar($ana);
        $this->s->alocacoes->mover($ana, $uma, Lugar::linha($outra = $this->linha('seguranca', self::QUA)), new Mudanca($this->rh));
        $this->assertSame([[$outra], 'confirmada'], [$this->lugares($ana), $this->situacao($ana)]);
        $this->assertSame(0, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar']);
    }

    /**
     * An activity gets another name, after everybody was told and confirmed:
     *
     *     Ana   works in Segurança               reads "Segurança"
     *     Bia   works in Tenda 1, part of it     reads "Tenda 1", and "Segurança" above it
     *     Caio  works in Projeto                 reads "Projeto"
     *
     * Segurança is now "Segurança e motor". Ana and Bia go on reading the old name
     * until HR sends again, so HR counts two people to tell, and sees what is
     * different. It is the same work: nobody confirms again.
     */
    public function testAnotherNameIsSomethingToTell(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        foreach (array_combine($gente, ['seguranca', 'seguranca-1', 'projeto']) as $quem => $codigo) {
            $this->por($quem, $this->linha($codigo, self::QUA));
        }
        $this->mandar(...array_values($gente));
        array_map(fn(int $quem) => $this->confirmar($quem), $gente);
        $this->banco->executar("UPDATE voluntario_atividade SET nome = 'Segurança e motor' WHERE atividade_id = ?", [$this->local('seguranca')]);

        $this->assertSame(['Segurança'], $this->minha($gente['Ana'])['dias'][0]['atividades'], 'the name she was told');
        $this->assertSame(['mudou', 'mudou', 'confirmada'], array_map($this->situacao(...), array_values($gente)));
        $this->assertSame(2, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar']);
        $ver = array_column($this->s->enviosAlocacao->previa($this->rodada, 'por_avisar', $this->rh)->itens, null, 'candidatura_id');
        $this->assertSame([['Segurança'], ['Segurança e motor']], [$ver[$gente['Ana']]['mudancas'][0]['antes']['atividades'], $ver[$gente['Ana']]['mudancas'][0]['agora']['atividades']]);

        $this->assertSame(2, $this->mandar(...array_values($gente)), 'Caio has nothing new to read');
        $this->assertSame([['Tenda 1'], ['Segurança e motor']], [$this->minha($gente['Bia'])['dias'][0]['atividades'], $this->minha($gente['Bia'])['dias'][0]['topos']]);
        $this->assertSame(['confirmada', 'confirmada', 'confirmada'], array_map($this->situacao(...), array_values($gente)));
        $this->assertSame(0, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar']);
    }

    /**
     * Names change with the command that loads João's file, and no page is open to
     * say that people have to be told. So the command says it, with the address of
     * HR's page, also when it only simulates. Before HR's first sending there is
     * nothing to say: nobody read any name.
     */
    public function testTheCommandThatChangesANameSaysHowManyHaveToBeTold(): void
    {
        $this->usuarioCom('nomes', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $arquivo = (string) tempnam(sys_get_temp_dir(), 'cadastro');
        file_put_contents($arquivo, '{"programa": "ZZEXEMPLO", "atividades": [{"codigo": "projeto", "nome": "Projeto e inspeção"}]}');
        $rodar = function () use ($arquivo): string {
            $saida = '';
            $codigo = (new CadastroBaseComando($this->s, static function (string $t) use (&$saida): void {
                $saida .= $t;
            }))->rodar(["--arquivo=$arquivo", '--autor=zzrbac_nomes', '--gravar']);
            $this->assertSame(CadastroBaseComando::OK, $codigo, $saida);
            return $saida;
        };
        try {
            $gente = $this->comLugar(['Ana' => null, 'Bia' => null]);
            $linha = $this->linha('projeto', self::QUA, 2);
            array_map(fn(int $quem) => $this->por($quem, $linha), $gente);
            $this->assertStringNotContainsString('avisa', $rodar());

            $this->mandar(...array_values($gente));
            $this->assertStringNotContainsString('avisa', $rodar(), 'the same name as before');
            file_put_contents($arquivo, str_replace('inspeção', 'vistoria', (string) file_get_contents($arquivo)));
            $saida = $rodar();
        } finally {
            unlink($arquivo);
        }
        $this->assertStringContainsString('2 pessoas têm mudanças e ainda não foram avisadas', $saida);
        $this->assertStringContainsString("/gestao/voluntarios/selecao/alocacao/avisos?prog=ZZEXEMPLO&rodada={$this->rodada}", $saida);
    }

    /**
     * WHO WAS TOLD BEFORE v7, when an activity that is not offered
     * at sign-up had another name for its people. This test writes those
     * versions as they were:
     *
     *     person   works on               was told
     *     Ana      Tenda 1                "Segurança"
     *     Bia      Transmissão ao vivo    "Atividade a combinar com o RH"
     *     Caio     Projeto                "Projeto"
     *
     * They go on reading exactly that. Ana and Bia are "por avisar", so that
     * HR tells them the real name, and Caio is not. Ana knew that it was
     * Segurança, so her "confirmada" stays. Bia did not know what she was
     * agreeing to, and is asked.
     */
    public function testWhoWasToldBefore(): void
    {
        $gente = $this->comLugar(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        ['Ana' => $ana, 'Bia' => $bia, 'Caio' => $caio] = $gente;
        $this->por($ana, $this->linha('seguranca-1', self::QUA));
        $this->por($bia, $this->linha('transmissao', self::QUA));
        $this->por($caio, $this->linha('projeto', self::QUA));
        $this->mandar(...array_values($gente));
        $como = [$ana => [$this->local('seguranca'), 'Segurança', 'seguranca-1'], $bia => [0, 'Atividade a combinar com o RH', 'transmissao'], $caio => [$this->local('projeto'), 'Projeto', 'projeto']];
        foreach ($como as $quem => [$id, $nome, $onde]) {
            $dias = [['dia' => self::QUA, 'inicio' => self::QUA . ' 08:00:00', 'fim' => self::QUA . ' 18:00:00', 'atividades' => [['id' => $id, 'nome' => $nome, 'onde' => [$this->local($onde)]]]]];
            $this->banco->executar('UPDATE voluntario_alocacao_envio SET conteudo = ?, impressao = ? WHERE candidatura_id = ?', [json_encode($dias), Conteudo::impressao($dias), $quem]);
            $this->confirmar($quem);
        }
        $le = fn(): array => array_map(fn(int $quem): string => $this->minha($quem)['dias'][0]['atividades'][0], array_values($gente));

        $this->assertSame(['Segurança', 'Atividade a combinar com o RH', 'Projeto'], $le());
        $this->assertSame(['mudou', 'mudou', 'confirmada'], array_map($this->situacao(...), array_values($gente)));
        $this->assertSame(2, $this->s->enviosAlocacao->resumo($this->rodada, $this->rh)['por_avisar']);
        $this->assertSame(2, $this->mandar(...array_values($gente)));
        $this->assertSame(['Tenda 1', 'Transmissão ao vivo', 'Projeto'], $le());
        $this->assertSame(['confirmada', 'sem_resposta', 'confirmada'], array_map($this->situacao(...), array_values($gente)));
    }

    /** HR changes the line Ana and Bia are on from Tenda 1 to Segurança. Before saving, HR reads how many would have to confirm again: nobody. To Projeto, both. */
    public function testHowManyWouldConfirmAgain(): void
    {
        ['Ana' => $ana, 'Bia' => $bia] = $this->comLugar(['Ana' => null, 'Bia' => null]);
        $linha = $this->linha('seguranca-1', self::QUA, 2);
        $this->por($ana, $linha);
        $this->por($bia, $linha);
        $this->mandar($ana, $bia);
        $this->confirmar($ana);
        $quantas = fn(string $codigo): int => $this->s->demandas->previa($linha, ['atividades' => [$this->local($codigo)], 'dia' => self::QUA, 'quantidade' => 2], $this->rh)['confirmar_de_novo'];
        $this->assertSame([0, 2], [$quantas('seguranca'), $quantas('projeto')]);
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
