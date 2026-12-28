<?php
declare(strict_types=1);

namespace Baja\Push;

use Baja\Util\Env;

/**
 * Tells the worker, through Redis, that there is something to send, so that
 * it need not keep asking MySQL.
 *
 * Only a tap on the shoulder: the messages are in MySQL. When Redis is down,
 * or a tap is lost, the worker finds them by itself (Worker::wait()).
 */
final class Wake
{
    private const KEY = 'push:acorda:';
    /** Redis is beside us; if it takes longer than this it is not well. */
    private const CONNECT_SECONDS = 0.3;

    private ?\Redis $redis = null;

    /** @param Kind[] $kinds */
    public function tap(array $kinds): void
    {
        try {
            foreach (array_unique(array_map(self::process(...), $kinds)) as $process) {
                // One tap is enough, however many messages there are.
                $this->redis()->multi()->lPush(self::KEY . $process, '1')->lTrim(self::KEY . $process, 0, 0)->expire(self::KEY . $process, 60)->exec();
            }
        } catch (\RedisException) {
            $this->redis = null;
        }
    }

    /**
     * Waits for a tap, at no cost.
     *
     * @return bool false when Redis does not answer: the caller must wait in another way
     */
    public function wait(string $process, int $seconds): bool
    {
        try {
            $this->redis()->setOption(\Redis::OPT_READ_TIMEOUT, $seconds + 5);
            $this->redis()->blPop([self::KEY . $process], $seconds);
            return true;
        } catch (\RedisException) {
            $this->redis = null;
            return false;
        }
    }

    /** The worker's process that sends this kind. */
    public static function process(Kind $kind): string
    {
        return $kind === Kind::QUEUE ? Worker::QUEUES : Worker::GENERAL;
    }

    /** @throws \RedisException */
    private function redis(): \Redis
    {
        if ($this->redis === null) {
            $redis = new \Redis();
            // @: phpredis also warns when the name is not found; the exception is enough.
            if (!@$redis->connect((string) Env::get('REDIS_HOST', 'redis'), (int) Env::get('REDIS_PORT', 6379), self::CONNECT_SECONDS)) {
                throw new \RedisException('no connection');
            }
            $this->redis = $redis;
        }
        return $this->redis;
    }
}
