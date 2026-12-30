<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Contagem\Service\RedisClient;

/**
 * Which phones are entering scores in a prova, and how many saves each one
 * said it still holds (BAJAAPP-136).
 *
 * Before a prova's results are trusted, its page shows this. The server
 * cannot know what a phone without signal is holding, so this never says
 * "everything was sent" for one: it says when it last heard from it.
 *
 * Kept in Redis: it is news, not data. If Redis is down or restarts the list
 * is empty until the phones call again, within seconds, and nothing else
 * stops working.
 */
final class JudgePhones
{
    /** A phone not heard from for this long is no longer listed. */
    private const FORGET_AFTER_SECONDS = 2 * 86400;

    /** Of one person in one prova. Whoever has used more is listed with the last ones. */
    public const PER_PERSON = 5;

    /** Of one prova, everybody's together: far more than work in any. */
    public const PER_PROVA = 300;

    public const ID_PATTERN = '/^[0-9a-f]{16}$/D';

    /**
     * Notes that a phone called.
     *
     * @param string $phone a random id the browser made for itself
     * @param int $waiting how many of this person's saves in this prova it holds, not sent yet
     * @param int $attention how many of those the person has to look at
     */
    public static function called(string $eventId, string $provaId, string $phone, string $user, int $waiting, int $attention): void
    {
        self::withRedis(static function (\Redis $redis) use ($eventId, $provaId, $phone, $user, $waiting, $attention): void {
            $key = self::key($eventId, $provaId);
            // By person too: two judges may take turns on one phone, and what
            // one of them left unsent must not disappear when the other calls.
            $calling = $phone . ':' . $user;
            $redis->hSet($key, $calling, (string) json_encode([$waiting, $attention, time()]));
            $tooMany = self::tooMany($redis->hGetAll($key), $calling);
            if ($tooMany !== []) {
                $redis->hDel($key, ...$tooMany);
            }
            $redis->expire($key, self::FORGET_AFTER_SECONDS);
        });
    }

    /**
     * Who leaves the list: the longest silent of a person or of a prova with
     * too many, and who was forgotten. Never the one that is calling.
     *
     * @param array<string, string> $said as Redis has it
     * @return list<string> their keys
     */
    private static function tooMany(array $said, string $calling): array
    {
        $at = array_map(static fn(string $line): int => (int) json_decode($line, true)[2], $said);
        $at[$calling] = PHP_INT_MAX;
        arsort($at);
        $leave = $ofPerson = [];
        $kept = 0;
        foreach ($at as $id => $time) {
            $user = explode(':', (string) $id, 2)[1];
            $ofPerson[$user] ??= 0;
            if ($time < time() - self::FORGET_AFTER_SECONDS || $ofPerson[$user] >= self::PER_PERSON || $kept >= self::PER_PROVA) {
                $leave[] = (string) $id;
                continue;
            }
            $ofPerson[$user]++;
            $kept++;
        }
        return $leave;
    }

    /**
     * @return list<array{username: string, waiting: int, attention: int, seconds_ago: int, this_phone: bool}>|null
     *         those with something unsent first, then the longest silent; null when it cannot be known now
     */
    public static function of(string $eventId, string $provaId, ?string $thisPhone): ?array
    {
        return self::withRedis(static function (\Redis $redis) use ($eventId, $provaId, $thisPhone): array {
            $phones = [];
            foreach ($redis->hGetAll(self::key($eventId, $provaId)) as $id => $said) {
                [$phone, $user] = explode(':', (string) $id, 2);
                [$waiting, $attention, $at] = json_decode((string) $said, true);
                $secondsAgo = max(0, time() - $at);
                if ($secondsAgo > self::FORGET_AFTER_SECONDS) {
                    continue;
                }
                $phones[] = ['username' => $user, 'waiting' => $waiting, 'attention' => $attention, 'seconds_ago' => $secondsAgo, 'this_phone' => $phone === $thisPhone];
            }
            usort($phones, static fn(array $a, array $b): int => [$b['waiting'] > 0, $b['seconds_ago'], $a['username']] <=> [$a['waiting'] > 0, $a['seconds_ago'], $b['username']]);
            return $phones;
        });
    }

    private static function key(string $eventId, string $provaId): string
    {
        return "notas:aparelhos:$eventId:$provaId";
    }

    private static function withRedis(callable $work): mixed
    {
        try {
            $redis = RedisClient::get();
            return $redis === null ? null : $work($redis);
        } catch (\RedisException $error) {
            error_log('Notas\JudgePhones: ' . $error->getMessage());
            return null;
        }
    }
}
