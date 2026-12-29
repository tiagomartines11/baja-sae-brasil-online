<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Access;
use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Limits;
use Baja\Api\App\StricterLimit;
use Baja\Tests\Support\AppTestEndpoints;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Endpoints that never look at who is logged in: the one exception to
 * "nothing is saved without login".
 *
 * THE SITUATION
 *
 * An e-mail has a link "Não quero mais receber convites". Whoever presses it
 * may not remember their password, and must not need it. So an endpoint can
 * say that it saves without login. What proves who is asking is then the long
 * secret inside the link, which only that person received.
 *
 * A phone that turns notifications on is the same: nobody logs in for that,
 * and what proves whose phone it is, is its address at the push service.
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

    /**
     * SITUATION: the page "Notificações" loads what can be followed. Ana was
     * logged in when it opened. Bia logged in since, in another window.
     * EXPECTED: it loads, and the endpoint is not told about either of them.
     * WHY: any other endpoint refuses here, so that Ana's page never gets
     * Bia's data (SessionToken). This one has nobody's data: everybody gets
     * the same answer, so whose login it is must not matter.
     */
    public function testLoadingDoesNotLookAtTheLoginEither(): void
    {
        $load = fn(string $address): Answer => $this->call('GET', $address, self::volunteer(), ['HTTP_X_CSRF_TOKEN' => 'of-another-login']);
        $answer = $load('/api/app/test/load-without-login');
        $this->assertSame([200, ['by' => null]], [$answer->status, $answer->body]);
        $this->assertRefused(403, 'csrf', $load('/api/app/test/open'));
    }

    /** One that only loads has a limit of its own too: three from one address, says this one, and the fourth waits. */
    public function testLoadingHasALimitOfItsOwn(): void
    {
        $limits = $this->countingLimits();
        $load = fn(): int => $this->call('GET', '/api/app/test/load-without-login', null, limits: $limits)->status;
        $this->assertSame([200, 200, 200, 429], [$load(), $load(), $load(), $load()]);
    }

    /** A programmer cannot open this door halfway: it needs anyone() and a limit, to save and to load. */
    #[DataProvider('incomplete')]
    public function testItMustBeCompletelySaid(string $method, Access $access, ?StricterLimit $limit): void
    {
        $this->expectException(\LogicException::class);
        new Endpoint($method, '/api/app/test/x', $access, static fn(): array => [], limit: $limit, withoutLogin: true);
    }

    /** @return array<string, array{string, Access, ?StricterLimit}> */
    public static function incomplete(): array
    {
        $limit = new StricterLimit('test-x', perAccount: 1, perAddress: 1);
        return [
            'saves, without a limit' => ['POST', Access::anyone(), null],
            'loads, without a limit' => ['GET', Access::anyone(), null],
            'saves, for accounts' => ['POST', Access::forumAccount(), $limit],
            'loads, for accounts' => ['GET', Access::forumAccount(), $limit],
        ];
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
