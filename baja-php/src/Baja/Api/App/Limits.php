<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\RateLimiter;

/**
 * How many requests a minute /api/app/ accepts. An endpoint may have a limit
 * of its own besides these (StricterLimit).
 *
 * At an event, dozens of judges share one internet address. A limit per
 * address would let one of them use up everybody's share, so whoever is
 * logged in is counted by their forum account, wherever they are.
 *
 * Finding out who is logged in costs a database lookup, though, so before it
 * there is a high ceiling per address: far above what a full venue needs,
 * and enough to stop a machine that sends made-up sessions all day.
 */
final class Limits
{
    private const WINDOW_SECONDS = 60;

    /**
     * Per address, every request with a session cookie, real or made up,
     * before the session is looked up.
     * A hundred judges at a venue making 12 requests a minute are 1200: the
     * ceiling has to stay well above that.
     */
    public const ADDRESS_CEILING = 3000;

    /**
     * Per address, only requests of people not logged in. A venue where
     * everybody opens the app at the same moment has to fit.
     */
    public const ANONYMOUS = 1200;

    /** Per forum account, requests that only read. */
    public const USER_READS = 300;

    /**
     * Per forum account, small pictures of a list, apart from the other reads.
     * One page of HR's lists has 50 people: with one count for both, turning a
     * few pages would stop HR's own requests. Twenty pages a minute fit.
     */
    public const USER_PICTURES = 1000;

    /** Per forum account, requests that save: two a second, all minute long. */
    public const USER_WRITES = 120;

    /** @param \Closure(string, int, int): array{allowed: bool, reset: int} $count RateLimiter::hit(), or a test's own */
    public function __construct(private \Closure $count)
    {
    }

    public static function real(): self
    {
        return new self(RateLimiter::hit(...));
    }

    /** Before the session, for a request that has a session cookie. */
    public function countAddress(string $address): void
    {
        $this->count('address:' . $address, self::ADDRESS_CEILING);
    }

    /** After it, when it is known who is asking. */
    public function countCaller(?Caller $caller, string $address, bool $saves, bool $isPicture = false): void
    {
        if ($caller === null) {
            $this->count('anonymous:' . $address, self::ANONYMOUS);
        } elseif ($isPicture) {
            $this->count('user-pictures:' . $caller->forumUserId, self::USER_PICTURES);
        } elseif ($saves) {
            $this->count('user-writes:' . $caller->forumUserId, self::USER_WRITES);
        } else {
            $this->count('user-reads:' . $caller->forumUserId, self::USER_READS);
        }
    }

    /** An endpoint's own limit: per account when somebody is logged in, and always per address. */
    public function countStricter(StricterLimit $limit, ?Caller $caller, string $address): void
    {
        if ($caller !== null) {
            $this->count("$limit->name:user:$caller->forumUserId", $limit->perAccount, $limit->seconds);
        }
        $this->count("$limit->name:address:$address", $limit->perAddress, $limit->seconds);
    }

    private function count(string $bucket, int $limit, int $window = self::WINDOW_SECONDS): void
    {
        $result = ($this->count)('app:' . $bucket, $limit, $window);
        if (!$result['allowed']) {
            $seconds = max(1, $result['reset'] - time());
            throw new ApiError(
                429,
                ApiError::RATE_LIMITED,
                'Muitas requisições em pouco tempo. Tente de novo em ' . ($seconds < 120 ? "$seconds segundos." : ceil($seconds / 60) . ' minutos.'),
                headers: ['Retry-After' => (string) $seconds]
            );
        }
    }
}
