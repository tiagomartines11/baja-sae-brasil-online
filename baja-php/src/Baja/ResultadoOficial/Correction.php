<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

/**
 * When a table, bracket or race was last corrected: "Resultado oficial,
 * corrigido em ..." on the page, and "corrected_at_ms" in the API.
 *
 * It was corrected in every version where what the public reads is not what
 * the version before said, going back to an older result included. A version
 * that changes nothing in it keeps the note and the date it had.
 *
 * To take the note away: this class, its call in SavedResult::of(), the field
 * in SavedResult::official(), and officialText.ts in baja-web.
 */
final class Correction
{
    /** When something happened to the data, or moves with the clock: not what the result is. */
    private const TIMES = ['updated_at_ms', 'calculated_at_ms', 'server_time_ms', 'elapsed_ms'];

    /** In a race that has no finish, these go on with the clock too. */
    private const TIMES_WITHOUT_FINISH = ['status', 'status_since_ms', 'expected_lap_ms', 'total_ms', 'pace'];

    /**
     * @param list<array<string, mixed>> $versions OfficialResults::versionsOf()
     * @param callable(array<string, mixed>): Item $open the item of one of them; called only when the fingerprints differ
     * @return ?int null when it is as it was first saved
     */
    public static function lastAtMs(array $versions, callable $open): ?int
    {
        for ($i = count($versions) - 1; $i > 0; $i--) {
            [$before, $now] = [$versions[$i - 1], $versions[$i]];
            $isSameText = [$before['sha256'], $before['formato']] === [$now['sha256'], $now['formato']];
            if (!$isSameText && ($before['sha256'] === null || $now['sha256'] === null || !self::readTheSame($open($before), $open($now)))) {
                return (int) $now['criado_em_ms'];
            }
        }
        return null;
    }

    public static function readTheSame(Item $before, Item $now): bool
    {
        return self::whatIsRead($before) === self::whatIsRead($now);
    }

    private static function whatIsRead(Item $item): mixed
    {
        $body = match ($item->kind) {
            ItemKind::Table => Reader::table($item, true),
            ItemKind::Bracket => Reader::bracket($item),
            ItemKind::Awards => Reader::awards($item),
            ItemKind::Race => Reader::race($item, 0),
        };
        $goesOn = $item->kind === ItemKind::Race && $body['clock']['finish_ms'] === null;
        return self::withoutTimes($body, array_flip([...self::TIMES, ...$goesOn ? self::TIMES_WITHOUT_FINISH : []]));
    }

    /** @param array<string, int> $times by name */
    private static function withoutTimes(mixed $value, array $times): mixed
    {
        if (!is_array($value)) {
            return Comparison::normal($value);
        }
        if (!array_is_list($value)) {
            $value = array_diff_key($value, $times);
            ksort($value);
        }
        return array_map(static fn(mixed $inner): mixed => self::withoutTimes($inner, $times), $value);
    }
}
