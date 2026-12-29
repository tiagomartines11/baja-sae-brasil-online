<?php
declare(strict_types=1);

namespace Baja\Notas;

/**
 * The list of entries a car has in a rolling prova (penalties, for example),
 * and how one of them is named so that it can be corrected or removed
 * (BAJAAPP-136, docs/notas.md).
 *
 * An entry has no number of its own, and those of past events never will. So
 * its id says WHERE it is and WHAT it holds: "3-9f86d081884c" is the third
 * entry, as long as its content is still the one that was shown. A change
 * also carries the car's version. Both have to match, so a correction can
 * never fall on another entry: not when somebody removed the one before it
 * (the version changed), and not when the spreadsheet rewrote the list,
 * which does not change the version (the content did).
 */
final class RollingEntries
{
    /** When the entry was typed, in seconds since 1970. ScoreSaver adds it; it is not a field. */
    public const TIME = 'ts';

    /**
     * The car's entries, in the order they were typed.
     *
     * A row without a list but with values was left by the old "Editar",
     * which replaced the list by one form (BAJAAPP-136). The points count it
     * as one entry (Results\Build\TeamEntries), so it is one here too: seen,
     * and possible to correct or remove.
     *
     * @param array<string, mixed> $values ScoreRow::$values
     * @return array<string, array<string, mixed>> id => entry
     */
    public static function of(array $values): array
    {
        $entries = [];
        foreach (self::list($values) as $index => $entry) {
            $entries[($index + 1) . '-' . self::fingerprint($entry[self::TIME] ?? $entry) . self::fingerprint($entry)] = $entry;
        }
        return $entries;
    }

    /**
     * The same entry in the list of now, whoever changed the list since the
     * id was given: at another place, because one before it was removed, or
     * with other values, because somebody corrected it. A correction keeps
     * the time the entry was typed, and that is what tells it apart.
     *
     * @return ?string the id it has now; null when it is gone
     */
    public static function find(array $values, string $id): ?string
    {
        $ids = array_keys(self::of($values));
        $print = substr((string) strstr($id, '-'), 1);
        $alike = static fn(int $length): array => array_filter($ids, static fn(string $now): bool => str_starts_with(substr((string) strstr($now, '-'), 1), substr($print, 0, $length)));
        return in_array($id, $ids, true) ? $id : (array_values($alike(12))[0] ?? array_values($alike(6))[0] ?? null);
    }

    private static function fingerprint(mixed $content): string
    {
        return substr(hash('sha256', (string) json_encode($content)), 0, 6);
    }

    /**
     * The time tells the car's entries apart (find()), so two of one car
     * never have the same: the later gets the next free second.
     *
     * @return array<string, mixed> the car's values with one more entry
     */
    public static function add(array $values, array $entry): array
    {
        $list = self::list($values);
        while (isset($entry[self::TIME]) && in_array($entry[self::TIME], array_column($list, self::TIME), true)) {
            $entry[self::TIME]++;
        }
        return self::with($values, [...$list, $entry]);
    }

    /** @return array<string, mixed> the car's values with that entry changed */
    public static function replace(array $values, string $id, array $entry): array
    {
        return self::with($values, array_values(array_replace(self::of($values), [$id => $entry])));
    }

    /** @return array<string, mixed> the car's values without that entry; [] when it was the only one */
    public static function remove(array $values, string $id): array
    {
        $left = array_values(array_diff_key(self::of($values), [$id => true]));
        return $left === [] ? [] : self::with($values, $left);
    }

    /** @return list<array<string, mixed>> */
    private static function list(array $values): array
    {
        $list = array_map(static fn(mixed $entry): array => (array) $entry, array_values((array) ($values['entries'] ?? [])));
        if ($list !== []) {
            return $list;
        }
        unset($values['entries']);
        return array_filter($values, static fn(mixed $value): bool => $value !== null) === [] ? [] : [$values];
    }

    private static function with(array $values, array $list): array
    {
        // Values beside a list are nobody's entry and are kept. Without a
        // list they ARE the entry, and $list already has them.
        return empty($values['entries']) ? ['entries' => $list] : [...$values, 'entries' => $list];
    }
}
