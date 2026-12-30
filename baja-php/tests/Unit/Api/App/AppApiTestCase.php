<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Tests\Support\AppContract;
use Baja\Tests\Support\AppTestEndpoints;
use PHPUnit\Framework\TestCase;

/**
 * Base of the tests of the app's API that need no database and no web server.
 *
 * HOW THEY WORK
 *
 * In production a request comes in through nginx, and the Dispatcher runs it.
 * Here the test calls the Dispatcher itself, with a made-up request and a
 * made-up person, and looks at the answer. The endpoints are the ones in
 * tests/Support/AppTestEndpoints.php, which production does not have.
 *
 * The real login, database and web server are in tests/Api/App.
 */
abstract class AppApiTestCase extends TestCase
{
    protected const APP = 'http://app.baja.local';

    /** @var array<string, mixed> */
    private array $cookies;
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->cookies = $_COOKIE;
        foreach (['PHPBB_COOKIE_PREFIX' => 'fake', 'BAJA_DOMAIN' => 'baja.local', 'LISTEN_MODE' => 'listen-http', 'LOG_STDOUT' => 'false'] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv("$name=$value");
        }
        // The browser's session cookie; the saving token is derived from it.
        $_COOKIE = ['fake_sid' => md5('made-up-session-id')];
        AppTestEndpoints::$saved = 0;
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    /** Someone with a forum account and no row in our `user` table, as most volunteers. */
    protected static function volunteer(int $forumUserId = 9001): Caller
    {
        return new Caller($forumUserId, "voluntario$forumUserId", null);
    }

    /** Limits that never refuse, for the tests about something else. */
    protected static function noLimits(): Limits
    {
        return new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]);
    }

    /** @param array<string, ?string> $headers as in $_SERVER; null takes one away */
    protected function call(string $method, string $address, ?Caller $caller, array $headers = [], string $body = '', ?Limits $limits = null): Answer
    {
        $dispatcher = new Dispatcher(AppTestEndpoints::all(), static fn(): ?Caller => $caller, $limits ?? self::noLimits());
        $server = array_filter($headers + [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $address,
            'QUERY_STRING' => explode('?', $address, 2)[1] ?? '',
            'REMOTE_ADDR' => '192.0.2.1',
        ], static fn(?string $value): bool => $value !== null);
        $answer = $dispatcher->respond($server, $body);
        if ($answer->status >= 400) {
            AppContract::assertError((string) json_encode($answer->body));
        }
        return $answer;
    }

    /**
     * A request to save, just as the app sends it. Each test spoils one thing.
     *
     * @param array<string, ?string> $changes headers to replace; null takes one away
     */
    protected function save(array $changes = [], string $body = '{"value":7}', string $method = 'POST', string $address = '/api/app/test/save', ?Caller $caller = null): Answer
    {
        return $this->call($method, $address, $caller ?? self::volunteer(), $changes + [
            'HTTP_ORIGIN' => self::APP,
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_X_CSRF_TOKEN' => SessionToken::current(),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    protected function assertRefused(int $status, string $code, Answer $answer): void
    {
        $this->assertSame([$status, $code], [$answer->status, $answer->body['code'] ?? null]);
        $this->assertSame(0, AppTestEndpoints::$saved, 'it was refused, but the handler ran');
    }
}
