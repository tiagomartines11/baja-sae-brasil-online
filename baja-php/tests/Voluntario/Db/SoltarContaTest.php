<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Cli\SoltarContaComando;
use Baja\Voluntario\SigilosasGuardadas;
use PHPUnit\Framework\Attributes\Group;

/**
 * The wrong forum account is on somebody's record: scripts/pessoa-soltar-conta.php
 * (BAJAAPP-162).
 *
 * THE STORY OF EACH TEST
 *
 * Ana's address in the old spreadsheet was typed wrong, and is Caio's. The link
 * reached him, he opened it, and his forum account (number CAIO) is now on ANA'S
 * record. As "Ana", he leads the Final, and is a judge of the suspension prova.
 * He also wrote a diet. He judges another prova too, which somebody gave him for
 * another reason.
 *
 * A platform administrator takes his account off Ana's record. What he got as Ana
 * ends, what is his own stays, and he does not come back to that record.
 */
#[Group('voluntarios')]
final class SoltarContaTest extends AlocacaoDbTestCase
{
    use ForumInventado;

    private const CAIO = 987654;

    private User $admin;
    private int $ana;
    private int $candidatura;
    private string $saida = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->usuarioCom('admin', 'platform_admin', ScopeNode::platform());
        $this->banco->executar("UPDATE evento SET data_fim = '2099-03-21' WHERE evento_id = '96ZX'");
        $this->banco->executar("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96ZX', 'SUS', 'Suspensão e tração', '{}'), ('96ZX', 'OUT', 'Outra', '{}')");
        $this->banco->executar("UPDATE voluntario_atividade SET prova_id = 'SUS' WHERE atividade_id = ?", [$this->local('projeto-suspensao')]);
        ['Ana' => $this->candidatura] = $this->comLugar(['Ana' => null]);
        $this->ana = $this->pessoaDe($this->candidatura);

        // Before Caio, the record had Ana's own address and no account.
        $this->banco->executar('UPDATE pessoa SET forum_user_id = NULL WHERE pessoa_id = ?', [$this->ana]);
        $this->banco->executar('DELETE FROM pessoa_conta_mudanca WHERE pessoa_id = ?', [$this->ana]);
        $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ?', [$this->ana]);
        $this->s->pessoas->adicionarEmail($this->ana, 'ana@exemplo.invalid');
        $this->s->contas->pedirLink('ana@exemplo.invalid', 'ZZEXEMPLO');
        $this->enviarFila();
        $this->forum[self::CAIO] = 'zzrbac_caio';
        $this->s->contas->usarLink($this->carteiro->segredo(), self::conta(self::CAIO, 'zzrbac_caio', email: 'caio@exemplo.invalid'), 'ZZEXEMPLO');
        $this->esvaziarFila();
    }

    /** He leads the Final, judges the suspension as somebody with a place there, and wrote what he eats. */
    private function usar(): void
    {
        $this->s->lideres->nomear($this->local('final'), $this->ana, $this->rh);
        $this->giveDirectly((int) $this->login('zzrbac_caio')->getUserId(), 'judge', ScopeNode::prova('96ZX', 'OUT'));
        $this->s->papeisAlocacao->definir($this->local('projeto-suspensao'), 'judge', $this->rh);
        $this->por($this->candidatura, $this->linha('projeto-suspensao', self::QUA));
        $this->s->papeisAlocacao->dar($this->candidatura, $this->local('projeto-suspensao'), $this->admin);
        $this->s->retencao->definir(SigilosasGuardadas::RETENCAO, 365, null);
        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $this->candidatura, $this->s->itens->formulario($item, $this->candidatura)['versao_id'], ['restricao' => ['valor' => ['gluten'], 'consentimento' => true]], true);
    }

    /** Runs the command as an administrator would: who and why are typed when it asks. */
    private function rodar(string ...$opcoes): int
    {
        $this->saida = '';
        $digitado = [(string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$this->ana]), 'Não é a conta dela'];
        $comando = new SoltarContaComando($this->s, function (string $t): void { $this->saida .= $t; }, static function () use (&$digitado): string { return array_shift($digitado) . "\n"; });
        return $comando->rodar($opcoes);
    }

    /** @return bool[] may Caio's login: write the demand of the Final, enter scores of the suspension, enter scores of the other prova */
    private function pode(): array
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $caio = $this->login('zzrbac_caio');
        return [
            Authorization::can($caio, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($this->local('final'))),
            Authorization::can($caio, Permission::PROVA_ENTER_SCORES, ScopeNode::prova('96ZX', 'SUS')),
            Authorization::can($caio, Permission::PROVA_ENTER_SCORES, ScopeNode::prova('96ZX', 'OUT')),
        ];
    }

    private function sensiveis(): int
    {
        return $this->quantas('voluntario_resposta_sigilosa') + $this->quantas('voluntario_sigilosa_guardada');
    }

    /** Everything at once, and only with --gravar. What is printed has no name and no address. */
    public function testTheCommand(): void
    {
        $this->usar();
        $this->assertSame([true, true, true], $this->pode());
        $this->assertGreaterThan(1, $this->sensiveis());

        $this->assertSame(Comando::OK, $this->rodar('--autor=zzrbac_admin'));
        $this->assertStringContainsString('SIMULAÇÃO', $this->saida);
        $this->assertSame([[true, true, true], self::CAIO], [$this->pode(), $this->s->pessoas->contaForum($this->ana)], 'a simulation changes nothing');
        $this->assertGreaterThan(1, $this->sensiveis());

        $this->assertSame(Comando::OK, $this->rodar('--autor=zzrbac_admin', '--gravar'));
        $this->assertStringContainsString('GRAVADO', $this->saida);
        $this->assertStringContainsString((string) self::CAIO, $this->saida);
        $this->assertSame([false, false, true], $this->pode(), 'the role from somewhere else is his own');
        $this->assertSame([null, null], array_values($this->banco->linha('SELECT forum_user_id, user_id FROM pessoa WHERE pessoa_id = ?', [$this->ana])));
        $this->assertSame(0, $this->sensiveis());
        // The two roles that ended are on the list; the other one is not.
        $this->assertSame(2, substr_count($this->saida, 'do login zzrbac_caio'));
        foreach (['Ana', 'exemplo.invalid', 'Não é a conta'] as $pessoal) {
            $this->assertStringNotContainsString($pessoal, $this->saida);
        }
    }

    /** His address leaves with him, and Ana's is again the one we write to. Whoever answers for it did not prove it. */
    public function testTheAddresses(): void
    {
        $this->assertSame('caio@exemplo.invalid', $this->s->pessoas->emailPrincipal($this->ana)['email']);
        $this->rodar('--autor=zzrbac_admin', '--gravar');
        $this->assertSame([['ana@exemplo.invalid', 1, null]], array_map(static fn(array $l) => [$l['email'], (int) $l['principal'], $l['confirmado_em']], $this->banco->linhas('SELECT email, principal, confirmado_em FROM pessoa_email WHERE pessoa_id = ?', [$this->ana])));
    }

    /**
     * Caio signs in again: with the same address as the record, and with a new
     * link to it. Neither lets him in, and the page shows him nothing. Ana's own
     * account comes in with the next link.
     */
    public function testItDoesNotComeBack(): void
    {
        $this->rodar('--autor=zzrbac_admin', '--gravar');
        $caio = self::conta(self::CAIO, 'zzrbac_caio', email: 'ana@exemplo.invalid');
        $this->assertNull($this->s->contas->entrar($caio, 'ZZEXEMPLO'));

        $this->clock->moveTo('2099-03-02 10:00:00');
        $this->s->contas->pedirLink('ana@exemplo.invalid', 'ZZEXEMPLO');
        $this->enviarFila();
        $segredo = $this->carteiro->segredo();
        $this->assertNull($this->s->contas->lerLink($segredo, $caio));
        $this->recusa(Recusado::LINK_INVALIDO, fn() => $this->s->contas->usarLink($segredo, $caio, 'ZZEXEMPLO'));

        $this->assertSame($this->ana, $this->s->contas->usarLink($segredo, self::conta(987655, 'zzrbac_ana', email: 'nova@exemplo.invalid'), 'ZZEXEMPLO'));
    }

    /** HR of the volunteers does not do this, and a record without an account has nothing to take off. No reason, nothing done. */
    public function testWhoMay(): void
    {
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->soltarConta->soltar($this->ana, 'Motivo', $this->rh));
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->soltarConta->soltar($this->ana, ' ', $this->admin));
        $this->assertSame(self::CAIO, $this->s->pessoas->contaForum($this->ana));
        $this->s->soltarConta->soltar($this->ana, 'Motivo', $this->admin);
        $this->recusa(Recusado::NAO_EXISTE, fn() => $this->s->soltarConta->soltar($this->ana, 'Motivo', $this->admin));
    }

    /** From before the row of a leader kept which role it gave: found by the account's number, whatever the login is called. */
    public function testALeaderFromBefore(): void
    {
        $this->usar();
        $this->banco->executar('UPDATE voluntario_atividade_lider SET grant_id = NULL');
        $this->banco->executar('UPDATE pessoa SET user_id = NULL WHERE pessoa_id = ?', [$this->ana]);
        $this->rodar('--autor=zzrbac_admin', '--gravar');
        $this->assertSame([false, false, true], $this->pode());
    }
}
