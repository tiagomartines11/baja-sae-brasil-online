<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\ApiError;
use Baja\Api\App\Limits;

/**
 * How many requests are accepted, and from whom.
 *
 * THE SITUATION
 *
 * At an event every judge is on the same Wi-Fi, and the internet sees that
 * whole network as ONE address. A limit per address, the usual kind, would
 * make a hundred judges share one allowance: one busy screen and the other
 * ninety-nine cannot save. So a logged-in person is counted by their own
 * account, and the address only has a high ceiling.
 *
 * The counting itself (over the last minute, in Redis) is replaced here by a
 * plain list that never forgets, so a test can send a minute's worth at once.
 * The real one is tested in tests/Api/App/RealRateLimitTest.php.
 */
final class LimitsTest extends AppApiTestCase
{
    /** @var array<string, int> bucket => requests so far */
    private array $counted = [];

    private function limits(): Limits
    {
        return new Limits(function (string $bucket, int $limit, int $window): array {
            $this->counted[$bucket] = ($this->counted[$bucket] ?? 0) + 1;
            return ['allowed' => $this->counted[$bucket] <= $limit, 'reset' => time() + 30];
        });
    }

    private function statusOf(string $method, ?int $forumUserId, string $address = '192.0.2.1'): int
    {
        $caller = $forumUserId === null ? null : self::volunteer($forumUserId);
        $path = $method === 'GET' ? '/api/app/test/open' : '/api/app/test/save';
        return $this->call($method, $path, $caller, ['REMOTE_ADDR' => $address], '', $this->limits())->status;
    }

    /** One person uses up their allowance; the colleague beside them notices nothing. */
    public function testOnePersonCannotUseUpAnothersAllowance(): void
    {
        for ($i = 0; $i < Limits::USER_READS; $i++) {
            $this->assertSame(200, $this->statusOf('GET', 1));
        }
        $this->assertSame(429, $this->statusOf('GET', 1), 'the first person is over the limit');
        $this->assertSame(200, $this->statusOf('GET', 2), 'the second, on the same address, is not');
    }

    /** A hundred judges on one Wi-Fi, each sending 25 requests in a minute: 2500, all accepted. */
    public function testAFullVenueFitsBehindOneAddress(): void
    {
        for ($request = 0; $request < 25; $request++) {
            for ($judge = 1; $judge <= 100; $judge++) {
                $this->assertSame(200, $this->statusOf('GET', $judge));
            }
        }
    }

    /** Changing networks does not give a person a new allowance. */
    public function testAPersonIsCountedWhereverTheyAre(): void
    {
        for ($i = 0; $i < Limits::USER_READS; $i++) {
            $this->statusOf('GET', 1, '192.0.2.' . ($i % 200 + 1));
        }
        $this->assertSame(429, $this->statusOf('GET', 1, '198.51.100.7'));
    }

    /** Saving has its own count, so a screen that reads a lot never blocks a save. */
    public function testReadingDoesNotUseUpSaving(): void
    {
        for ($i = 0; $i <= Limits::USER_READS; $i++) {
            $this->statusOf('GET', 1);
        }
        $this->assertSame(429, $this->statusOf('GET', 1));
        $this->assertNotSame(429, $this->statusOf('POST', 1));
        for ($i = 0; $i < Limits::USER_WRITES; $i++) {
            $this->statusOf('POST', 1);
        }
        $this->assertSame(429, $this->statusOf('POST', 1));
    }

    /**
     * A page of HR's list has fifty small photos. They have a count of their
     * own: whoever turns many pages can still search and open somebody.
     */
    public function testPhotosDoNotUseUpReading(): void
    {
        for ($i = 0; $i < Limits::USER_PICTURES; $i++) {
            $this->limits()->countCaller(self::volunteer(1), '192.0.2.1', saves: false, isPicture: true);
        }
        $this->assertSame(200, $this->statusOf('GET', 1));
        $this->expectException(ApiError::class);
        $this->limits()->countCaller(self::volunteer(1), '192.0.2.1', saves: false, isPicture: true);
    }

    /** People not logged in have no account to count by: those share the address's allowance. */
    public function testVisitorsShareTheirAddressesAllowance(): void
    {
        for ($i = 0; $i < Limits::ANONYMOUS; $i++) {
            $this->assertSame(200, $this->statusOf('GET', null));
        }
        $this->assertSame(429, $this->statusOf('GET', null));
        $this->assertSame(200, $this->statusOf('GET', null, '198.51.100.7'), 'another address is not affected');
        $this->assertSame(200, $this->statusOf('GET', 1), 'nor somebody logged in on the same one');
    }

    /**
     * Finding out who is logged in costs a database lookup. A machine sending
     * thousands of made-up sessions must be stopped BEFORE that lookup, so
     * past the ceiling the question "who is it?" is not even asked.
     */
    public function testPastTheCeilingTheSessionIsNotEvenLookedUp(): void
    {
        $lookups = 0;
        $dispatcher = new \Baja\Api\App\Dispatcher(
            \Baja\Tests\Support\AppTestEndpoints::all(),
            function () use (&$lookups): \Baja\Api\App\Caller {
                return self::volunteer(++$lookups); // somebody else every time
            },
            $this->limits()
        );
        $request = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/app/test/open', 'REMOTE_ADDR' => '192.0.2.1'];
        for ($i = 0; $i < Limits::ADDRESS_CEILING; $i++) {
            $this->assertSame(200, $dispatcher->respond($request)->status);
        }
        $answer = $dispatcher->respond($request);
        $this->assertSame([429, 'rate_limited'], [$answer->status, $answer->body['code']]);
        $this->assertSame(Limits::ADDRESS_CEILING, $lookups);
    }

    /** The answer says how long to wait, for the app and for the person. */
    public function testTheRefusalSaysHowLongToWait(): void
    {
        $full = new Limits(static fn(): array => ['allowed' => false, 'reset' => time() + 30]);
        $answer = $this->call('GET', '/api/app/test/open', null, limits: $full);
        $this->assertSame(429, $answer->status);
        $this->assertEqualsWithDelta(30, (int) $answer->headers['Retry-After'], 1);
        $this->assertStringContainsString($answer->headers['Retry-After'] . ' segundos', $answer->body['error']);
    }
}
