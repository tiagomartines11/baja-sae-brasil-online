<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Auth\AccountRefused;
use Baja\Auth\ForumAccount;
use Baja\Auth\UserAccounts;
use Baja\Model\Map\UserTableMap;
use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Support\FakeForum;
use PHPUnit\Framework\Attributes\Group;

/**
 * Roles follow the forum account's number, not its name (docs/rbac.md, "Whose
 * row is it").
 *
 * WHY IT MATTERS. Anybody may register on the forum, and a name is free again
 * when its owner changes it. If a name were enough, whoever took it would
 * receive the roles of the person before them.
 *
 * The people: Ana manages the event 96BR. On the forum she is the account
 * ANA_NUMBER. The others come and go in each test.
 */
#[Group('rbac')]
final class WhoseRowTest extends RbacPageTestCase
{
    private const NEWCOMER = 700009;

    private int $ana;
    private int $anasNumber;
    private FakeForum $forum;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = $this->user('ana');
        $this->anasNumber = 800000 + $this->ana;
        $this->giveDirectly($this->ana, 'event_manager', ScopeNode::evento('96BR'));
        $this->forum = new FakeForum(['zzrbac_ana' => $this->anasNumber]);
        UserAccounts::useForum($this->forum);
        Authorization::useServices($this->rbac);
        UserTableMap::clearInstancePool();
    }

    protected function tearDown(): void
    {
        UserAccounts::useForum(null);
        Authorization::useServices(null);
        parent::tearDown();
    }

    /** What a page of the judge area shows to whoever is logged in to the forum as this account. */
    private function pageFor(int $number, string $name, string $page = 'admin_usuarios.php', array $query = []): string
    {
        return $this->runPage(['page' => $page, 'username' => '', 'event' => '96BR', 'get' => $query, 'post' => [],
            'session' => ['user_id' => $number, 'username' => $name], 'forum' => $this->forum->accounts])['body'];
    }

    private function untie(int $userId): void
    {
        $this->con->prepare('UPDATE user SET forum_user_id = NULL WHERE user_id = ?')->execute([$userId]);
        UserTableMap::clearInstancePool();
    }

    private function row(int $userId): User
    {
        UserTableMap::clearInstancePool();
        return UserQuery::create()->findPk($userId);
    }

    private function refusal(callable $action): string
    {
        $before = $this->con->query('SELECT user_id, username, forum_user_id FROM user ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
        try {
            $action();
        } catch (AccountRefused $refused) {
            $this->assertSame($before, $this->con->query('SELECT user_id, username, forum_user_id FROM user ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC), 'a refusal writes nothing');
            return $refused->getMessage();
        }
        $this->fail('it was not refused');
    }

    // --- Who gets in ------------------------------------------------------------------------

    /**
     * SITUATION: Ana changes her name on the forum. Somebody else registers
     * the name she had.
     * EXPECTED: Ana goes on as before. The other person is somebody with no
     * access here.
     */
    public function testTheRolesStayWithThePersonAndNotWithTheName(): void
    {
        $this->assertStringContainsString('Papéis ativos', $this->pageFor($this->anasNumber, 'zzrbac_ana_maria'));
        $newcomer = $this->pageFor(self::NEWCOMER, 'zzrbac_ana');
        $this->assertStringContainsString('Conta sem acesso', $newcomer);
        $this->assertStringNotContainsString('Papéis ativos', $newcomer);
    }

    /** A row from before the numbers, not tied yet, opens nothing to whoever has its name. */
    public function testARowOfNobodyLetsNobodyIn(): void
    {
        $this->untie($this->ana);
        $this->assertStringContainsString('Conta sem acesso', $this->pageFor($this->anasNumber, 'zzrbac_ana'));
    }

    /** "Nobody is logged in" is 0 for us and 1 for phpBB. A row with such a number must not be everybody's. */
    public function testNoSessionIsNobody(): void
    {
        $this->con->prepare('UPDATE user SET forum_user_id = 1 WHERE user_id = ?')->execute([$this->ana]);
        foreach ([null, 0, 1, -1] as $nobody) {
            $this->assertNull(UserQuery::create()->findOneByForumAccount($nobody));
        }
    }

    /**
     * SITUATION: the results of 96BR are hidden until the awards. Its config
     * lets "zzrbac_ANA" see them, and the site's developers always do. Ana has
     * another name on the forum now, and newcomers took hers and a developer's.
     * EXPECTED: only Ana sees the points.
     */
    public function testNobodySeesHiddenResultsByTakingAName(): void
    {
        $this->con->exec("UPDATE evento SET spoilers = 1, finalizado = 0 WHERE evento_id = '96BR'");
        $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado) VALUES ('96BR', 77, 'ESCOLA', 'EQUIPE TESTE', 'SP')");
        $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES ('96BR', 'SPL', 'Com spoilers', 1, '{\"inputs\": [], \"pontos\": {}}', '{}')");
        $this->con->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos) VALUES ('96BR', 'SPL', 77, '{}', '{}', '{\"PONTOS\": 87.5}')");
        $columns = ['authorized_users' => ['zzrbac_ANA'], 'colunas' => [['header' => 'Pontos', 'val' => '$PONTOS', 'val_spoilers' => '"?"']]];
        $this->con->prepare("INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas) VALUES ('96BR_SPL', '96BR', 'Com spoilers', '| SPL |', ?)")->execute([json_encode($columns)]);

        $sees = fn(int $number, string $name): bool => str_contains($this->runPage(['dir' => 'resultados', 'page' => 'prova.php', 'username' => '', 'event' => '96BR',
            'get' => ['id' => '96BR_SPL'], 'post' => [], 'session' => ['user_id' => $number, 'username' => $name], 'warningsAllowed' => true])['body'], '87.5');
        $this->assertTrue($sees($this->anasNumber, 'zzrbac_ana_maria'));
        $this->assertFalse($sees(self::NEWCOMER, 'zzrbac_ANA'));
        $this->assertFalse($sees(self::NEWCOMER, 'jbresolin'));
    }

    // --- The second barrier -----------------------------------------------------------------

    /** The lap counting's uploads know only a name: its row has to belong to somebody too. */
    public function testARowOfNobodyMayDoNothing(): void
    {
        $event = ScopeNode::evento('96BR');
        $answers = fn(): array => [
            Authorization::can($this->row($this->ana), Permission::EVENTO_MANAGE, $event),
            Authorization::usernameCan('zzrbac_ana', Permission::EVENTO_MANAGE, $event),
            Authorization::isStaff($this->row($this->ana)),
            Authorization::hasAnyGrantInEvent($this->row($this->ana), '96BR'),
            Authorization::canAnywhere($this->row($this->ana), Permission::EVENTO_MANAGE),
        ];
        $this->assertSame([true, true, true, true, true], $answers());
        $this->untie($this->ana);
        $this->assertSame([false, false, false, false, false], $answers());
    }

    /** A role on a row of nobody would wait there for whoever is tied to it one day. */
    public function testARowOfNobodyReceivesNoRole(): void
    {
        $this->giveDirectly($admin = $this->user('admin'), 'platform_admin', ScopeNode::platform());
        $bia = $this->user('bia');
        $this->untie($bia);
        $node = ScopeNode::evento('96BR');
        foreach ([
            'one' => fn() => $this->rbac->granting->grant($admin, $bia, 'event_manager', $node),
            'many' => fn() => $this->rbac->granting->grantOnMany($admin, $bia, 'event_manager', [$node]),
        ] as $how => $give) {
            try {
                $give();
                $this->fail("$how: the role was given");
            } catch (GrantRefused $refused) {
                $this->assertSame(GrantRefused::NO_FORUM_ACCOUNT, $refused->reason, $how);
            }
        }
        $page = $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => (string) $bia])['body'];
        $this->assertStringContainsString('id="sem-conta"', $page);
        $this->assertStringNotContainsString('id="sem-conta"', $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => (string) $this->ana])['body']);
    }

    // --- Who becomes a user -----------------------------------------------------------------

    public function testANewUserIsTiedToTheirAccount(): void
    {
        $this->forum->accounts['zzrbac_Bia'] = 700001;
        $row = UserAccounts::forRequest()->rowNamed('ZZRBAC_bia');
        $this->assertSame(['zzrbac_Bia', 700001], [$row->getUsername(), $this->row((int) $row->getUserId())->getForumUserId()], 'with the name as the forum writes it');
        $this->assertSame($row->getUserId(), UserAccounts::forRequest()->rowNamed('zzrbac_bia')->getUserId(), 'asked again, it is the same row');
    }

    public function testANameWithoutAnAccountIsNobody(): void
    {
        $this->assertStringContainsString('não existe no fórum', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed('zzrbac_bia')));
        $this->forum->answers = false;
        $this->forum->accounts['zzrbac_bia'] = 700001;
        $this->assertStringContainsString('Não consegui consultar o fórum', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed('zzrbac_bia')));
    }

    /** The column takes 45 letters, of the alphabets of western Europe. Cut or changed, a name would be another name. */
    public function testANameThatDoesNotFitIsRefused(): void
    {
        foreach (['zzrbac_' . str_repeat('a', 39), 'zzrbac_Аня'] as $name) {
            $this->forum->accounts = [$name => 700001];
            $this->assertStringContainsString('não guarda', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed($name)));
            $this->forum->accounts = [];
            $this->assertStringContainsString('não existe no fórum', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed($name)));
        }
    }

    /** A row of nobody that gives nothing: nothing is handed over by tying it. */
    public function testARowOfNobodyWithoutAccessIsTiedWhenTheyAreAdded(): void
    {
        $bia = $this->user('bia');
        $this->untie($bia);
        $this->forum->accounts['zzrbac_bia'] = 700001;
        $this->assertSame($bia, UserAccounts::forRequest()->rowNamed('zzrbac_bia')->getUserId());
        $this->assertSame(700001, $this->row($bia)->getForumUserId());
    }

    /** With any access on it, a person has to say whose it is: typing a name must not hand over old roles. */
    public function testARowOfNobodyWithAccessWaitsForTheCommand(): void
    {
        $this->untie($this->ana);
        $this->assertStringContainsString('scripts/vincular-contas.php', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed('zzrbac_ana')));

        $team = $this->user('team');
        $this->con->prepare("UPDATE user SET permissions = '| index | 96BR_FILA_1_42 |' WHERE user_id = ?")->execute([$team]);
        $this->untie($team);
        $this->forum->accounts['zzrbac_team'] = 700002;
        $this->assertStringContainsString('scripts/vincular-contas.php', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed('zzrbac_team')));
    }

    // --- After a change of name -------------------------------------------------------------

    /**
     * SITUATION: Ana is "zzrbac_ana_maria" on the forum now, and a newcomer is
     * "zzrbac_ana".
     * EXPECTED: her new name finds her row, which keeps the old name (the logs
     * use it). The newcomer cannot be added under a name that here is hers.
     */
    public function testARenamedPersonKeepsTheirRowAndTheirNameHere(): void
    {
        $this->forum->accounts = ['zzrbac_ana_maria' => $this->anasNumber];
        $row = UserAccounts::forRequest()->rowNamed('zzrbac_ana_maria');
        $this->assertSame([$this->ana, 'zzrbac_ana'], [$row->getUserId(), $row->getUsername()]);
        $this->assertStringContainsString('agora é "zzrbac_ana_maria"', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed('zzrbac_ana')), 'who types the old name is told the new one');

        $this->forum->accounts['zzrbac_ana'] = self::NEWCOMER;
        $this->assertStringContainsString('nome antigo de outra pessoa', $this->refusal(fn() => UserAccounts::forRequest()->rowNamed('zzrbac_ana')));
        $this->assertStringContainsString('nome antigo de outra pessoa', $this->refusal(fn() => UserAccounts::forRequest()->rowOf(new ForumAccount(self::NEWCOMER, 'zzrbac_ana'))));
    }

    /** The two pages about users show both names, only when they differ, and open without the forum. */
    public function testThePagesShowTheNameOnTheForum(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $pages = ['admin_usuarios.php' => [], 'admin_usuario.php' => ['id' => (string) $this->ana]];
        foreach ($pages as $page => $query) {
            $open = fn(array|string $forum): string => $this->runPage(['page' => $page, 'username' => 'zzrbac_admin', 'event' => '96BR', 'get' => $query, 'post' => [], 'forum' => $forum])['body'];
            $this->assertStringContainsString('no fórum: zzrbac_ana &lt;b&gt;', $open(['zzrbac_ana <b>' => $this->anasNumber]), $page);
            foreach (['the same name' => ['ZZRBAC_ANA' => $this->anasNumber], 'no answer' => 'silent'] as $why => $forum) {
                $body = $open($forum);
                $this->assertStringContainsString('zzrbac_ana', $body, "$page, $why");
                $this->assertStringNotContainsString('no fórum:', $body, "$page, $why");
            }
        }
    }
}
