<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Asking to be a volunteer, from the profile (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * It is done once in a lifetime, and then HR decides. If something were lost
 * between the person's screen and HR, the person would wait for an answer
 * that nobody knows is due. So it is all saved, with the request, or nothing
 * is, and the page says what is missing.
 */
#[Group('voluntarios')]
final class VoluntariadoTest extends InscricaoDbTestCase
{
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->novata('Ana Teste');
    }

    private function situacao(): array
    {
        return $this->s->voluntariado->situacao($this->ana, 'ZZEXEMPLO');
    }

    /** Before anything: she never asked, and the page lists the four things that are missing, each with the reason. */
    public function testWhatIsMissingBeforeAsking(): void
    {
        $s = $this->situacao();

        $this->assertSame([null, null, null, true], [$s['estado'], $s['mensagem'], $s['pedido_em'], $s['pede_motivacao']]);
        $this->assertSame(['contato.telefone', 'identificacao.cpf', 'formacao.formacoes', 'equipes.texto'], array_map(static fn(array $f) => "{$f['cartao']}.{$f['campo']}", $s['faltas']));
        $this->assertSame(['falta'], array_values(array_unique(array_column($s['faltas'], 'motivo'))));
        $this->assertNotContains('', array_column($s['faltas'], 'porque'));
        $this->assertCount(7, $s['cartoes'], 'She sees every card here, and on her profile only the two of everybody.');
    }

    /** One button saves the cards and asks HR. */
    public function testAskingSavesTheCardsAndWaitsForHr(): void
    {
        $this->assertSame(['estado' => 'em_analise', 'avisos' => []], $this->pedirParaSer($this->ana, [], 'Quero aprender.'));

        $s = $this->situacao();
        $this->assertSame(['em_analise', [], self::ABERTA], [$s['estado'], $s['faltas'], $s['pedido_em']]);
        $c = $this->banco->linha('SELECT motivacao, origem FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->ana]);
        $this->assertSame(['motivacao' => 'Quero aprender.', 'origem' => 'inscricao'], $c);
        $this->assertSame(0, $this->quantas('voluntario_envio'), 'There is no form any more: the answers are the profile.');
    }

    /** The phone is right and the education is missing: nothing is saved, or she would not know what was. */
    public function testItIsAllOrNothing(): void
    {
        $erros = $this->errosDe(fn() => $this->pedirParaSer($this->ana, ['formacao' => null, 'equipes' => ['texto' => '']]));

        $this->assertSame(['equipes.texto', 'formacao.formacoes'], array_keys($erros), 'The card comes first in the name of the field.');
        $this->assertNull($this->situacao()['estado']);
        $this->assertCount(4, $this->situacao()['faltas']);
        $this->assertSame(0, $this->quantas('voluntario_aceite', "pessoa_id = $this->ana"));
    }

    /** HR asks for something. She sees the message, corrects it, and sends again without filling the rest again. */
    public function testAnsweringWhatHrAsked(): void
    {
        $this->pedirParaSer($this->ana, [], 'Quero aprender.');
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $id = (int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->ana]);
        $this->s->analiseCadastros->pedirInformacao($id, 'Qual é o seu curso?', $rh);
        $this->assertSame(['falta_informacao', 'Qual é o seu curso?'], [$this->situacao()['estado'], $this->situacao()['mensagem']]);

        $this->assertSame('em_analise', $this->pedirParaSer($this->ana, ['contato' => null, 'identificacao' => null, 'equipes' => null])['estado']);

        $this->assertNull($this->situacao()['mensagem']);
        $this->assertSame('Quero aprender.', $this->banco->valor('SELECT motivacao FROM voluntario_cadastro WHERE cadastro_id = ?', [$id]), 'She did not write it again, and it is not lost.');
    }

    /** Once approved, she changes her profile without going back to the line. */
    public function testAfterApprovalNothingWaitsAgain(): void
    {
        $this->pedirParaSer($this->ana);
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $id = (int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->ana]);
        $this->s->analiseCadastros->aprovar($id, $this->s->cadastros->idDoCodigo('cargo', 'ZZEXEMPLO', 'assessor'), $rh, semCpf: true);

        $this->salvarCartao($this->ana, 'contato', ['telefone' => '21 98888-7777']);
        $this->assertSame('aprovado', $this->situacao()['estado']);
        $this->assertSame('aprovado', $this->pedirParaSer($this->ana)['estado'], 'Not even by asking again.');
        $this->assertSame(1, $this->quantas('voluntario_cadastro', "pessoa_id = $this->ana"));
    }

    /** HR refused her. Sending again does not reopen it: only HR does. */
    public function testARefusedPersonCannotAskAgain(): void
    {
        $this->pedirParaSer($this->ana);
        $rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $id = (int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$this->ana]);
        $this->s->analiseCadastros->recusar($id, 'Nota do RH.', 'Neste ano não foi possível.', $rh);

        // "Write to HR" helps nobody without an address. It is the one where the answers to the program's e-mails go.
        $recusa = fn(): string => $this->recusa(Recusado::ESTADO, fn() => $this->pedirParaSer($this->ana))->getMessage();
        $this->assertSame('O seu pedido para ser voluntário não foi aprovado. Se tiver dúvidas, escreva para voluntarios@exemplo.invalid.', $recusa());
        $this->banco->executar("DELETE FROM voluntario_remetente WHERE programa_id = 'ZZEXEMPLO'");
        $this->assertSame('O seu pedido para ser voluntário não foi aprovado.', $recusa(), 'Without an address, the page does not tell her to write to nowhere.');
        $this->assertSame('Neste ano não foi possível.', $this->situacao()['mensagem']);
        $this->assertStringNotContainsString('Nota do RH', json_encode($this->situacao(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** She came in a spreadsheet of an earlier year, already approved. The page asks only for what is not there, and does not ask why she wants to take part. */
    public function testSomebodyFromAnImportOnlyCompletesWhatIsMissing(): void
    {
        $this->pessoaImportada();

        $s = $this->situacao();

        $this->assertSame(['aprovado', null, false], [$s['estado'], $s['pedido_em'], $s['pede_motivacao']]);
        $this->assertSame(['identificacao.cpf', 'equipes.texto'], array_map(static fn(array $f) => "{$f['cartao']}.{$f['campo']}", $s['faltas']));
        $this->pedirParaSer($this->ana, ['contato' => null, 'formacao' => null]);
        $this->assertSame([[], 'aprovado'], [$this->situacao()['faltas'], $this->situacao()['estado']]);
    }

    /** A regional program (ZZSUB) under ZZEXEMPLO has no privacy notice of its own. Ana's registration serves both, whichever one the page names. */
    public function testOneRegistrationForAProgramAndThoseUnderIt(): void
    {
        $this->con->exec("INSERT INTO programa (programa_id, nome, parent_id) VALUES ('ZZSUB', 'Programa regional de teste', 'ZZEXEMPLO')");
        $this->novaRequisicao();
        $this->pedirParaSer($this->ana);
        $this->assertSame('em_analise', $this->s->voluntariado->situacao($this->ana, 'ZZSUB')['estado']);
        $this->assertSame($this->cadastroDe($this->ana), $this->s->registroCadastro->vale('ZZSUB', $this->ana));
    }

    /**
     * Ana has two records, each with a registration, and HR joins them. The
     * approved one counts, whichever is asked about. Joining changes neither,
     * so separating them gives each its own back.
     */
    public function testJoinedRecords(): void
    {
        $velha = $this->pessoa('Ana Teste');
        $this->s->registroCadastro->criar('ZZEXEMPLO', $velha, \Baja\Voluntario\EstadoCadastro::APROVADO, 'importacao');
        $this->pedirParaSer($this->ana);
        $estados = fn(): array => [$this->cadastroDe($velha)['estado'], $this->cadastroDe($this->ana)['estado']];
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->ana, $velha]);
        $this->assertSame(['aprovado', 'aprovado'], $estados());
        $this->banco->executar('UPDATE pessoa SET unida_a_id = NULL WHERE pessoa_id = ?', [$velha]);
        $this->assertSame(['aprovado', 'em_analise'], $estados());
    }

    /** Approved, with a phone and an education she confirmed, and one past event. */
    private function pessoaImportada(): void
    {
        $this->s->pessoas->completar($this->ana, ['telefone' => '11911111111']);
        $this->s->ficha->registrarFormacao($this->ana, 'graduacao', null, 'Universidade Exemplo', 2090, true);
        $this->banco->executar('UPDATE pessoa_formacao SET confirmada_em = ? WHERE pessoa_id = ?', [self::ABERTA, $this->ana]);
        $atividade = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'projeto'");
        $this->s->historico->registrar($this->ana, ['atividade_catalogo_id' => $atividade, 'certeza' => 'alocado', 'evento_texto' => 'Nacional', 'ano' => 2098], null);
        $this->s->registroCadastro->completarImportados('ZZEXEMPLO', [$this->ana], null);
    }
}
