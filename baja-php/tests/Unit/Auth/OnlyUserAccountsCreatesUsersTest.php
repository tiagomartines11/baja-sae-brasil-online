<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only Baja\Auth\UserAccounts creates a row of `user`, because only it finds
 * the forum account first (docs/rbac.md, "Whose row is it"). A row made anywhere
 * else would belong to nobody, or, with a name taken from what somebody typed,
 * to the wrong person.
 *
 * And nobody is looked up by the name of the forum's session: the name can pass
 * to somebody else, the number cannot.
 *
 * If this test fails for your new code: use UserAccounts::forRequest()->rowNamed()
 * to create a user, and $request->caller, or Session::getCurrentUserOrNull(), to
 * know who is logged in.
 */
final class OnlyUserAccountsCreatesUsersTest extends TestCase
{
    /** Ways to create a row: Propel's, SQL's and Baja\Pessoa\Banco's. */
    private const CREATES = '/new\s+\\\\?(?:Baja\\\\Model\\\\)?User\s*[(;]|INSERT\s+(?:IGNORE\s+)?INTO\s+`?user`?[\s(]|inserir\(\s*[\'"]user[\'"]/i';
    private const NAME_OF_THE_SESSION = '/->data\[\s*[\'"]username[\'"]\s*\]/';
    /** Who may read the session's name: only to know whether somebody is logged in, or to show it to them. */
    private const READERS = ['src/Baja/Session.php', 'src/Baja/Api/App/Caller.php', 'src/Baja/Auth/ForumResume.php', 'src/Baja/Auth/PhpbbSessionShim.php', 'juiz/contagem_dispositivo.php'];

    /** @return array<string, string> the code, without its comments, by path */
    private static function code(): array
    {
        $root = dirname(__DIR__, 3);
        $code = [];
        foreach (['src', 'juiz', 'resultados', 'scripts', 'default'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$folder", \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr($file->getPathname(), strlen($root) + 1);
                if ($file->getExtension() === 'php' && !str_starts_with($path, 'src/Baja/Model/Base/')) {
                    $tokens = array_filter(\PhpToken::tokenize((string) file_get_contents($file->getPathname())), static fn(\PhpToken $token): bool => !$token->is([T_COMMENT, T_DOC_COMMENT]));
                    $code[$path] = implode('', array_map(static fn(\PhpToken $token): string => $token->text, $tokens));
                }
            }
        }
        return $code;
    }

    public function testNoOtherCodeCreatesAUser(): void
    {
        $this->assertSame(['src/Baja/Auth/UserAccounts.php'], array_keys(preg_grep(self::CREATES, self::code())));
    }

    public function testNoOtherCodeReadsTheNameOfTheSession(): void
    {
        $this->assertEqualsCanonicalizing(self::READERS, array_keys(preg_grep(self::NAME_OF_THE_SESSION, self::code())));
    }

    /** @return list<array{string}> */
    public static function creations(): array
    {
        return [['$u = new User();'], ['new \Baja\Model\User()'], ["INSERT INTO user (username) VALUES ('x')"], ['insert into `user` values (1)'], ["\$banco->inserir('user', [])"]];
    }

    /** The test itself sees each way of doing it. */
    #[DataProvider('creations')]
    public function testEachWayOfCreatingIsSeen(string $code): void
    {
        $this->assertMatchesRegularExpression(self::CREATES, $code);
        foreach (['new UserQuery()', 'INSERT INTO user_role (user_id) VALUES (1)', "inserir('user_role', [])"] as $other) {
            $this->assertDoesNotMatchRegularExpression(self::CREATES, $other);
        }
    }
}
