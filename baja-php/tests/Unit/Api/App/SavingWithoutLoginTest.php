<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Access;
use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Limits;
use Baja\Tests\Support\AppTestEndpoints;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The one exception to "nothing is saved without login".
 *
 * THE SITUATION
 *
 * An e-mail has a link "Não quero mais receber convites". Whoever presses it
 * may not remember their password, and must not need it. So an endpoint can
 * say that it saves without login. What proves who is asking is then the long
 * secret inside the link, which only that person received.
 *
 * WHY THIS IS SAFE FROM OTHER SITES
 *
 * The usual danger is that another site makes the browser send a request, and
 * the browser adds the person's login cookie by itself. Here the cookie is
 * worth nothing: the endpoint never even looks at who is logged in. Without
 * the secret, the other site has nothing to send. The checks below are a
 * second lock on top of that.
 */
final class SavingWithoutLoginTest extends AppApiTestCase
{
    private const ADDRESS = '/api/app/test/save-without-login';

    /** @param array<string, ?string> $changes */
    private function visitorSaves(array $changes = [], ?Caller $loggedIn = null, ?Limits $limits = null): Answer
    {
        return $this->call('POST', self::ADDRESS, $loggedIn, $changes + [
            'HTTP_ORIGIN' => self::APP,
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'CONTENT_TYPE' => 'application/json',
        ], '{"secret":"abc"}', $limits);
    }

    /** No cookie, no token, and it saves. */
    public function testAVisitorSaves(): void
    {
        $answer = $this->visitorSaves();
        $this->assertSame(200, $answer->status);
        $this->assertSame(['secret' => 'abc'], $answer->body['saved']);
    }

    /** Somebody happens to be logged in on that browser. The endpoint is not told, so it cannot act in their name by mistake. */
    public function testWhoIsLoggedInMakesNoDifference(): void
    {
        $this->assertNull($this->visitorSaves(loggedIn: self::volunteer())->body['by']);
    }

    /** What the browser says about where the request came from must be there, and be our own address. */
    #[DataProvider('otherSites')]
    public function testARequestFromAnotherSiteIsRefused(array $changes): void
    {
        $this->assertRefused(403, 'foreign_origin', $this->visitorSaves($changes));
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function otherSites(): array
    {
        return [
            'another site' => [['HTTP_ORIGIN' => 'https://example.com']],
            'our forum' => [['HTTP_ORIGIN' => 'http://forum.baja.local']],
            'not said (with login the token would decide; here there is none)' => [['HTTP_ORIGIN' => null]],
            'the browser marks it as foreign' => [['HTTP_SEC_FETCH_SITE' => 'cross-site']],
        ];
    }

    /** An ordinary form, which any site can make the browser send, cannot be JSON. */
    public function testAnOrdinaryFormIsRefused(): void
    {
        $this->assertRefused(415, 'json_required', $this->visitorSaves(['CONTENT_TYPE' => 'application/x-www-form-urlencoded']));
    }

    /** All other endpoints go on refusing visitors: the exception is only for the one that asked for it. */
    public function testTheOthersStillNeedALogin(): void
    {
        $answer = $this->call('POST', '/api/app/test/save', null, ['HTTP_ORIGIN' => self::APP, 'CONTENT_TYPE' => 'application/json'], '{}');
        $this->assertRefused(401, 'not_logged_in', $answer);
    }

    /** Three times an hour from one address, says this endpoint. The fourth waits. */
    public function testItHasALimitOfItsOwn(): void
    {
        $limits = $this->countingLimits();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, $this->visitorSaves(limits: $limits)->status);
        }
        $answer = $this->visitorSaves(limits: $limits);
        $this->assertSame([429, 'rate_limited'], [$answer->status, $answer->body['code']]);
        $this->assertSame(3, AppTestEndpoints::$saved);
        $this->assertStringContainsString('60 minutos', $answer->body['error'], 'an hour is told in minutes, not as 3600 seconds');
    }

    /**
     * An endpoint that makes us send an e-mail: twice an hour for one account,
     * and four times for one internet address, whoever is on it. The first
     * stops one person; the second, somebody with many accounts.
     */
    public function testAStricterLimitCountsTheAccountAndTheAddress(): void
    {
        $limits = $this->countingLimits();
        $ask = fn(int $who): int => $this->call('POST', '/api/app/test/seldom', self::volunteer($who), [
            'HTTP_ORIGIN' => self::APP, 'HTTP_X_CSRF_TOKEN' => \Baja\Api\App\SessionToken::current(), 'CONTENT_TYPE' => 'application/json',
        ], '{}', $limits)->status;
        $this->assertSame([200, 200, 429], [$ask(1), $ask(1), $ask(1)], 'one account');
        $this->assertSame([200, 200], [$ask(2), $ask(2)], 'somebody else, same address');
        $this->assertSame(429, $ask(3), 'a third account, but the address has used its four');
    }

    /** A programmer cannot open this door halfway: it needs anyone(), a method that saves, and a limit. */
    #[DataProvider('incomplete')]
    public function testItMustBeCompletelySaid(string $method, Access $access): void
    {
        $this->expectException(\LogicException::class);
        new Endpoint($method, '/api/app/test/x', $access, static fn(): array => [], savesWithoutLogin: true);
    }

    /** @return array<string, array{string, Access}> */
    public static function incomplete(): array
    {
        return ['without a limit' => ['POST', Access::anyone()], 'a GET' => ['GET', Access::anyone()], 'for accounts' => ['POST', Access::forumAccount()]];
    }

    /** Counts like the real limiter, but never forgets. */
    private function countingLimits(): Limits
    {
        $counted = [];
        return new Limits(static function (string $bucket, int $limit, int $window) use (&$counted): array {
            $counted[$bucket] = ($counted[$bucket] ?? 0) + 1;
            return ['allowed' => $counted[$bucket] <= $limit, 'reset' => time() + $window];
        });
    }
}
