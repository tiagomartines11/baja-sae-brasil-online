<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Api\App\Limits;
use Baja\Api\RateLimiter;

/**
 * The counting itself, in the real Redis. Which limit applies to whom is
 * tested in tests/Unit/Api/App/LimitsTest.php.
 */
final class RealRateLimitTest extends AppHttpTestCase
{
    /** Three allowed, the fourth refused, and another person's count is separate. */
    public function testRequestsAreCountedPerBucket(): void
    {
        $mine = 'test:' . bin2hex(random_bytes(8));
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue(RateLimiter::hit($mine, 3, 60)['allowed']);
        }
        $refused = RateLimiter::hit($mine, 3, 60);
        $this->assertFalse($refused['allowed']);
        $this->assertGreaterThan(time(), $refused['reset']);
        $this->assertTrue(RateLimiter::hit("$mine-other", 3, 60)['allowed']);
    }

    /** The real endpoint does count: with the person's minute used up, it answers 429, and only to them. */
    public function testTheRealEndpointIsLimitedPerPerson(): void
    {
        $other = new \Baja\Tests\Auth\Http\Browser();
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->logInToTheApp($other, 'juiz2');
        $bucket = 'app:user-reads:' . $this->forumUserId('juiz1');
        while (RateLimiter::hit($bucket, Limits::USER_READS, 60)['allowed']);

        try {
            $answer = $this->api($this->browser, 'GET', self::SESSION);
            $this->assertSame([429, 'rate_limited'], [$answer['status'], $answer['json']['code']]);
            $this->assertGreaterThan(0, (int) $answer['headers']['retry-after']);
            $this->assertTrue($this->session($other)['logged_in'], 'juiz2, on the same address, goes on');
        } finally {
            $redis = new \Redis();
            $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'));
            foreach ($redis->keys('*' . hash('sha256', $bucket) . '*') as $key) {
                $redis->del($key);
            }
        }
    }
}
