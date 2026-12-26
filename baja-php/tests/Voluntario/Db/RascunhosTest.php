<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\Group;

/**
 * Saving while typing, on more than one device (BAJAAPP-119).
 *
 * Ana starts her registration on the phone and goes on at the computer. The
 * page of each device only knows what formulario() gave it. The CPF is never
 * given back, so the page only knows that there is one saved ("guardadas"),
 * and asks to keep it with {"manter": true}.
 */
#[Group('voluntarios')]
final class RascunhosTest extends InscricaoDbTestCase
{
    private const MANTER = ['manter' => true];

    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->novata('Ana Teste');
    }

    private function salvar(array $respostas, ?int $anterior): array
    {
        return $this->s->cadastroVoluntario->salvarRascunho('ZZEXEMPLO', $this->ana, $respostas, $anterior);
    }

    private function tela(): array
    {
        return $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $this->ana);
    }

    private function enviarCadastro(array $respostas): array
    {
        $tela = $this->tela();
        return $this->s->cadastroVoluntario->enviar('ZZEXEMPLO', $this->ana, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $respostas);
    }

    /** The phone saves a CPF. The computer never sees it, saves twice with "keep it", and sends. The CPF arrives where it belongs, and the draft's copy is gone. */
    public function testTheCpfSurvivesAnotherDevice(): void
    {
        $this->assertSame([null, []], [$this->tela()['salvo'], $this->tela()['guardadas']]);
        $salvo = $this->salvar(['tem-cpf' => true, 'cpf' => self::cpf('123123123')], null);
        $this->assertSame([self::ABERTA, []], [$salvo['em'], $salvo['erros']]);

        $tela = $this->tela();
        $this->assertSame([['envio_id' => $salvo['envio_id'], 'estado' => 'rascunho', 'em' => self::ABERTA], ['cpf']], [$tela['salvo'], $tela['guardadas']]);
        $this->assertStringNotContainsString(self::cpf('123123123'), json_encode($tela));
        $this->assertStringNotContainsString(self::cpf('123123123'), json_encode([$this->banco->linhas('SELECT * FROM voluntario_resposta'), $this->banco->linhas('SELECT * FROM voluntario_resposta_sigilosa')]));
        $id = $salvo['envio_id'];
        foreach (['um', 'dois'] as $apelido) {
            $id = $this->salvar(['tem-cpf' => true, 'cpf' => self::MANTER, 'apelido' => $apelido], $id)['envio_id'];
        }
        $this->assertFalse($this->s->cpf->tem($this->ana), 'only a draft so far');
        $this->enviarCadastro(self::doCadastro(['tem-cpf' => true, 'cpf' => self::MANTER]));
        $this->assertSame($this->ana, $this->s->cpf->buscar(self::cpf('123123123')));
        $this->assertSame(0, $this->quantas('voluntario_resposta_sigilosa'));
    }

    /** Blank means blank: she deleted the number. "Keep it" with nothing saved is a blank too, so sending asks for the CPF. */
    public function testABlankIsNotKeep(): void
    {
        $id = $this->salvar(['tem-cpf' => true, 'cpf' => self::cpf('123123123')], null)['envio_id'];
        $this->salvar(['tem-cpf' => true], $id);
        $this->assertSame([], $this->tela()['guardadas']);
        try {
            $this->enviarCadastro(self::doCadastro(['tem-cpf' => true, 'cpf' => self::MANTER]));
            $this->fail('sent without a CPF');
        } catch (RespostasInvalidas $e) {
            $this->assertSame(['cpf'], array_keys($e->erros));
        }
    }

    /**
     * The phone and the computer both opened the page. The computer saves.
     * Now the phone saves what it had: refused, and the computer's text stays.
     * The same when the computer already sent the form.
     */
    public function testAnOldScreenDoesNotOverwrite(): void
    {
        $celular = $this->salvar(['apelido' => 'Celular'], null)['envio_id'];
        $this->salvar(['apelido' => 'Computador'], $celular);
        foreach ([$celular, null] as $velho) {
            $this->recusa(Recusado::DESATUALIZADO, fn() => $this->salvar(['apelido' => 'Celular'], $velho));
        }
        $this->assertSame('Computador', $this->tela()['valores']['apelido']);

        $computador = $this->tela()['salvo']['envio_id'];
        $this->cadastrar($this->ana);
        $this->recusa(Recusado::DESATUALIZADO, fn() => $this->salvar(['apelido' => 'Celular'], $computador));
        $this->assertSame('enviado', $this->tela()['salvo']['estado']);
        $this->salvar(['apelido' => 'De novo'], $this->tela()['salvo']['envio_id']);
        $this->assertSame('De novo', $this->tela()['valores']['apelido']);
    }

    /** One wrong answer: it is named, and the others are saved. */
    public function testAWrongAnswerDoesNotLoseTheOthers(): void
    {
        $salvo = $this->salvar(['apelido' => 'Aninha', 'tem-cpf' => true, 'cpf' => '111.111.111-11', 'nivel' => 'inventado'], null);
        $this->assertSame(['cpf', 'nivel'], array_keys($salvo['erros']));
        $this->assertStringNotContainsString('111', json_encode($salvo['erros']));
        $this->assertSame('Aninha', $this->tela()['valores']['apelido']);
        $this->assertSame([], $this->tela()['guardadas']);
    }

    /** The server lost its key. The CPF cannot be kept, and is named; everything else is saved. */
    public function testWithoutTheKeyOnlyTheCpfIsLeftOut(): void
    {
        self::usarChave(null);
        $salvo = $this->salvar(['apelido' => 'Aninha', 'tem-cpf' => true, 'cpf' => self::cpf('123123123')], null);
        $this->assertSame(['cpf'], array_keys($salvo['erros']));
        $this->assertSame('Aninha', $this->tela()['valores']['apelido']);
        self::usarChave('a');
    }

    /**
     * A program asks about health in the sign-up form. The answer is kept in
     * the same way, with the consent given to it. HR then publishes another
     * text to consent to: the old consent does not count for it, so it is not
     * kept and Ana is asked again.
     */
    public function testASensitiveAnswerInTheSignUp(): void
    {
        $dados = self::exemplo('inscricao.json');
        foreach ($dados['formularios'] as &$f) {
            if ($f['codigo'] === 'inscricao') {
                $f['secoes'][] = ['titulo' => 'Saúde', 'perguntas' => [['codigo' => 'saude', 'tipo' => 'texto_curto', 'enunciado' => 'Algo?', 'sensivel' => true, 'texto' => 'consentimento-alimentar']]];
            }
        }
        $this->carregar($dados);
        $this->cadastrar($this->ana);
        $tela = fn() => $this->s->inscricoes->formulario($this->campanha, $this->ana);
        $salvar = fn(array $respostas) => $this->s->inscricoes->salvarRascunho($this->campanha, $this->ana, $respostas, $tela()['salvo']['envio_id'] ?? null);
        $salvar(['saude' => ['valor' => 'Alergia inventada', 'consentimento' => true]]);
        $salvar(['saude' => self::MANTER, 'observacoes' => 'Oi']);
        $this->assertSame(['saude'], $tela()['guardadas']);
        $this->assertStringNotContainsString('Alergia', json_encode($tela()));
        $enviar = fn(array $mais) => $this->s->inscricoes->enviar($this->campanha, $this->ana, $tela()['formulario']['versao_id'], (int) $tela()['privacidade']['texto_id'], self::respostas($mais));
        $enviar(['saude' => self::MANTER]);
        $this->assertSame(['saude' => 'Alergia inventada'], $this->s->envios->sigilosasDaPropriaPessoa($tela()['salvo']['envio_id']));
        $this->assertSame(['saude'], $tela()['guardadas'], 'also after sending, when she comes back to correct something');

        foreach ($dados['textos'] as &$texto) {
            $texto['versao'] = $texto['codigo'] === 'consentimento-alimentar' ? '3' : $texto['versao'];
        }
        $this->carregar($dados);
        $this->assertSame([], $tela()['guardadas']);
        $enviar(['saude' => self::MANTER]);
        $this->assertSame(['saude' => null], $this->s->envios->sigilosasDaPropriaPessoa($tela()['salvo']['envio_id']));
    }

    /** "Keep it" is only for what never goes back to the page. */
    public function testKeepOnAnOrdinaryQuestion(): void
    {
        $this->assertSame(['apelido'], array_keys($this->salvar(['apelido' => self::MANTER], null)['erros']));
    }

    /** She never sent it. After the period of the sign-up's answers, what she had typed goes away, the CPF too. */
    public function testAnAbandonedDraftIsDeleted(): void
    {
        $this->salvar(['tem-cpf' => true, 'cpf' => self::cpf('123123123')], null);
        $this->s->retencao->definir('inscricao', 30, null);
        $this->clock->moveTo('2099-02-09 10:00:00');
        $this->assertSame(0, $this->s->retencao->aplicar(true)['inscricao']['linhas']);
        $this->clock->moveTo('2099-02-11 10:00:00');
        $this->assertSame(1, $this->s->retencao->aplicar(true)['inscricao']['linhas']);
        $this->assertSame([0, 0], [$this->quantas('voluntario_envio'), $this->quantas('voluntario_resposta_sigilosa')]);
    }
}
