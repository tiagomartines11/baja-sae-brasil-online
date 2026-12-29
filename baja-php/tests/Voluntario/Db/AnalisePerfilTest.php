<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Util\Entrega;
use Baja\Validacao\Telefone;
use PHPUnit\Framework\Attributes\Group;

/**
 * What HR sees of the new profile (BAJAAPP-135).
 *
 * WHY IT MATTERS
 *
 * People now change their own data at any time, without asking HR. Most
 * changes need nobody. A few do: a phone that cannot work a week before the
 * event, a name that changed after we saw the document, "this is wrong" about
 * something we recorded. HR must find those without opening hundreds of
 * pages, so each one is a filter of the list.
 */
#[Group('voluntarios')]
final class AnalisePerfilTest extends InscricaoDbTestCase
{
    private User $rh;
    private int $ana;
    private int $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->usuarioCom('rh', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        [$this->ana, $this->bruno] = [$this->pronta('Ana Teste'), $this->pronta('Bruno Teste')];
    }

    /** @return string[] the names the filter leaves */
    private function quem(array $filtros): array
    {
        return array_column($this->s->analiseCadastros->listar('ZZEXEMPLO', $filtros, $this->rh)->itens, 'nome');
    }

    private function ficha(int $pessoaId): array
    {
        return $this->s->analiseCadastros->ler($this->s->analiseCadastros->cadastrosDe([$pessoaId], 'ZZEXEMPLO', $this->rh)[$pessoaId], $this->rh);
    }

    /** What is missing and what is wrong are on the page of the person, and not among their data only. */
    public function testWhatIsMissingAndWhatIsWrong(): void
    {
        $this->assertSame([[], [], null], [$this->ficha($this->ana)['faltas'], $this->ficha($this->ana)['corrigir'], $this->ficha($this->ana)['nome_mudou']]);

        $this->banco->executar("UPDATE pessoa SET telefone = '1191111', camiseta = 'enorme' WHERE pessoa_id = ?", [$this->ana]);
        $this->banco->executar('DELETE FROM pessoa_formacao WHERE pessoa_id = ?', [$this->ana]);
        $this->banco->executar("UPDATE voluntario_cadastro SET motivacao = 'Quero aprender.' WHERE pessoa_id = ?", [$this->ana]);

        $ficha = $this->ficha($this->ana);
        $this->assertSame(['telefone' => 'corrigir', 'formacoes' => 'falta'], array_column($ficha['faltas'], 'motivo', 'campo'));
        $this->assertSame(['contato.telefone', 'formacao.formacoes', 'preferencias.camiseta'], array_keys($ficha['corrigir']), 'The shirt is not required, and it is wrong all the same.');
        $this->assertSame('Quero aprender.', $ficha['motivacao']);
    }

    /** A phone with a digit missing, no phone, or an address that our last message could not reach. */
    public function testContactsThatDoNotWork(): void
    {
        $this->assertSame([], $this->quem(['contato' => 'telefone_errado']));
        $this->banco->executar("UPDATE pessoa SET telefone = '(11) 9111-1111' WHERE pessoa_id = ?", [$this->ana]);
        $this->assertSame(['Ana Teste'], $this->quem(['contato' => 'telefone_errado']));
        $this->banco->executar('UPDATE pessoa SET telefone = NULL WHERE pessoa_id = ?', [$this->ana]);
        $this->assertSame(['Ana Teste'], $this->quem(['contato' => 'telefone_errado']));

        $this->assertSame([], $this->quem(['contato' => 'email_errado']));
        $this->carteiro->respostas = [Entrega::ENDERECO_RECUSADO];
        $this->inscreverPelaPagina($this->bruno);
        $this->enviarFila();
        $this->assertSame(['Bruno Teste'], $this->quem(['contato' => 'email_errado']));

        $this->s->analiseCadastros->pedirInformacao($this->ficha($this->bruno)['cadastro_id'], 'Tudo certo?', $this->rh);
        $this->enviarFila();
        $this->assertSame([], $this->quem(['contato' => 'email_errado']), 'The next one arrived: the address works.');
        // He mistypes a second address, which nobody can reach. The one we write to still works.
        $this->s->emailsPessoa->pedir($this->bruno, 'ZZEXEMPLO', 'brumo@exemplo.invalid');
        $this->carteiro->respostas = [Entrega::ENDERECO_RECUSADO];
        $this->enviarFila();
        $this->assertSame([], $this->quem(['contato' => 'email_errado']));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->quem(['contato' => 'outro']));
    }

    /**
     * The list finds wrong phones inside MySQL, and the page checks one with
     * PHP. Two ways to write one rule drift apart, so every example we have
     * goes through both.
     */
    public function testMysqlAndPhpAgreeAboutPhones(): void
    {
        $casos = json_decode((string) @file_get_contents(dirname(__DIR__, 4) . '/docs/validation-cases.json'), true)
            ?? (getenv('CI') !== false ? $this->fail('docs/validation-cases.json is missing.') : $this->markTestSkipped('docs/validation-cases.json is not in this container.'));
        $telefones = array_column(array_filter($casos, static fn(array $c) => $c['campo'] === 'telefone'), 'entrada');
        $this->assertGreaterThan(20, count($telefones));
        foreach ([...$telefones, '55 91234-5678', '+55 91234-5678', '011 91234-5678', '5511912345678', '+1 202 555 0100', '11 91234-5678 casa'] as $telefone) {
            $sql = (bool) $this->banco->valor('SELECT ' . Telefone::certoSql('t.n') . ' FROM (SELECT ? COLLATE utf8mb4_unicode_ci AS n) t', [$telefone]);
            $this->assertSame(Telefone::validar($telefone)->erro === null, $sql, "\"$telefone\"");
        }
    }

    /** Ana's name changed after somebody saw her document. HR sees before and after, and says whether the check still holds. */
    public function testANameThatChanged(): void
    {
        foreach ([$this->ana => '111222333', $this->bruno => '444555666'] as $pessoa => $digitos) {
            $this->salvarCartao($pessoa, 'identificacao', ['cpf' => self::cpf((string) $digitos)]);
            $this->s->cpf->conferirIdentidade($pessoa, 'presencial', $this->rh->getUserId());
        }
        $this->salvarCartao($this->ana, 'identificacao', ['nome' => 'Ana Silva']);
        $this->salvarCartao($this->bruno, 'identificacao', ['nome' => 'Bruno Silva']);
        $this->assertSame(['Ana Silva', 'Bruno Silva'], $this->quem(['nome' => 'mudou']));
        $this->assertSame(['antes' => 'Ana Teste', 'depois' => 'Ana Silva', 'quando' => self::ABERTA], $this->ficha($this->ana)['nome_mudou']);

        $deOutro = $this->usuarioCom('de-outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->analiseCadastros->conferirNome($this->ana, true, $deOutro));
        $this->s->analiseCadastros->conferirNome($this->ana, true, $this->rh);
        $this->s->analiseCadastros->conferirNome($this->bruno, false, $this->rh);

        $this->assertSame([], $this->quem(['nome' => 'mudou']));
        $this->assertSame([true, false], [$this->s->cpf->identidadeConferida($this->ana), $this->s->cpf->identidadeConferida($this->bruno)]);
        $this->recusa(Recusado::ESTADO, fn() => $this->s->analiseCadastros->conferirNome($this->ana, false, $this->rh));
        $this->assertTrue($this->s->cpf->identidadeConferida($this->ana), 'Refused, so nothing changed.');
    }

    /** "This is wrong" reaches HR: a filter, the words, and the number to answer with. */
    public function testWhatPeopleSayIsWrong(): void
    {
        $atividade = $this->s->cadastros->idDoCodigo('atividade_catalogo', 'ZZEXEMPLO', 'projeto');
        $fato = $this->s->historico->registrar($this->ana, ['atividade_catalogo_id' => $atividade, 'certeza' => 'alocado', 'evento_texto' => 'Nacional', 'ano' => 2098], null);
        $this->s->historicoProprio->adicionar($this->ana, 'ZZEXEMPLO', ['evento_texto' => 'Regional', 'ano' => 2097, 'atividade' => $atividade]);
        $this->s->historicoProprio->apontarErro($this->ana, $fato, 'Não fui.');

        $this->assertSame(['Ana Teste'], $this->quem(['historico' => 'apontado']));
        [$nosso, $dela] = $this->ficha($this->ana)['historico'];
        $this->assertSame([false, 'Não fui.', true, null], [$nosso['da_pessoa'], $nosso['apontamento']['texto'], $dela['da_pessoa'], $dela['apontamento']]);

        $this->s->historico->anular($fato, 'Não foi.', $this->rh->getUserId());
        $this->s->historicoProprio->responder($nosso['apontamento']['apontamento_id'], true, $this->rh);
        $this->assertSame([], $this->quem(['historico' => 'apontado']));
    }

    /** Bruno signed up as a student and graduated since. He stays, and HR sees him in one filter. Whoever HR let in on purpose is not there. */
    public function testWhoIsNoLongerInTheAudience(): void
    {
        $naoFormados = $this->outraCampanha('exemplo-n', 'nao_formados');
        $this->salvarCartao($this->bruno, 'formacao', self::naGraduacao()['formacao']);
        $this->inscreverPelaPagina($this->bruno, $naoFormados);
        $this->s->campanhas->abrirExcecao($naoFormados, $this->ana, 'Combinado.', $this->rh);
        $this->inscreverPelaPagina($this->ana, $naoFormados);
        $fora = fn() => array_column($this->s->analiseInscricoes->listar($naoFormados, ['fora_do_publico' => 'sim'], $this->rh)->itens, 'nome');
        $this->assertSame([], $fora());

        $this->salvarCartao($this->bruno, 'formacao', self::cartoes()['formacao']);

        $this->assertSame(['Bruno Teste'], $fora());
        $this->assertSame([false, true], array_column($this->s->analiseInscricoes->listar($naoFormados, [], $this->rh)->itens, 'fora_do_publico'));
        $this->assertSame(1, $this->s->analiseInscricoes->resumo($naoFormados, $this->rh)['fora_do_publico']);
        $this->assertSame(['nao_formados', 'todos', 'todos'], array_column($this->s->analiseInscricoes->campanhas('ZZEXEMPLO', $this->rh), 'publico'), 'The newest first.');
        $this->banco->executar('DELETE FROM pessoa_formacao WHERE pessoa_id = ?', [$this->bruno]);
        $this->assertSame([], $fora(), 'When we do not know, we do not accuse.');
    }
}
