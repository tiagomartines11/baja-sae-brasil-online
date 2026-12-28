<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\ContaForum;
use Baja\Pessoa\ContasForum;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Expiry\GrantExpiry;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Servicos;
use PHPUnit\Framework\Attributes\Group;

/**
 * Appointing who leads an activity (BAJAAPP-119).
 *
 * Leading takes two things: being on the activity's list, and the role
 * "activity_leader" on it, which a login of the judge area holds. A volunteer
 * has no login. It is made here, and only here, from the forum account they
 * connected.
 *
 * THE FORUM is a made-up one, with the account of each person made by the
 * tests. No test asks the real one.
 */
#[Group('voluntarios')]
final class LideresTest extends SelecaoDbTestCase
{
    /** @var array<int, string> the made-up forum: account number => username */
    private array $forum = [];

    protected function novaRequisicao(): void
    {
        parent::novaRequisicao();
        $this->s = new Servicos($this->banco, $this->clock, new class($this->forum) implements ContasForum {
            public function __construct(private array &$contas)
            {
            }

            public function buscar(int $forumUserId): ?ContaForum
            {
                return isset($this->contas[$forumUserId]) ? new ContaForum($forumUserId, $this->contas[$forumUserId], "conta$forumUserId@exemplo.invalid", true, '2099-01-02') : null;
            }
        });
    }

    /** Somebody with a forum account called $usuario, whose name starts with "zzrbac_" so that the tests' cleaning finds the login. */
    private function comConta(string $nome, string $usuario): int
    {
        $pessoa = $this->novata($nome);
        $this->forum[$this->s->pessoas->contaForum($pessoa)] = $usuario;
        $this->doPrograma($pessoa);
        return $pessoa;
    }

    /** HR only reaches people their program knows. A rank in it is enough. */
    private function doPrograma(int $pessoa): void
    {
        $this->s->ficha->darCargo($pessoa, $this->cargo('juiz'), '2099-01-01', 'Teste', null);
    }

    private function login(string $usuario): ?User
    {
        return UserQuery::create()->findOneByUsername($usuario);
    }

    private function pode(User $quem, string $atividade): bool
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        return Authorization::can($quem, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($this->local($atividade)));
    }

    /** Leo signed up and never had a login. Appointed to Projeto, he gets one, which opens Projeto and what is below it, and nothing else. */
    public function testAppointingMakesTheLogin(): void
    {
        $leo = $this->comConta('Leo Teste', 'zzrbac_leo');
        $this->assertNull($this->login('zzrbac_leo'));

        $this->assertTrue($this->s->lideres->nomear($this->local('projeto'), $leo, $this->rh));

        $login = $this->login('zzrbac_leo');
        $this->assertSame((int) $login->getUserId(), (int) $this->banco->valor('SELECT user_id FROM pessoa WHERE pessoa_id = ?', [$leo]));
        $this->assertSame([true, true, false, false], array_map(fn(string $a) => $this->pode($login, $a), ['projeto', 'projeto-suspensao', 'final', 'seguranca']));
        $this->assertFalse(Authorization::can($login, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa('ZZEXEMPLO')));
        $this->assertSame([$this->local('projeto') => [['pessoa_id' => $leo, 'nome' => 'Leo Teste', 'tem_acesso' => true, 'motivo' => null]]], $this->s->lideres->daRodada($this->rodada, $this->gerente));
    }

    /** Appointing twice is appointing once. */
    public function testTwice(): void
    {
        $leo = $this->comConta('Leo Teste', 'zzrbac_leo');
        $this->assertTrue($this->s->lideres->nomear($this->local('projeto'), $leo, $this->rh));
        $this->assertTrue($this->s->lideres->nomear($this->local('projeto'), $leo, $this->rh));
        $this->assertSame([1, 1], [$this->quantas('voluntario_atividade_lider'), $this->quantas('user_role', "scope_type = 'atividade'")]);
    }

    /** Taking the lead away takes the access too. The login stays, for next time. */
    public function testTakingItAway(): void
    {
        $leo = $this->comConta('Leo Teste', 'zzrbac_leo');
        $this->s->lideres->nomear($this->local('projeto'), $leo, $this->rh);
        $this->s->lideres->nomear($this->local('final'), $leo, $this->rh);
        $this->s->lideres->tirar($this->local('projeto'), $leo, $this->rh);
        $login = $this->login('zzrbac_leo');
        $this->assertSame([false, true], [$this->pode($login, 'projeto'), $this->pode($login, 'final')]);
        $this->assertSame([$this->local('final')], array_keys($this->s->lideres->daRodada($this->rodada, $this->rh)));
    }

    /** The table of leaders only has who is one now. The record of every change has both days, with who did it; appointing somebody twice is one of them. */
    public function testTheRecordHasBoth(): void
    {
        $leo = $this->comConta('Leo Teste', 'zzrbac_leo');
        $this->s->lideres->nomear($this->local('projeto'), $leo, $this->rh);
        $this->s->lideres->nomear($this->local('projeto'), $leo, $this->rh);
        $this->s->lideres->tirar($this->local('projeto'), $leo, $this->rh);
        $this->s->lideres->tirar($this->local('projeto'), $leo, $this->rh);
        $linhas = $this->banco->linhas("SELECT acao, pessoa_id, autor_id FROM voluntario_registro WHERE acao LIKE 'lider.%' ORDER BY registro_id");
        $this->assertSame(['lider.criar', 'lider.apagar'], array_column($linhas, 'acao'));
        $this->assertEquals([[$leo, $this->rh->getUserId()]], array_values(array_unique(array_map(static fn(array $l) => [$l['pessoa_id'], $l['autor_id']], $linhas), SORT_REGULAR)));
    }

    /** Eva came from a spreadsheet and never connected an account. She is on the list, HR sees that she has no access, and nobody guesses a login for her. */
    public function testWithoutAForumAccount(): void
    {
        $eva = $this->pessoa('Eva Teste');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lideres->nomear($this->local('final'), $eva, $this->rh), 'nobody this program knows');
        $this->doPrograma($eva);
        $antes = $this->quantas('user');
        $this->assertFalse($this->s->lideres->nomear($this->local('final'), $eva, $this->rh));
        $this->assertSame([['pessoa_id' => $eva, 'nome' => 'Eva Teste', 'tem_acesso' => false, 'motivo' => 'sem_conta']], $this->s->lideres->daRodada($this->rodada, $this->rh)[$this->local('final')]);
        $this->assertSame($antes, $this->quantas('user'));
    }

    /**
     * WHY A LEADER HAS NO ACCESS, because HR does something different in each
     * case. Eva is appointed before connecting an account (sem_conta). She
     * connects one, which by itself gives no role (sem_papel). HR appoints her
     * again, and she has access. Somebody takes the role away on the users'
     * page (tirado). Appointed once more, it lasts until the round is over
     * (terminou).
     */
    public function testWhyThereIsNoAccess(): void
    {
        $eva = $this->pessoa('Eva Teste');
        $this->doPrograma($eva);
        $final = $this->local('final');
        $ver = function () use ($final): array {
            [$l] = $this->s->lideres->daRodada($this->rodada, $this->rh)[$final];
            return [$l['tem_acesso'], $l['motivo']];
        };
        $this->assertFalse($this->s->lideres->nomear($final, $eva, $this->rh));
        $this->assertSame([false, 'sem_conta'], $ver());

        $this->forum[987654] = 'zzrbac_eva';
        $this->banco->executar('UPDATE pessoa SET forum_user_id = 987654 WHERE pessoa_id = ?', [$eva]);
        $this->assertSame([false, 'sem_papel'], $ver());

        $this->assertTrue($this->s->lideres->nomear($final, $eva, $this->rh));
        $this->assertSame([true, null], $ver());

        $this->banco->executar("UPDATE user_role SET revoked_at = ? WHERE scope_type = 'atividade' AND scope_id = ?", [self::ABERTA, (string) $final]);
        $this->assertSame([false, 'tirado'], $ver());

        $this->assertTrue($this->s->lideres->nomear($final, $eva, $this->rh));
        $this->assertSame([true, null], $ver(), 'the old one, taken away, does not matter');
        $this->clock->moveTo('2099-06-01 10:00:00');
        $this->assertSame([false, 'terminou'], $ver());
    }

    /** The username already has a login, from judging before. It is the same account, so that one is used. If it belongs to another person's record, nothing happens. */
    public function testALoginThatExists(): void
    {
        $id = $this->user('leo');
        $leo = $this->comConta('Leo Teste', 'zzrbac_leo');
        $this->assertTrue($this->s->lideres->nomear($this->local('final'), $leo, $this->rh));
        $this->assertSame($id, (int) $this->banco->valor('SELECT user_id FROM pessoa WHERE pessoa_id = ?', [$leo]));

        $outra = $this->comConta('Bia Teste', 'zzrbac_leo');
        $this->recusa(Recusado::CONTA_EM_USO, fn() => $this->s->lideres->nomear($this->local('projeto'), $outra, $this->rh));
        $this->assertSame(1, $this->quantas('voluntario_atividade_lider'));
    }

    /** The access ends by itself with the last day of the round, or as many days later as the server is set to give after an event. */
    public function testItEndsWithTheRound(): void
    {
        $this->s->lideres->nomear($this->local('projeto'), $this->comConta('Leo Teste', 'zzrbac_leo'), $this->rh);
        $login = $this->login('zzrbac_leo');
        $this->clock->moveTo('2099-03-21 20:00:00');
        $this->assertTrue($this->pode($login, 'projeto'));
        $this->assertSame(GrantExpiry::endAfterEvent(new \DateTimeImmutable(self::SAB), GrantExpiry::configuredDays())->format('Y-m-d H:i:s'), $this->banco->valor("SELECT valid_until FROM user_role WHERE scope_type = 'atividade'"));
        $this->clock->moveTo('2100-03-21 20:00:00');
        $this->assertFalse($this->pode($login, 'projeto'));
        $this->assertFalse($this->s->lideres->daRodada($this->rodada, $this->rh)[$this->local('projeto')][0]['tem_acesso']);
    }

    /** Only "RH de voluntários" appoints. Who manages, and who leads, does not, not even below their own activity. */
    public function testWhoMayAppoint(): void
    {
        $leo = $this->comConta('Leo Teste', 'zzrbac_leo');
        $lider = $this->usuarioCom('lider', 'activity_leader', ScopeNode::atividade($this->local('projeto')));
        $outro = $this->usuarioCom('outro', 'volunteer_hr', ScopeNode::programa('AERO'));
        foreach ([$this->gerente, $lider, $outro] as $usuario) {
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lideres->nomear($this->local('projeto-suspensao'), $leo, $usuario));
            $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lideres->tirar($this->local('projeto'), $leo, $usuario));
        }
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lideres->daRodada($this->rodada, $lider));
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->lideres->nomear(999999999, $leo, $this->rh));
        $this->assertSame([0, null], [$this->quantas('voluntario_atividade_lider'), $this->login('zzrbac_leo')]);
    }
}
