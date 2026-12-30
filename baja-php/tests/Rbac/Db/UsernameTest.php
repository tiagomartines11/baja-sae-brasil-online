<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Auth\UserAccounts;
use Baja\Model\User;
use Baja\Model\UsernameTaken;
use Baja\Model\UserQuery;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Prova\Db\Support\JuizPages;
use Baja\Tests\Support\FakeForum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which row of `user` a name belongs to.
 *
 * The forum treats "andre" and "andré" as two people. The `user` table's
 * collation treats them as the same text: it finds one when asked for the
 * other, and its unique index refuses to hold both. So:
 *
 *   UserQuery::findOneByUsername()  returns only the exact name
 *                                   (capital letters aside);
 *   User::save()                    refuses a name the index would refuse,
 *                                   with a message people can read
 *                                   (UsernameTaken).
 *
 * The world and its users (zzrbac_<name>) are RbacDbTestCase's.
 */
#[Group('rbac')]
final class UsernameTest extends RbacPageTestCase
{
    use JuizPages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveDirectly($this->user('andre'), 'event_manager', ScopeNode::evento('96BR'));
    }

    protected function tearDown(): void
    {
        UserAccounts::useForum(null);
        parent::tearDown();
    }

    private function usersNamed(string $like): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM user WHERE username LIKE ?', [$like]);
    }

    // --- Finding ---------------------------------------------------------------------------

    public function testTheExactNameIsFoundWhateverTheCapitals(): void
    {
        $id = $this->user('andre');
        $this->assertSame($id, UserQuery::create()->findOneByUsername('zzrbac_andre')?->getUserId());
        $this->assertSame($id, UserQuery::create()->findOneByUsername('ZZRBAC_Andre')?->getUserId());

        $accented = $this->user('joão');
        $this->assertSame($accented, UserQuery::create()->findOneByUsername('ZZRBAC_JOÃO')?->getUserId());
    }

    /** @return array<string, array{0: string}> */
    public static function otherNames(): array
    {
        return [
            'an accent' => ['zzrbac_andré'],
            'an accent on a capital' => ['ZZRBAC_ANDRÉ'],
            'another accent' => ['zzrbac_ándre'],
            'a space at the end' => ['zzrbac_andre '],
        ];
    }

    /** The first assertion is why the method exists: the database does find the row. */
    #[DataProvider('otherNames')]
    public function testAnotherNameIsNotFound(string $name): void
    {
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM user WHERE username = ?', [$name]));
        $this->assertNull(UserQuery::create()->findOneByUsername($name));
    }

    public function testNoNameIsNobody(): void
    {
        $this->assertNull(UserQuery::create()->findOneByUsername(''));
        $this->assertNull(UserQuery::create()->findOneByUsername(null));
    }

    // --- An existing page ------------------------------------------------------------------

    public function testThePagesFollowTheSameRule(): void
    {
        $own = $this->openPage('96BR', 'admin_usuarios.php', 'zzrbac_andre', []);
        $this->assertStringContainsString('Papéis ativos', $own['body']);

        $other = $this->openPage('96BR', 'admin_usuarios.php', 'zzrbac_andré', []);
        $this->assertStringNotContainsString('Papéis ativos', $other['body']);
        $this->assertStringNotContainsString('zzrbac_andre', $other['body']);
    }

    // --- Saving ----------------------------------------------------------------------------

    public function testSavingANameTooCloseToAnotherSaysSo(): void
    {
        try {
            (new User())->setUsername('zzrbac_andré')->save();
            $this->fail('the name was accepted');
        } catch (UsernameTaken $taken) {
            $this->assertStringContainsString('já existe o usuário "zzrbac_andre"', $taken->getMessage());
        }
        $this->assertSame(1, $this->usersNamed('zzrbac\\_andre'));
    }

    public function testSavingAnExistingUserStillWorks(): void
    {
        $user = UserQuery::create()->findOneByUsername('zzrbac_andre');
        $user->setPermissions(['index', '96BR_FILA_1_42'])->save();
        $user->setUsername('zzrbac_André')->save();
        $this->assertSame($user->getUserId(), UserQuery::create()->findOneByUsername('zzrbac_andré')?->getUserId());

        $this->user('bia');
        $this->expectException(UsernameTaken::class);
        $user->setUsername('zzrbac_bía')->save();
    }

    /** @return array<string, array{0: string}> */
    public static function pagesThatAddUsers(): array
    {
        return ['every user' => ['admin_usuarios.php'], "the event's users" => ['admin_users.php']];
    }

    /** The forum of the page's process: what run-juiz-page.php takes. */
    private function submitWithForum(string $page, array $query, array $fields): array
    {
        $this->user('andre');
        return $this->runPage(['page' => $page, 'username' => 'zzrbac_andre', 'event' => '96BR', 'get' => $query,
            'post' => $fields + ['_csrf' => self::formToken()], 'forum' => ['zzrbac_andré' => 700001, 'zzrbac_nova' => 700002]]);
    }

    #[DataProvider('pagesThatAddUsers')]
    public function testThePagesThatAddUsersShowTheMessage(string $page): void
    {
        $refused = $this->submitWithForum($page, ['act' => 'create'], ['username' => 'zzrbac_andré']);
        $this->assertSame('', $refused['location']);
        $this->assertStringContainsString('já existe o usuário', $refused['body']);

        $created = $this->submitWithForum($page, ['act' => 'create'], ['username' => 'zzrbac_nova']);
        $this->assertStringStartsWith('admin_usuario.php?id=', $created['location']);
        $this->assertSame(1, $this->usersNamed('zzrbac\\_nova'));
    }

    /** The app's own page for one queue: tests/Fila/Db/ApiTest.php. */
    public function testThePageOfTheTeamsAccessShowsTheMessage(): void
    {
        $many = $this->submitWithForum('admin_fila_acesso.php', ['act' => 'grant'], [
            'evento' => '96BR', 'fila' => '1', 'lista' => "zzrbac_andré, 42\nzzrbac_nova, 43",
        ]);
        $this->assertStringContainsString('já existe o usuário', $many['body']);
        $this->assertStringContainsString('ok (fila 1)', $many['body'], 'the other lines are still done');
    }

    /** contagem_contadores.php shows the message of any InvalidArgumentException. */
    public function testAddingALapCounterGivesTheMessageThatPageShows(): void
    {
        UserAccounts::useForum(new FakeForum(['zzrbac_andré' => 700001]));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('já existe o usuário');
        UserAccounts::forRequest()->rowNamed('zzrbac_andré');
    }
}
