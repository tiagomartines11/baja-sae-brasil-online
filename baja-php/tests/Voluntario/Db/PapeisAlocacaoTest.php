<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use PHPUnit\Framework\Attributes\Group;

/**
 * The roles of the judge area that come with an activity (BAJAAPP-119).
 *
 * WHO GIVES THEM
 *
 *     Ana is allocated to Suspensão, which is judged in the prova "SUS".
 *     To enter its scores she needs the role "Juiz" there.
 *
 *     HR of volunteers    says that Suspensão needs "Juiz". Cannot give it
 *     $gestor             manages the event too, so sees "give Ana Juiz on SUS"
 *                         and presses the button
 *
 * The role ends with the event, on 21 March. When Ana is moved away before
 * that, the list says "take it away", and again somebody presses a button.
 */
#[Group('voluntarios')]
final class PapeisAlocacaoTest extends AlocacaoDbTestCase
{
    use ForumInventado;

    private User $gestor;
    private int $ana;
    private int $linha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->banco->executar("UPDATE evento SET data_fim = '2099-03-21' WHERE evento_id = '96ZX'");
        $this->banco->executar("INSERT INTO prova (evento_id, prova_id, nome, params) VALUES ('96ZX', 'SUS', 'Suspensão e tração', '{}')");
        $this->giveDirectly($this->user('gestor'), 'event_manager', ScopeNode::evento('96ZX'));
        $this->gestor = $this->usuarioCom('gestor', 'volunteer_manager', ScopeNode::programa('ZZEXEMPLO'));
        $this->banco->executar("UPDATE voluntario_atividade SET prova_id = 'SUS' WHERE atividade_id = ?", [$this->local('projeto-suspensao')]);
        ['Ana' => $this->ana] = $this->comLugar(['Ana' => null]);
        $this->forum[$this->s->pessoas->contaForum($this->pessoaDe($this->ana))] = 'zzrbac_ana';
        $this->s->papeisAlocacao->definir($this->local('projeto-suspensao'), 'judge', $this->rh);
        $this->por($this->ana, $this->linha = $this->linha('projeto-suspensao', self::QUA));
    }

    private function daAnotas(): bool
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        return Authorization::can($this->login('zzrbac_ana'), Permission::PROVA_ENTER_SCORES, ScopeNode::prova('96ZX', 'SUS'));
    }

    /** From the list to the role: Ana gets a login, can enter the scores of SUS, and cannot any more once the event is over. */
    public function testGivingTheRole(): void
    {
        $pendentes = $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor);
        $this->assertSame([[
            'candidatura_id' => $this->ana, 'nome' => 'Ana Teste', 'atividade_id' => $this->local('projeto-suspensao'), 'atividade' => 'Suspensão', 'papel' => 'Juiz', 'onde' => 'Suspensão e tração',
            'ate' => '2099-03-21 23:59:59', 'confirmada' => false, 'impede' => null,
        ]], $pendentes['dar']);
        $this->assertNull($this->login('zzrbac_ana'));

        $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->gestor);
        $this->assertTrue($this->daAnotas());
        $this->assertSame(['dar' => [], 'tirar' => []], $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor));
        $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->gestor); // The button twice.
        $this->assertSame(1, $this->quantas('voluntario_papel_dado'));

        $this->clock->moveTo(self::SAB . ' 23:59:00');
        $this->assertTrue($this->daAnotas());
        $this->clock->moveTo('2099-03-22 00:00:00');
        $this->assertFalse($this->daAnotas());
    }

    /** HR sees the list, and cannot give a role that lets somebody change results. Nothing is made for Ana, not even the login. */
    public function testHrCannotGiveIt(): void
    {
        [$linha] = $this->s->papeisAlocacao->pendentes($this->rodada, $this->rh)['dar'];
        $this->assertSame('Você não pode dar este acesso aqui. Peça a quem administra o evento.', $linha['impede']);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->rh));
        // Who manages the event and not the volunteers does not see who the volunteers are.
        $soEvento = $this->usuarioCom('so-evento', 'event_manager', ScopeNode::evento('96ZX'));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->papeisAlocacao->pendentes($this->rodada, $soEvento));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $soEvento));
        $this->assertNull($this->login('zzrbac_ana'));
    }

    /** Ana is moved to Final. Her role is on the list to be taken away, and stops working when somebody does. */
    public function testTakingItAway(): void
    {
        $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->gestor);
        $grant = (int) $this->banco->valor('SELECT grant_id FROM voluntario_papel_dado');
        $this->recusa(Recusado::ESTADO, fn() => $this->s->papeisAlocacao->tirar($grant, $this->gestor), 'she still needs it');

        $this->s->alocacoes->mover($this->ana, $this->linha, Lugar::linha($this->linha('final', self::QUI)), new Mudanca($this->rh));
        $this->assertTrue($this->daAnotas(), 'nothing is taken away by itself');
        [$linha] = $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['tirar'];
        $this->assertSame([$grant, 'Ana Teste', 'Juiz', 'Suspensão e tração', true], [$linha['grant_id'], $linha['nome'], $linha['papel'], $linha['onde'], $linha['pode']]);
        $this->assertFalse($this->s->papeisAlocacao->pendentes($this->rodada, $this->rh)['tirar'][0]['pode']);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->papeisAlocacao->tirar($grant, $this->rh));

        $this->s->papeisAlocacao->tirar($grant, $this->gestor);
        $this->assertFalse($this->daAnotas());
        $this->assertSame(['dar' => [], 'tirar' => []], $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor));
        $this->recusa(Recusado::ESTADO, fn() => $this->s->papeisAlocacao->tirar($grant, $this->gestor));
    }

    /** Leaving the event puts the role on the list too. */
    public function testSomebodyWhoLeaves(): void
    {
        $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->gestor);
        $this->s->inscricoes->desistir($this->ana, $this->pessoaDe($this->ana));
        $this->assertCount(1, $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['tirar']);
    }

    /** Ana was already "Juiz" of SUS, given on the users' page. There is nothing to give, and that role is never on the list to take away. */
    public function testARoleFromSomewhereElse(): void
    {
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE pessoa_id = ?', [$this->user('ana'), $this->pessoaDe($this->ana)]);
        $this->giveDirectly($this->user('ana'), 'judge', ScopeNode::prova('96ZX', 'SUS'));
        $this->assertSame([], $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['dar']);
        $this->s->alocacoes->tirar($this->ana, $this->linha, Lugar::nenhum(), new Mudanca($this->rh));
        $this->assertSame([], $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['tirar']);
    }

    /** What has to be there first: a forum account, and the last day of the event, because the role ends with it. */
    public function testWhatIsMissing(): void
    {
        $dar = fn() => $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->gestor);
        $impede = fn() => $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['dar'][0]['impede'];
        $this->banco->executar("UPDATE evento SET data_fim = NULL WHERE evento_id = '96ZX'");
        $this->assertStringContainsString('não tem a data em que termina', $impede());
        $this->recusa(Recusado::ESTADO, $dar);
        $this->banco->executar("UPDATE evento SET data_fim = '2099-01-09' WHERE evento_id = '96ZX'");
        $this->assertSame('O evento já terminou.', $impede());
        $this->recusa(Recusado::ESTADO, $dar);
        $this->banco->executar("UPDATE evento SET data_fim = '2099-03-21' WHERE evento_id = '96ZX'");
        $this->banco->executar('UPDATE pessoa SET forum_user_id = NULL WHERE pessoa_id = ?', [$this->pessoaDe($this->ana)]);
        $this->assertSame('A pessoa ainda não conectou a conta do fórum.', $impede());
        $this->recusa(Recusado::ESTADO, $dar);
        $this->assertSame([0, null], [$this->quantas('voluntario_papel_dado'), $this->login('zzrbac_ana')]);
    }

    /** Somebody whose own right to give roles ends on 10 March cannot give one that lasts longer. */
    public function testNeverLongerThanWhoGivesIt(): void
    {
        $this->banco->executar("UPDATE user_role SET valid_until = '2099-03-10 12:00:00' WHERE user_id = ? AND scope_type = 'evento'", [$this->gestor->getUserId()]);
        $this->novaRequisicao();
        $this->assertSame('2099-03-10 12:00:00', $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['dar'][0]['ate']);
        $this->s->papeisAlocacao->dar($this->ana, $this->local('projeto-suspensao'), $this->gestor);
        $this->assertSame('2099-03-10 12:00:00', $this->banco->valor('SELECT valid_until FROM user_role JOIN voluntario_papel_dado USING (grant_id)'));
    }

    /** Which roles an activity can ask for depends on where it is judged. Suspensão has a prova. Final has none, so only roles of the whole event fit. */
    public function testWhichRolesAnActivityCanAskFor(): void
    {
        $atividades = array_column($this->s->papeisAlocacao->daRodada($this->rodada, $this->gerente), null, 'nome');
        $this->assertSame(['judge', 'Suspensão e tração'], [$atividades['Suspensão']['papel'], $atividades['Suspensão']['onde']]);
        $codigos = fn(string $nome) => array_column($atividades[$nome]['papeis'], 'codigo');
        $this->assertContains('judge', $codigos('Suspensão'));
        $this->assertNotContains('judge', $codigos('Final'));
        $this->assertContains('timer_operator', $codigos('Final'));
        $this->createRole('zz_sistema', [ScopeType::EVENTO], [Permission::TIMER_OPERATE], isSystem: true); // System roles are given by hand, on the users' page.
        $this->novaRequisicao();
        foreach (['judge', 'platform_admin', 'zz_sistema', 'nao_existe'] as $papel) {
            $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->papeisAlocacao->definir($this->local('final'), $papel, $this->rh));
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->papeisAlocacao->definir($this->local('final'), 'timer_operator', $this->gerente));
        // Next year's round begins as a copy: the role comes along, and waits for the new event and its prova.
        $nova = $this->s->rodadas->salvarRodada($this->campanha, 'zz-nova', ['nome' => 'Nova', 'conclusao' => 'presenca', 'inicio' => '2099-05-01', 'fim' => '2099-05-02'], null);
        $this->s->rodadas->clonarAtividades($this->rodada, $nova, null);
        $suspensao = array_column($this->s->papeisAlocacao->daRodada($nova, $this->rh), null, 'nome')['Suspensão'];
        $this->assertSame(['judge', null, []], [$suspensao['papel'], $suspensao['onde'], $suspensao['papeis']]);
        $this->s->papeisAlocacao->definir($this->local('projeto-suspensao'), null, $this->rh);
        $this->assertSame([], $this->s->papeisAlocacao->pendentes($this->rodada, $this->gestor)['dar']);
    }
}
