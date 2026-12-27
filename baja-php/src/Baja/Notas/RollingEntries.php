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
            $entries[($index + 1) . '-' . substr(hash('sha256', (string) json_encode($entry)), 0, 12)] = $entry;
        }
        return $entries;
    }

    /** @return array<string, mixed> the car's values with one more entry */
    public static function add(array $values, array $entry): array
    {
        return self::with($values, [...self::list($values), $entry]);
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
