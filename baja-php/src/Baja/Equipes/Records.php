<?php
declare(strict_types=1);

namespace Baja\Equipes;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Reads and writes one school, campus or team, as a list of fields
 * (Kind::columns()). No rule is checked here: that is Schools and Teams.
 */
final class Records
{
    public static function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection('resultados');
    }

    /**
     * @param list<mixed> $values
     * @return list<array<string, mixed>>
     */
    public static function rows(string $sql, array $values = []): array
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?array<string, mixed> null when there is none with this id */
    public static function find(Kind $kind, int $id): ?array
    {
        $rows = self::rows("SELECT * FROM {$kind->table()} WHERE {$kind->idColumn()} = ?", [$id]);
        return $rows === [] ? null : self::fromRow($kind, $rows[0]);
    }

    /**
     * The same, and nobody else can change the record until the transaction
     * ends. "FOR UPDATE" also reads what is stored at this moment; find() may
     * answer with what it was when the transaction started.
     *
     * @return ?array<string, mixed>
     */
    public static function locked(Kind $kind, int $id): ?array
    {
        $rows = self::rows("SELECT * FROM {$kind->table()} WHERE {$kind->idColumn()} = ? FOR UPDATE", [$id]);
        return $rows === [] ? null : self::fromRow($kind, $rows[0]);
    }

    /** @param array<string, mixed> $fields */
    public static function insert(Kind $kind, array $fields): int
    {
        $columns = array_map(static fn(string $field): string => $kind->columns()[$field], array_keys($fields));
        $places = implode(', ', array_fill(0, count($columns), '?'));
        self::rowsChanged('INSERT INTO ' . $kind->table() . ' (' . implode(', ', $columns) . ") VALUES ($places)", array_map(self::toColumn(...), array_values($fields)));
        return (int) self::connection()->lastInsertId();
    }

    /** @param array<string, mixed> $fields */
    public static function update(Kind $kind, int $id, array $fields): void
    {
        $sets = implode(', ', array_map(static fn(string $field): string => $kind->columns()[$field] . ' = ?', array_keys($fields)));
        self::rowsChanged("UPDATE {$kind->table()} SET $sets WHERE {$kind->idColumn()} = ?", [...array_map(self::toColumn(...), array_values($fields)), $id]);
    }

    public static function delete(Kind $kind, int $id): void
    {
        self::rowsChanged("DELETE FROM {$kind->table()} WHERE {$kind->idColumn()} = ?", [$id]);
    }

    /**
     * How many rows it changed.
     *
     * @param list<mixed> $values
     */
    public static function rowsChanged(string $sql, array $values): int
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($values);
        return $statement->rowCount();
    }

    /**
     * A mark of these exact contents. A screen gets it with the record and
     * sends it back with the save: when it is no longer the stored record's,
     * somebody else saved in between.
     *
     * @param array<string, mixed> $fields
     */
    public static function version(array $fields): string
    {
        return substr(hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function fromRow(Kind $kind, array $row): array
    {
        $fields = [];
        foreach ($kind->columns() as $field => $column) {
            $value = $row[$column];
            $fields[$field] = match ($field) {
                'active', 'present', 'disqualified' => (bool) $value,
                'school_id', 'campus_id' => (int) $value,
                'founded', 'team_id' => $value === null ? null : (int) $value,
                // Always every network, in our order: MySQL keeps an order of its own.
                'social' => array_merge(array_fill_keys(Fields::NETWORKS, null), array_intersect_key(json_decode($value ?? '{}', true, flags: JSON_THROW_ON_ERROR), array_flip(Fields::NETWORKS))),
                // The old pages stored an empty text where nothing was typed.
                default => $kind === Kind::CAR && $value === '' ? null : $value,
            };
        }
        return $fields;
    }

    private static function toColumn(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_filter($value, static fn(?string $address): bool => $address !== null);
            return $value === [] ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        return is_bool($value) ? (int) $value : $value;
    }
}
