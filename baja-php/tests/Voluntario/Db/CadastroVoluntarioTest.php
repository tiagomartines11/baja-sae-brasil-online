<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use PHPUnit\Framework\Attributes\Group;

/**
 * Registering as a volunteer: the person's side (BAJAAPP-119).
 *
 * THE STORY. Ana signs in and has never volunteered. First she says who she
 * is (the registration, once in her life), then she signs up to this year's
 * event. HR looks at the registration when it can: she does not have to wait
 * for that to sign up.
 *
 * InscricaoDbTestCase explains the forms. cadastrar() sends the registration
 * as Ana would, and inscrever() the sign-up.
 */
#[Group('voluntarios')]
final class CadastroVoluntarioTest extends InscricaoDbTestCase
{
    private function ler(int $pessoa): ?array
    {
        return $this->s->cadastroVoluntario->ler('ZZEXEMPLO', $pessoa);
    }

    private function valores(int $pessoa): array
    {
        return $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $pessoa)['valores'];
    }

    /** @return string[] the questions with an error */
    private function erros(callable $acao): array
    {
        try {
            $acao();
        } catch (RespostasInvalidas $e) {
            return array_keys($e->erros);
        }
        return [];
    }

    /**
     * Without a registration there is no sign-up, and one that is only half
     * filled in does not count. Once it is sent she signs up at once, though
     * nobody approved her yet. No login of the judge area is created.
     */
    public function testEverythingInOneVisit(): void
    {
        $logins = $this->quantas('user');
        $ana = $this->novata('Ana Teste');
        $assinar = function () use ($ana): void {
            $tela = $this->s->inscricoes->formulario($this->campanha, $ana);
            $this->s->inscricoes->enviar($this->campanha, $ana, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], self::respostas());
        };
        $this->assertNull($this->ler($ana));
        $this->recusa(Recusado::ESTADO, $assinar);
        $this->s->cadastroVoluntario->salvarRascunho('ZZEXEMPLO', $ana, ['telefone' => '11 91111-1111'], null);
        $this->assertSame('rascunho', $this->ler($ana)['estado']);
        $this->recusa(Recusado::ESTADO, $assinar);

        $this->assertSame(['em_analise', []], array_slice(array_values($this->cadastrar($ana)), 1));
        $this->assertSame(['Em análise', '2099-01-10 10:00:00', null], [$this->ler($ana)['rotulo'], $this->ler($ana)['enviado_em'], $this->ler($ana)['mensagem']]);
        $assinar();
        $this->assertSame('inscrito', $this->estado($this->candidatura($ana)));
        $this->assertSame($logins, $this->quantas('user'));
    }

    /**
     * Bia came from an old spreadsheet. Her form opens with what is on file,
     * and sending it back exactly as it came is accepted and changes nothing.
     * The CPF is not among the values: only its last digits are shown, and
     * leaving that question blank keeps it.
     */
    public function testWhatWeAlreadyKnow(): void
    {
        $bia = $this->s->pessoas->criar(['nome' => 'Bia Teste', 'telefone' => '11 93333-3333'], 'importacao');
        $this->s->cpf->guardar($bia, self::cpf('123123123'), 'importacao');
        $this->s->ficha->registrarFormacao($bia, 'mestrado', 'Física', null, 2088, true);
        $this->s->ficha->adicionarArea($bia, 'Eletrônica');

        $tela = $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $bia);
        $this->assertSame(['nome' => 'Bia Teste', 'telefone' => '11 93333-3333', 'tem-cpf' => true, 'areas' => ['eletronica'], 'nivel' => 'mestrado', 'formado' => true, 'ano-formatura' => 2088], $tela['valores']);
        $this->assertSame(substr(self::cpf('123123123'), -3), substr($tela['cpf'], -3));
        $this->assertStringNotContainsString(self::cpf('123123123'), json_encode($tela));

        $antes = [$this->s->pessoas->dados($bia), $this->banco->coluna('SELECT nivel FROM pessoa_formacao WHERE pessoa_id = ?', [$bia])];
        $this->s->cadastroVoluntario->enviar('ZZEXEMPLO', $bia, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $tela['valores'] + ['ja-foi-equipe' => false]);
        $this->assertSame($antes, [$this->s->pessoas->dados($bia), $this->banco->coluna('SELECT nivel FROM pessoa_formacao WHERE pessoa_id = ?', [$bia])]);
        $this->assertTrue($this->s->cpf->tem($bia));
        $this->assertFalse($this->valores($bia)['ja-foi-equipe'], 'no profile field holds this one: it comes from the form she sent');
    }

    /**
     * Two things may say a different phone: the form Ana filled in and her
     * record. While she is typing, her draft wins. Once it is sent, the
     * record does: HR may have corrected it since.
     */
    public function testTheNewestWins(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->cadastrar($ana, ['telefone' => 'um']);
        $this->s->cadastroVoluntario->salvarRascunho('ZZEXEMPLO', $ana, ['telefone' => 'dois'], $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $ana)['salvo']['envio_id']);
        $this->assertSame('dois', $this->valores($ana)['telefone']);
        $this->cadastrar($ana, ['telefone' => 'tres']);
        $this->s->pessoas->corrigir($ana, ['telefone' => 'quatro']);
        $this->assertSame('quatro', $this->valores($ana)['telefone']);
    }

    /** The sign-up form too: Ana comes back to change a day and finds what she chose. "I agree" is never filled in for her. */
    public function testTheSignUpFormComesFilledIn(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->cadastrar($ana);
        $this->assertSame([], $this->s->inscricoes->formulario($this->campanha, $ana)['valores']);
        $this->inscrever($ana, ['observacoes' => 'Chego tarde']);
        $tela = $this->s->inscricoes->formulario($this->campanha, $ana);
        $this->assertSame(['rodadas', 'quando', 'preferencia', 'observacoes'], array_keys($tela['valores']));
        $this->assertSame(['projeto', 'final'], $tela['valores']['preferencia']);

        // What the page got can be sent back as it is.
        $enviar = fn(array $mais) => $this->s->inscricoes->enviar($this->campanha, $ana, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $tela['valores'] + $mais);
        $this->assertSame(['compromisso'], $this->erros(fn() => $enviar([])));
        $enviar(['compromisso' => true]);
        $this->assertSame([['inicio' => '2099-03-20 12:00:00', 'fim' => '2099-03-21 00:00:00', 'nota' => null]], $this->s->candidaturas->disponibilidade($this->candidatura($ana))->periodos);
    }

    /**
     * Caio types the CPF that is on Bia's record: a typing mistake, a second
     * record of his own, or somebody trying numbers to learn who is here.
     * He sees what everybody sees. HR sees the conflict, and cannot approve
     * him until it is solved. Then he types his own, and it is.
     */
    public function testACpfThatIsOnAnotherRecord(): void
    {
        $bia = $this->pessoa('Bia Teste');
        $this->s->cpf->guardar($bia, self::cpf('123123123'), 'manual');
        [$caio, $duda] = [$this->novata('Caio Teste'), $this->novata('Duda Teste')];
        $comum = $this->cadastrar($duda, ['tem-cpf' => true, 'cpf' => self::cpf('321321321')]);
        $dele = $this->cadastrar($caio, ['tem-cpf' => true, 'cpf' => self::cpf('123123123')]);
        $this->assertSame(array_diff_key($comum, ['cadastro_id' => 0]), array_diff_key($dele, ['cadastro_id' => 0]));
        $this->assertSame(array_diff_key($this->ler($duda), ['cadastro_id' => 0]), array_diff_key($this->ler($caio), ['cadastro_id' => 0]));
        $this->assertSame('•••••••••••', $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $caio)['cpf'], 'he did answer; which digits is not said');

        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $cargo = $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', 'assessor');
        $ficha = $this->s->analiseCadastros->ler($dele['cadastro_id'], $rh);
        $this->assertSame(['em_conflito', 1], [$ficha['cpf'], $ficha['duplicatas']['de_outros'] + count($ficha['duplicatas']['pares'])]);
        $this->recusa(Recusado::EM_USO, fn() => $this->s->analiseCadastros->aprovar($dele['cadastro_id'], $cargo, $rh, semCpf: true));

        $this->cadastrar($caio, ['tem-cpf' => true]); // Sent again with the question blank: still the same conflict.
        $this->recusa(Recusado::EM_USO, fn() => $this->s->analiseCadastros->aprovar($dele['cadastro_id'], $cargo, $rh));
        $this->cadastrar($caio, ['tem-cpf' => true, 'cpf' => self::cpf('231231231')]);
        $this->s->analiseCadastros->aprovar($dele['cadastro_id'], $cargo, $rh);
        $this->assertSame('aprovado', $this->ler($caio)['estado']);
    }

    /** The CPF is required, unless they say that they have none. An invalid one is an error that says which question. */
    public function testTheCpfIsRequired(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->assertSame(['cpf'], $this->erros(fn() => $this->cadastrar($ana, ['tem-cpf' => true])));
        $this->assertSame(['cpf'], $this->erros(fn() => $this->cadastrar($ana, ['tem-cpf' => true, 'cpf' => '12345678900'])));
        $this->cadastrar($ana, ['tem-cpf' => false]);
        $this->assertSame('nao_tem', $this->banco->valor('SELECT cpf_situacao FROM voluntario_cadastro WHERE pessoa_id = ?', [$ana]));
    }

    /** The server lost its encryption key: Ana's registration still goes in, she is told that the CPF will be asked again, and it is. */
    public function testWithoutTheKey(): void
    {
        $this->expectErrorLog();
        $ana = $this->novata('Ana Teste');
        self::usarChave(null);
        $this->novaRequisicao();
        $this->assertCount(1, $this->cadastrar($ana, ['tem-cpf' => true, 'cpf' => self::cpf('123123123')])['avisos']);
        self::usarChave('a');
        $this->novaRequisicao();
        $this->assertSame(['cpf'], $this->erros(fn() => $this->cadastrar($ana, ['tem-cpf' => true])));
        $this->assertSame([], $this->cadastrar($ana, ['tem-cpf' => true, 'cpf' => self::cpf('123123123')])['avisos']);
    }

    /**
     * HR asks Ana something. She reads the message, answers by sending the
     * form again, and is back in the queue, without the old message. Once
     * approved she can still correct her phone, and stays approved. If she is
     * refused, she cannot send it again, nor sign up.
     */
    public function testTheConversationWithHr(): void
    {
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $ana = $this->novata('Ana Teste');
        $id = $this->cadastrar($ana)['cadastro_id'];
        $this->s->analiseCadastros->pedirInformacao($id, 'Em que ano você se formou?', $rh, 'O ano parece errado');
        $this->assertSame(['falta_informacao', 'Em que ano você se formou?'], [$this->ler($ana)['estado'], $this->ler($ana)['mensagem']]);
        $this->assertSame('em_analise', $this->cadastrar($ana, ['ano-formatura' => 2089])['estado']);
        $this->assertNull($this->ler($ana)['mensagem']);

        $this->s->analiseCadastros->aprovar($id, $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', 'assessor'), $rh, semCpf: true);
        $this->assertSame('aprovado', $this->cadastrar($ana, ['telefone' => '11 94444-4444'])['estado']);

        $this->s->analiseCadastros->reabrir($id, 'Engano', $rh);
        $this->s->analiseCadastros->recusar($id, 'Motivo que só o RH lê', 'Não vamos seguir desta vez.', $rh);
        $this->assertSame(['recusado', 'Não vamos seguir desta vez.'], [$this->ler($ana)['estado'], $this->ler($ana)['mensagem']]);
        $this->assertStringNotContainsString('só o RH lê', json_encode($this->ler($ana), JSON_UNESCAPED_UNICODE));
        $this->recusa(Recusado::ESTADO, fn() => $this->cadastrar($ana));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->cadastroVoluntario->salvarRascunho('ZZEXEMPLO', $ana, [], null));
        $tela = $this->s->inscricoes->formulario($this->campanha, $ana);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->inscricoes->enviar($this->campanha, $ana, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], self::respostas()));
    }

    /** HR published another version of the form, or of the notice, while Ana was typing. */
    public function testTheFormChangedMeanwhile(): void
    {
        $ana = $this->novata('Ana Teste');
        $tela = $this->s->cadastroVoluntario->formulario('ZZEXEMPLO', $ana);
        [$versao, $aviso] = [$tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id']];
        foreach ([[$versao - 1, $aviso], [$versao, $aviso + 1]] as [$v, $a]) {
            $this->recusa(Recusado::ESTADO, fn() => $this->s->cadastroVoluntario->enviar('ZZEXEMPLO', $ana, $v, $a, self::doCadastro()));
        }
        $this->assertNull($this->ler($ana));
    }

    /**
     * A regional program (ZZSUB) under ZZEXEMPLO has no registration form of
     * its own. Ana's registration serves both, whichever one the page names.
     */
    public function testOneRegistrationForAProgramAndThoseUnderIt(): void
    {
        $this->con->exec("INSERT INTO programa (programa_id, nome, parent_id) VALUES ('ZZSUB', 'Programa regional de teste', 'ZZEXEMPLO')");
        $this->novaRequisicao();
        $ana = $this->novata('Ana Teste');
        $id = $this->cadastrar($ana)['cadastro_id'];
        $this->assertSame([$id, 'ZZEXEMPLO'], array_slice(array_values($this->s->cadastroVoluntario->ler('ZZSUB', $ana)), 0, 2));
        $this->s->cadastroVoluntario->exigirEnviado('ZZSUB', $ana);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->cadastroVoluntario->formulario('AERO', $ana));
    }

    /**
     * What a registration form must have, and must not. HR is told on loading
     * the file, and a campaign does not open for a program without one.
     */
    public function testAFormThatIsNotARegistration(): void
    {
        $dados = self::exemplo('inscricao.json');
        foreach (['inscricao' => 'inscrição em um evento', 'alimentacao' => 'pessoa.nome'] as $formulario => $dito) {
            $this->assertStringContainsString($dito, $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->programas->configurar('ZZEXEMPLO', $formulario, 'privacidade', null, null))->getMessage());
        }
        $dados['formularios'][0]['secoes'][] = ['titulo' => 'Saúde', 'perguntas' => [['codigo' => 'dieta', 'tipo' => 'texto_curto', 'enunciado' => 'Come de tudo?', 'sensivel' => true, 'texto' => 'consentimento-alimentar']]];
        $this->assertStringContainsString('dieta', $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->carregar($dados))->getMessage());

        $this->banco->executar("DELETE FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $this->assertStringContainsString('cadastro de voluntários', implode($this->s->campanhas->oQueFalta($this->campanha)));
    }

    /**
     * Ana has two records, each with a registration, and HR joins them. The
     * approved one counts, whichever is asked about. Joining changes neither,
     * so separating them gives each its own back.
     */
    public function testJoinedRecords(): void
    {
        [$velha, $nova] = [$this->pessoa('Ana Teste'), $this->novata('Ana Teste')];
        $this->s->registroCadastro->criar('ZZEXEMPLO', $velha, \Baja\Voluntario\EstadoCadastro::APROVADO, 'importacao');
        $this->cadastrar($nova);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$nova, $velha]);
        $this->assertSame(['aprovado', 'aprovado'], [$this->ler($velha)['estado'], $this->ler($nova)['estado']]);
        $this->banco->executar('UPDATE pessoa SET unida_a_id = NULL WHERE pessoa_id = ?', [$velha]);
        $this->assertSame(['aprovado', 'em_analise'], [$this->ler($velha)['estado'], $this->ler($nova)['estado']]);
    }
}
