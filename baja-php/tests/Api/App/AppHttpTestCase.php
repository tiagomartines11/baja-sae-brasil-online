<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Tests\Auth\Http\Browser;
use Baja\Tests\Auth\Http\ForumSessionTestCase;
use Baja\Tests\Support\AppContract;
use PDO;

/**
 * Base of the tests that use the app's API as a browser does: through the
 * real web server, with a real forum login.
 *
 * The people are the development seed's (password 123456 for all):
 *
 *   juiz1, juiz2   judges: a forum account AND a row in our `user` table
 *   orientador1    a forum account only, as most volunteers have
 *
 * How forum logins work, and how to run this: ForumSessionTestCase, and
 * baja-infra/tests/app-stack/stack.sh. Every answer received here is also
 * compared with the contract (AppContract).
 */
abstract class AppHttpTestCase extends ForumSessionTestCase
{
    protected const APP = 'http://app.baja.local';
    protected const SESSION = '/api/app/session';
    protected const LOGOUT = '/api/app/logout';
    protected const VOLUNTEER = 'orientador1';

    /** @var string[] everybody this test logged in */
    private array $loggedIn = [];

    protected function tearDown(): void
    {
        parent::tearDown(); // juiz1
        foreach (array_unique($this->loggedIn) as $username) {
            $id = $this->forumUserId($username);
            foreach ($this->forumDb()->query("SELECT session_id FROM phpbb_sessions WHERE session_user_id = $id")->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $this->forgetCachedSession((string) $sid);
            }
            $this->forumDb()->exec("DELETE FROM phpbb_sessions WHERE session_user_id = $id");
            $this->forumDb()->exec("DELETE FROM phpbb_sessions_keys WHERE user_id = $id");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::forgetRequestCounts();
    }

    /**
     * Everybody's minute starts again. The tests make far more requests as
     * juiz1 than a person would, and the limits are counted for real: one
     * test would use up the minute of the next.
     */
    protected static function forgetRequestCounts(): void
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'));
        $redis->del($redis->keys('rate_limit:*'));
    }

    protected function forumUserId(string $username): int
    {
        $statement = $this->forumDb()->prepare('SELECT user_id FROM phpbb_users WHERE username_clean = ?');
        $statement->execute([$username]);
        return (int) $statement->fetchColumn();
    }

    /**
     * Calls the API and checks what is true of every answer: JSON, never kept
     * by a cache, never a redirect, and as the contract says.
     *
     * @param string[] $headers
     * @return array{status: int, json: array<string, mixed>, setCookies: array<string, string>, headers: array<string, string>}
     */
    protected function api(Browser $browser, string $method, string $address, ?string $body = null, array $headers = []): array
    {
        $response = $browser->request($method, self::APP . $address, $body, $headers);
        $what = "$method $address answered {$response['status']}: " . substr($response['body'], 0, 300);
        $this->assertSame('application/json; charset=utf-8', $response['headers']['content-type'] ?? '', $what);
        $this->assertSame('private, no-store', $response['headers']['cache-control'] ?? '', $what);
        $this->assertSame('', $response['location'], $what);
        $path = explode('?', $address)[0];
        if (AppContract::has($method, $path)) {
            AppContract::assertAnswer($method, $path, $response['status'], $response['body']);
        } else {
            AppContract::assertError($response['body']);
        }
        return ['json' => json_decode($response['body'], true)] + $response;
    }

    /** @return array<string, mixed> GET /api/app/session */
    protected function session(Browser $browser, string $query = ''): array
    {
        $answer = $this->api($browser, 'GET', self::SESSION . $query);
        $this->assertSame(200, $answer['status']);
        return $answer['json'];
    }

    /** Logs in the way the app will: with what the session answer gives the login form. */
    protected function logInToTheApp(Browser $browser, string $username, bool $rememberMe = false): void
    {
        $this->loggedIn[] = $username;
        $login = $this->session($browser)['login'];
        $response = $browser->request(
            'POST',
            $login['action'],
            http_build_query(['username' => $username, 'password' => self::PASSWORD, 'csrf' => $login['csrf_token']] + ($rememberMe ? ['autologin' => '1'] : [])),
            ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . self::APP]
        );
        $this->assertSame(self::APP . '/entrar/retorno', $response['location'], 'the forum did not send the browser back to the app, logged in');
    }

    /** The headers the app sends when saving. @return array<string, string> */
    protected function savingHeaders(Browser $browser): array
    {
        return [
            'origin' => 'Origin: ' . self::APP,
            'site' => 'Sec-Fetch-Site: same-origin',
            'token' => 'X-CSRF-Token: ' . $this->session($browser)['csrf_token'],
            'type' => 'Content-Type: application/json',
        ];
    }
}
