<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Loading;

/**
 * Whether a text from outside has the shape of format 1, field by field: no
 * field more, none less, each of its type. What the app saves itself needs no
 * such check. The race is not here: the record has no text of it to save.
 */
final class FormatOne
{
    /** In the API's order. */
    public const TABLE = ['event_id', 'resultado_id', 'name', 'provas', 'spoilers_active', 'prova_state', 'ranking', 'columns', 'rows'];
    private const BRACKET = ['event_id', 'resultado_id', 'name', 'provas', 'spoilers_active', 'rounds'];
    private const SLOTS = ['team' => ['type', 'team', 'seed', 'wins'], 'bye' => ['type'], 'pending' => ['type', 'from_match', 'takes'], 'unknown' => ['type']];

    /** @return ?string what is wrong; null when it opens */
    public static function wrongInTable(mixed $body): ?string
    {
        $wrong = self::fields($body, self::TABLE, 'the table')
            ?? self::lists($body, ['provas', 'columns', 'rows']);
        if ($wrong !== null) {
            return $wrong;
        }
        if (!is_bool($body['spoilers_active'])) {
            return 'spoilers_active is not true or false';
        }
        if ($body['prova_state'] !== null) {
            $wrong = self::fields($body['prova_state'], ['prova_id', 'status', 'elapsed_ms', 'updated_at_ms'], 'prova_state');
        }
        if ($body['ranking'] !== null) {
            $wrong ??= self::fields($body['ranking'], ['by', 'order'], 'ranking');
        }
        foreach ($body['columns'] as $i => $column) {
            $wrong ??= self::fields($column, ['header', 'kind', 'ranking'], 'column ' . ($i + 1));
        }
        foreach ($body['rows'] as $i => $row) {
            $wrong ??= self::wrongInRow($row, count($body['columns']), 'row ' . ($i + 1));
        }
        return $wrong;
    }

    private static function wrongInRow(mixed $row, int $columns, string $name): ?string
    {
        $wrong = self::fields($row, ['position', 'team', 'cells'], $name)
            ?? self::fields($row['team'], ['number', 'name', 'school', 'state', 'disqualified'], 'the team of ' . $name);
        if ($wrong !== null) {
            return $wrong;
        }
        if ($row['position'] !== null && !is_int($row['position'])) {
            return 'the position of ' . $name . ' is not a whole number';
        }
        if (!is_array($row['cells']) || !array_is_list($row['cells']) || count($row['cells']) !== $columns) {
            return $name . ' has not one cell for each column';
        }
        foreach ($row['cells'] as $cell) {
            // Without "display" the record was made without display=1.
            $wrong ??= self::fields($cell, ['raw', 'display'], 'a cell of ' . $name);
        }
        return $wrong;
    }

    /** @return ?string what is wrong; null when it opens */
    public static function wrongInBracket(mixed $body): ?string
    {
        $wrong = self::fields($body, self::BRACKET, 'the bracket') ?? self::lists($body, ['provas', 'rounds']);
        if ($wrong !== null) {
            return $wrong;
        }
        foreach ($body['rounds'] as $round) {
            $wrong ??= self::fields($round, ['round', 'name', 'matches'], 'a round') ?? self::lists($round, ['matches']);
            foreach ($wrong === null ? $round['matches'] : [] as $match) {
                $wrong ??= self::fields($match, ['match_id', 'prova_id', 'best_of', 'slots', 'winner'], 'a match') ?? self::wrongInSlots($match['slots'], 'match ' . $match['match_id']);
            }
        }
        return $wrong;
    }

    private static function wrongInSlots(mixed $slots, string $name): ?string
    {
        if (!is_array($slots) || count($slots) !== 2) {
            return $name . ' has not two slots';
        }
        $wrong = null;
        foreach ($slots as $slot) {
            $fields = self::SLOTS[is_array($slot) && is_string($slot['type'] ?? null) ? $slot['type'] : ''] ?? null;
            $wrong ??= $fields === null ? 'a slot of ' . $name . ' is of no known type' : self::fields($slot, $fields, 'a slot of ' . $name);
            if ($wrong === null && $slot['type'] === 'team') {
                $wrong = self::fields($slot['team'], ['number', 'short_name', 'school_short'], 'a team of ' . $name);
            }
        }
        return $wrong;
    }

    /** @return ?string what is wrong with the categories, without "teams", which is not in the record */
    public static function wrongInCategories(mixed $categories): ?string
    {
        if (!is_array($categories) || !array_is_list($categories)) {
            return 'categorias is not a list';
        }
        $wrong = null;
        foreach ($categories as $i => $category) {
            $name = 'category ' . ($i + 1);
            $wrong ??= self::fields($category, ['config', 'headers', 'rows', 'error'], $name) ?? self::lists($category, ['headers', 'rows']);
            foreach ($wrong === null ? $category['rows'] : [] as $row) {
                $wrong ??= is_array($row) ? null : 'a row of ' . $name . ' is not one';
            }
        }
        return $wrong;
    }

    /** @param list<string> $expected */
    private static function fields(mixed $value, array $expected, string $name): ?string
    {
        if (!is_array($value)) {
            return $name . ' is not an object';
        }
        $missing = array_diff($expected, array_map('strval', array_keys($value)));
        $unknown = array_diff(array_map('strval', array_keys($value)), $expected);
        return match (true) {
            $missing !== [] => $name . ' has no ' . implode(', ', $missing),
            $unknown !== [] => $name . ' has a field that format 1 does not: ' . implode(', ', $unknown),
            default => null,
        };
    }

    /** @param list<string> $fields */
    private static function lists(array $value, array $fields): ?string
    {
        foreach ($fields as $field) {
            if (!is_array($value[$field]) || !array_is_list($value[$field])) {
                return $field . ' is not a list';
            }
        }
        return null;
    }
}
