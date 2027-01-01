<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * "Meu perfil": what a person sees and changes about themselves (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * Everybody who signs in has this page, not only volunteers. It shows
 * personal data, so the tests ask three things again and again: is only what
 * was asked for there, is only what was touched changed, and does nothing on
 * it tell one person about another.
 *
 * A "card" is one box of the page (phone, name, education...), saved by its
 * own button. A "version" is a code the page gets with the card and gives
 * back when saving: if it no longer matches, somebody changed the card in the
 * meantime.
 *
 * Ana, Bruno and Carla are invented. So is every CPF.
 */
#[Group('voluntarios')]
final class PerfilTest extends InscricaoDbTestCase
{
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->novata('Ana Teste');
    }

    /** @return array<string, array<string, mixed>> the cards of the page, by code */
    private function pagina(int $pessoaId): array
    {
        return array_column($this->s->perfil->ler($pessoaId, 'ZZEXEMPLO')['cartoes'], null, 'codigo');
    }

    /** Somebody who only has an account gives a phone and a name. We do not ask for a CPF we have no use for, and the page does not even mention it. */
    public function testWhoeverIsNotAVolunteerSeesOnlyContactAndName(): void
    {
        $tela = $this->s->perfil->ler($this->ana, 'ZZEXEMPLO');

        $this->assertSame(['contato', 'identificacao'], array_column($tela['cartoes'], 'codigo'));
        $this->assertSame(['nome' => 'Ana Teste', 'apelido' => null], $tela['cartoes'][1]['dados']);
        $this->assertSame(['nome' => 'Ana Teste', 'chamar' => 'Ana', 'iniciais' => 'AT', 'papeis' => []], $tela['topo']);
        $this->assertFalse($tela['privacidade']['vista'], 'Nobody showed her the notice yet.');
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->perfil->cartao($this->ana, 'ZZEXEMPLO', 'formacao'));
        $this->assertArrayHasKey('cpf', $this->errosDe(fn() => $this->salvarCartao($this->ana, 'identificacao', ['cpf' => self::cpf('111222333')])));
        $this->assertSame(0, $this->quantas('pessoa_documento', "pessoa_id = $this->ana"));
    }

    /** A volunteer has the seven cards, and each field says why we ask and whether it is required. */
    public function testAVolunteerSeesEveryCardWithTheReasonOfEachField(): void
    {
        $this->pedirParaSer($this->ana);

        $cartoes = $this->pagina($this->ana);

        $this->assertSame(['contato', 'identificacao', 'formacao', 'trabalho', 'historico', 'equipes', 'preferencias'], array_keys($cartoes));
        foreach ($cartoes as $codigo => $cartao) {
            foreach ($cartao['campos'] as $campo => $c) {
                $this->assertNotSame('', $c['porque'], "$codigo.$campo does not say why.");
            }
        }
        $this->assertTrue($cartoes['contato']['campos']['telefone']['obrigatorio'], 'Optional for everybody else, required of a volunteer.');
        $this->assertFalse($cartoes['trabalho']['campos']['empresa']['obrigatorio']);
        $this->assertTrue($cartoes['trabalho']['vazio']);
        $this->assertFalse($cartoes['contato']['vazio']);
        $this->assertTrue($this->s->perfil->ler($this->ana, 'ZZEXEMPLO')['privacidade']['vista']);
    }

    /** Saving the phone keeps it in one single form, and touches nothing else, here or on another card. */
    public function testOneCardIsSavedAlone(): void
    {
        $this->pedirParaSer($this->ana);
        $antes = $this->pagina($this->ana);

        $salvo = $this->salvarCartao($this->ana, 'contato', ['telefone' => '(21) 98888-7777']);

        $this->assertSame('+5521988887777', $salvo['dados']['telefone']);
        $this->assertSame('(21) 98888-7777', $salvo['dados']['telefone_mostrado']);
        $depois = $this->pagina($this->ana);
        unset($antes['contato'], $depois['contato']);
        $this->assertSame($antes, $depois);

        $this->salvarCartao($this->ana, 'trabalho', ['empresa' => 'Oficina Exemplo', 'cidade' => 'Santos', 'areas' => ['Eletrônica']]);
        $salvo = $this->salvarCartao($this->ana, 'trabalho', ['cidade' => null]);
        $this->assertSame(['Oficina Exemplo', null, ['Eletrônica']], [$salvo['dados']['empresa'], $salvo['dados']['cidade'], $salvo['dados']['areas']], 'Only what was sent changes, and an empty one is cleared.');
    }

    /**
     * Ana's area is not in the list. She writes it, and nothing else on the
     * card: it is not an empty card any more. The text is hers, HTML and all,
     * on one line, and never in João's list. It has 200 letters at most.
     */
    public function testAreasThatAreNotInTheList(): void
    {
        $this->pedirParaSer($this->ana);
        $this->assertNull($this->pagina($this->ana)['trabalho']['dados']['outras_areas']);
        $this->assertFalse($this->pagina($this->ana)['trabalho']['campos']['outras_areas']['obrigatorio']);

        $salvo = $this->salvarCartao($this->ana, 'trabalho', ['outras_areas' => "  <b>Solda</b>,\n robótica "]);
        $this->assertSame(['<b>Solda</b>, robótica', false], [$salvo['dados']['outras_areas'], $salvo['vazio']]);
        $this->assertSame([], $salvo['dados']['areas']);
        $this->assertSame(0, $this->quantas('area_atuacao', "nome LIKE '%Solda%'"));

        $this->assertSame('<b>Solda</b>, robótica', $this->salvarCartao($this->ana, 'trabalho', ['cidade' => 'Santos'])['dados']['outras_areas'], 'Not sent: it stays.');
        $this->assertSame(str_repeat('é', 200), $this->salvarCartao($this->ana, 'trabalho', ['outras_areas' => str_repeat('é', 200)])['dados']['outras_areas']);
        try {
            $this->salvarCartao($this->ana, 'trabalho', ['outras_areas' => str_repeat('é', 201)]);
            $this->fail('201 letters were accepted.');
        } catch (RespostasInvalidas $e) {
            $this->assertSame(['outras_areas' => 'Use até 200 letras.'], $e->erros);
        }
        $salvo = $this->salvarCartao($this->ana, 'trabalho', ['outras_areas' => ' ', 'cidade' => '']);
        $this->assertSame([null, true], [$salvo['dados']['outras_areas'], $salvo['vazio']]);
    }

    /** She has the page open on the phone and on the computer. The second one to save must not erase, without anybody seeing, what the first one wrote. */
    public function testTwoDevicesDoNotOverwriteEachOther(): void
    {
        [$celular, $computador] = [$this->pagina($this->ana), $this->pagina($this->ana)];
        $aviso = $this->aviso($this->ana);
        $this->s->perfil->salvar($this->ana, 'ZZEXEMPLO', 'contato', $celular['contato']['versao'], $aviso, ['telefone' => '11 91111-1111']);

        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->s->perfil->salvar($this->ana, 'ZZEXEMPLO', 'contato', $computador['contato']['versao'], $aviso, ['telefone' => '11 92222-2222']));
        $this->assertSame('+5511911111111', $this->pagina($this->ana)['contato']['dados']['telefone']);

        // Another card did not change, so the computer may still save it.
        $this->s->perfil->salvar($this->ana, 'ZZEXEMPLO', 'identificacao', $computador['identificacao']['versao'], $aviso, ['apelido' => 'Aninha']);
        $this->assertSame('Aninha', $this->s->perfil->ler($this->ana, 'ZZEXEMPLO')['topo']['chamar']);
        $this->salvarCartao($this->ana, 'identificacao', ['apelido' => null]);
        $this->assertSame('Ana', $this->s->perfil->ler($this->ana, 'ZZEXEMPLO')['topo']['chamar']);
    }

    /** The code of a card is different for two people with the same phone: it must not say that they have something in common. */
    public function testTheVersionSaysNothingAboutTheContent(): void
    {
        $bruno = $this->novata('Bruno Teste');
        foreach ([$this->ana, $bruno] as $pessoa) {
            $this->salvarCartao($pessoa, 'contato', ['telefone' => '11 91111-1111']);
        }
        $this->assertNotSame($this->pagina($this->ana)['contato']['versao'], $this->pagina($bruno)['contato']['versao']);
    }

    /** A number that cannot exist is refused with a message about that field, and the message does not repeat the number: messages end up in logs. */
    public function testAWrongAnswerIsRefusedAndNotRepeated(): void
    {
        $this->pedirParaSer($this->ana);
        $errado = '111.222.333-00';

        $erros = $this->errosDe(fn() => $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ana', 'cpf' => $errado]));

        $this->assertSame(['nome', 'cpf'], array_keys($erros), 'Everything wrong is said at once.');
        $this->assertStringNotContainsString($errado, implode($erros));
        $this->assertSame(['telefone'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'contato', ['telefone' => '123']))));
        $this->assertSame(['telefone'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'contato', ['telefone' => null]))), 'A volunteer cannot leave it empty.');
        $this->assertSame(['invasor'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'contato', ['invasor' => 1]))));
        $this->assertSame(['formacoes.0.nivel', 'formacoes.0.escola', 'formacoes.0.concluida'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'formacao', ['formacoes' => [[]]]))));
        $this->assertSame('+5511911111111', $this->pagina($this->ana)['contato']['dados']['telefone']);
    }

    /**
     * An import brought a phone with a digit missing. The page says so, and
     * does not hold the rest of the profile hostage: she may change her
     * nickname without solving the phone first.
     */
    public function testAnOldWrongValueIsPointedOutAndDoesNotBlockTheOtherCards(): void
    {
        $this->pedirParaSer($this->ana);
        $this->banco->executar("UPDATE pessoa SET telefone = '1191111' WHERE pessoa_id = ?", [$this->ana]);

        $this->assertSame(['telefone'], array_keys($this->pagina($this->ana)['contato']['corrigir']));
        $this->salvarCartao($this->ana, 'identificacao', ['apelido' => 'Aninha']);

        $faltas = $this->s->voluntariado->situacao($this->ana, 'ZZEXEMPLO')['faltas'];
        $this->assertSame([['contato', 'telefone', 'corrigir']], array_map(static fn(array $f) => [$f['cartao'], $f['campo'], $f['motivo']], $faltas));
        $this->assertStringNotContainsString('1191111', $faltas[0]['mensagem']);
    }

    /** Her CPF is shown as "•••.•••.••3-96", and sending that back changes nothing. */
    public function testTheCpfIsNeverShownWhole(): void
    {
        $cpf = self::cpf('111222333');
        $this->pedirParaSer($this->ana, ['identificacao' => ['cpf' => $cpf]]);

        $d = $this->pagina($this->ana)['identificacao']['dados'];
        $this->assertSame('•••.•••.••' . $cpf[8] . '-' . substr($cpf, 9), $d['cpf']);
        $this->assertStringNotContainsString($cpf, json_encode($this->s->perfil->ler($this->ana, 'ZZEXEMPLO'), JSON_THROW_ON_ERROR));

        $this->salvarCartao($this->ana, 'identificacao', ['cpf' => $d['cpf'], 'sem_cpf' => false]);
        $this->assertTrue($this->s->cpf->tem($this->ana));
        $this->assertSame(['cpf'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'identificacao', ['sem_cpf' => true]))), 'She has one: she can correct it, and not say that she has none.');
    }

    /**
     * Bruno types the CPF that is already on Ana's record: once when Ana only
     * typed it too, and once when HR checked that it is hers. If the page said
     * "this CPF is taken", anybody could find out who is here by trying
     * numbers. So everything Bruno sees is what he would see with a number
     * that nobody has. HR gets the pair to look at.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testACpfOfSomebodyElseLooksLikeAnyOther(bool $conferido): void
    {
        $deAna = self::cpf('111222333');
        $this->pedirParaSer($this->ana, ['identificacao' => ['cpf' => $deAna]]);
        if ($conferido) {
            $this->conferir($this->ana);
        }
        [$bruno, $carla] = [$this->novata('Bruno Teste'), $this->novata('Carla Teste')];
        $deCarla = self::cpf('444555666');

        $respostas = [$this->pedirParaSer($bruno, ['identificacao' => ['cpf' => $deAna]]), $this->pedirParaSer($carla, ['identificacao' => ['cpf' => $deCarla]])];

        $this->assertSame($respostas[1], $respostas[0]);
        $ver = function (int $pessoa, string $cpf): array {
            $cartao = $this->pagina($pessoa)['identificacao'];
            $this->assertSame('•••.•••.••' . $cpf[8] . '-' . substr($cpf, 9), $cartao['dados']['cpf']);
            unset($cartao['versao'], $cartao['dados']['cpf'], $cartao['dados']['nome']);
            return [$cartao, $this->s->voluntariado->situacao($pessoa, 'ZZEXEMPLO')['faltas'], $this->errosDe(fn() => $this->salvarCartao($pessoa, 'identificacao', ['sem_cpf' => true]))];
        };
        $this->assertSame($ver($carla, $deCarla), $ver($bruno, $deAna));
        $this->assertSame($conferido ? [$this->ana] : [$this->ana, $bruno], $this->s->cpf->buscar($deAna), 'Checked, it stays with Ana. Only typed, it may be of either.');
        $this->assertSame(1, $this->quantas('pessoa_duplicata', "$bruno IN (pessoa_a_id, pessoa_b_id)"));
    }

    /**
     * Ana and Bruno typed the same number. HR sees Ana's document. Bruno's
     * profile asks for his again, with words that say nothing of Ana. He
     * writes the right one, and it is all as if nothing had happened.
     */
    public function testWhoLostTheNumberIsAskedAgain(): void
    {
        $bruno = $this->novata('Bruno Teste');
        foreach ([$this->ana, $bruno] as $pessoa) {
            $this->pedirParaSer($pessoa, ['identificacao' => ['cpf' => self::cpf('111222333')]]);
        }
        $this->conferir($this->ana);

        $cartao = $this->pagina($bruno)['identificacao'];
        $this->assertNull($cartao['dados']['cpf']);
        $this->assertSame(['cpf' => 'Confira o número no documento e escreva o seu CPF de novo.'], $cartao['corrigir']);
        $this->assertSame([], $this->pagina($this->ana)['identificacao']['corrigir']);

        $this->salvarCartao($bruno, 'identificacao', ['cpf' => self::cpf('444555666')]);
        $this->assertSame([], $this->pagina($bruno)['identificacao']['corrigir']);
        $this->assertSame(1, $this->quantas('voluntario_registro', "pessoa_id = $bruno AND quem = 'usuario' AND acao = 'pessoa.mudar'"), 'It is written down who took it away.');
    }

    /**
     * HR checked Ana's number. She writes another one, and that one was
     * already checked with Carla: it is not kept. But Ana said that hers is
     * another, so what HR checked no longer counts, and it does not come back
     * when she writes the first number again.
     */
    public function testAnotherNumberUndoesTheCheckAlsoWhenItIsSomebodyElses(): void
    {
        [$deAna, $deCarla] = [self::cpf('111222333'), self::cpf('444555666')];
        $carla = $this->novata('Carla Teste');
        foreach ([[$this->ana, $deAna], [$carla, $deCarla]] as [$pessoa, $cpf]) {
            $this->pedirParaSer($pessoa, ['identificacao' => ['cpf' => $cpf]]);
            $this->conferir($pessoa);
        }
        $this->salvarCartao($this->ana, 'identificacao', ['cpf' => $deAna]);
        $this->assertTrue($this->s->cpf->identidadeConferida($this->ana), 'The same number again changes nothing.');

        $this->salvarCartao($this->ana, 'identificacao', ['cpf' => $deCarla]);
        $this->assertSame([false, true], [$this->s->cpf->identidadeConferida($this->ana), $this->s->cpf->identidadeConferida($carla)]);
        $this->salvarCartao($this->ana, 'identificacao', ['cpf' => $deAna]);
        $this->assertFalse($this->s->cpf->identidadeConferida($this->ana));
    }

    /** Five times in an hour, whatever the number. An hour later, again. What HR types for somebody does not count. */
    public function testACpfMayBeWrittenFiveTimesInAnHour(): void
    {
        $escrever = fn(int $n) => $this->salvarCartao($this->ana, 'identificacao', ['cpf' => self::cpf('11122233' . $n)]);
        $this->pedirParaSer($this->ana, ['identificacao' => ['cpf' => self::cpf('111222331')]]);
        foreach (range(2, 5) as $n) {
            $escrever($n);
        }
        $this->assertStringContainsString('uma hora', $this->recusa(Recusado::ESTADO, fn() => $escrever(6))->getMessage());
        $this->assertSame([$this->ana], $this->s->cpf->buscar(self::cpf('111222335')), 'The fifth is the one that stays.');
        $this->clock->moveTo($this->clock->now()->modify('+61 minutes')->format('Y-m-d H:i:s'));
        $escrever(6);
        $this->assertSame([$this->ana], $this->s->cpf->buscar(self::cpf('111222336')));
    }

    private function conferir(int $pessoa): void
    {
        $this->s->cpf->conferirIdentidade($pessoa, 'presencial', $this->user('rh'));
    }

    /** Without the key that locks the CPFs, the rest of the profile works, and nobody is stopped because of our fault. */
    public function testWithoutTheKeyTheCpfWaitsAndTheRestIsSaved(): void
    {
        self::usarChave(null);
        $this->novaRequisicao();

        $this->assertCount(1, $this->pedirParaSer($this->ana, ['identificacao' => ['cpf' => self::cpf('111222333')]])['avisos']);

        $this->assertSame(['cpf'], array_keys($this->pagina($this->ana)['identificacao']['corrigir']), 'She is asked again.');
        $this->assertSame([], $this->s->voluntariado->situacao($this->ana, 'ZZEXEMPLO')['faltas'], 'And it stops nothing.');
    }

    /**
     * HR saw Ana's document. Later she changes her name: maybe she married,
     * maybe the account is with somebody else now. HR gets the name before
     * and after, once. Another way to write the same name is not a change.
     */
    public function testANewNameAfterTheIdentityWasCheckedGoesToHr(): void
    {
        $this->pedirParaSer($this->ana, ['identificacao' => ['cpf' => self::cpf('111222333')]]);
        $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ana Exemplo Teste']);
        $this->assertSame(0, $this->quantas('pessoa_nome_mudanca'), 'Nobody had checked anything yet.');
        $this->s->cpf->conferirIdentidade($this->ana, 'presencial', $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'))->getUserId());

        $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ána Exemplo Teste']);
        $this->assertSame(0, $this->quantas('pessoa_nome_mudanca'));

        $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ana Exemplo Silva']);
        $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ana Exemplo Souza']);
        $this->assertSame([['nome_antes' => 'Ána Exemplo Teste', 'nome_depois' => 'Ana Exemplo Souza']], $this->banco->linhas('SELECT nome_antes, nome_depois FROM pessoa_nome_mudanca'));
        $this->assertTrue($this->s->cpf->identidadeConferida($this->ana), 'The check stays until HR decides.');

        $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ana Exemplo Teste']);
        $this->assertSame(0, $this->quantas('pessoa_nome_mudanca'), 'Back to the name that was checked: nothing to decide.');
    }

    /** "ana teste silva" is accepted, and the page may offer "Ana Teste Silva". It is only an offer. */
    public function testACorrectionOfCapitalLettersIsOnlyOffered(): void
    {
        $salvo = $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'ana teste silva']);

        $this->assertSame('ana teste silva', $salvo['dados']['nome']);
        $this->assertSame(['nome' => 'Ana Teste Silva'], $salvo['sugestoes']);
    }

    /**
     * A spreadsheet of an earlier year said that she studied. Only she knows
     * whether that is still true, so she is asked once, with one tap. The
     * next year, if the course should be over by then, she is asked again.
     */
    public function testAnEducationFromAnImportIsConfirmedWithOneTap(): void
    {
        $this->pedirParaSer($this->ana);
        $this->banco->executar('DELETE FROM pessoa_formacao WHERE pessoa_id = ?', [$this->ana]);
        $this->s->ficha->registrarFormacao($this->ana, 'graduacao', 'Engenharia', 'Universidade Exemplo', 2099, false);
        $motivos = fn() => array_column($this->s->voluntariado->situacao($this->ana, 'ZZEXEMPLO')['faltas'], 'motivo', 'campo');
        $this->assertSame(['formacoes' => 'confirmar'], $motivos());

        $igual = $this->pagina($this->ana)['formacao']['dados']['formacoes'];
        $this->salvarCartao($this->ana, 'formacao', ['formacoes' => $igual]);
        $this->assertSame([], $motivos());

        $this->clock->moveTo('2100-02-01 10:00:00');
        $this->assertSame(['formacoes' => 'confirmar'], $motivos(), 'She was to finish in 2099.');
        $this->salvarCartao($this->ana, 'formacao', ['formacoes' => $igual]);
        $this->assertSame([], $motivos(), 'It took longer: "Continua igual" is a possible answer.');
        $igual[] = ['nivel' => 'mestrado', 'curso' => null, 'escola' => 'Universidade Exemplo', 'concluida' => false, 'ano' => 2098];
        $this->assertSame(['formacoes.1.ano'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'formacao', ['formacoes' => $igual]))), 'A new one cannot be going to end in the past.');
    }

    /** The answer about teams is hers to change at any time, and each change is a new one for HR to read. What the old one was stays on record. */
    public function testAChangedAnswerAboutTeamsWaitsForHrAgain(): void
    {
        $this->pedirParaSer($this->ana);
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->salvarCartao($this->ana, 'equipes', ['tem_vinculo' => true, 'texto' => 'Fui da equipe Exemplo.']);
        $relacao = (int) $this->banco->valor('SELECT relacao_id FROM pessoa_relacao_equipe WHERE pessoa_id = ? AND substituida_em IS NULL', [$this->ana]);
        $this->s->relacoes->semImpedimento('ZZEXEMPLO', [$relacao], $rh);

        $this->salvarCartao($this->ana, 'equipes', ['tem_vinculo' => true, 'texto' => 'Fui da equipe Exemplo.']);
        $this->assertSame(1, $this->quantas('pessoa_relacao_equipe', "pessoa_id = $this->ana"), 'The same words are not a new answer.');

        $this->salvarCartao($this->ana, 'equipes', ['texto' => 'Meu irmão corre na equipe Exemplo.']);
        $this->assertSame(1, $this->quantas('pessoa_relacao_equipe r', "pessoa_id = $this->ana AND substituida_em IS NULL AND NOT EXISTS (SELECT 1 FROM pessoa_relacao_avaliacao a WHERE a.relacao_id = r.relacao_id)"));
        $this->assertSame(2, $this->quantas('pessoa_relacao_equipe', "pessoa_id = $this->ana"));
        $this->assertSame(['texto'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'equipes', ['texto' => '  ']))));
    }

    /** She may stop the invitations and take that back. The size of the shirt comes from a list. */
    public function testPreferences(): void
    {
        $this->pedirParaSer($this->ana);

        $salvo = $this->salvarCartao($this->ana, 'preferencias', ['camiseta' => 'GG', 'recebe_convites' => false]);
        $this->assertSame(['GG', false], [$salvo['dados']['camiseta'], $salvo['dados']['recebe_convites']]);
        $this->assertSame('GG', $this->salvarCartao($this->ana, 'preferencias', ['recebe_convites' => true])['dados']['camiseta']);

        $this->assertSame(['camiseta'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'preferencias', ['camiseta' => 'enorme']))));
        $this->assertSame(['guardadas'], array_keys($this->errosDe(fn() => $this->salvarCartao($this->ana, 'preferencias', ['guardadas' => []]))));
    }

    /**
     * People who do nothing for years are erased, once SAE decides after how
     * long. Ana comes back only to say that her education is still right.
     * That is stored in another table, so her record must also say that
     * something happened today, or she would be erased as inactive.
     */
    public function testSavingAnyCardCountsAsBeingHere(): void
    {
        $ana = $this->pronta('Ana Teste');
        foreach (['formacao' => self::naGraduacao()['formacao'], 'equipes' => ['texto' => 'Sim'], 'contato' => []] as $cartao => $dados) {
            $this->banco->executar("UPDATE pessoa SET atualizado_em = '2090-01-01' WHERE pessoa_id = ?", [$ana]);
            $this->salvarCartao($ana, $cartao, $dados);
            $this->assertSame(self::ABERTA, $this->banco->valor('SELECT atualizado_em FROM pessoa WHERE pessoa_id = ?', [$ana]), $cartao);
        }
    }

    /** The notice changed while the page was open: she would be agreeing with words she did not see, so she reads the new one first. */
    public function testAnotherVersionOfTheNoticeIsRefused(): void
    {
        $versao = $this->pagina($this->ana)['contato']['versao'];

        $this->recusa(Recusado::ESTADO, fn() => $this->s->perfil->salvar($this->ana, 'ZZEXEMPLO', 'contato', $versao, $this->aviso($this->ana) + 1, ['telefone' => '11 91111-1111']));
        $this->assertNull($this->pagina($this->ana)['contato']['dados']['telefone']);
    }
}
