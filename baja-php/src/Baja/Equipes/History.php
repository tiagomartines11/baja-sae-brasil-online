<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * Who changed a school, a campus, a team or a car, and when: the table
 * equipe_historico. Lines are only added, in the transaction of the change.
 */
final class History
{
    public const CREATED = 'criar';
    public const SAVED = 'salvar';
    public const DELETED = 'apagar';
    public const LINKED = 'vincular';
    public const UNLINKED = 'desvincular';
    public const IMPORTED = 'importar';

    /** Lines shown for one team. Nobody scrolls through more. */
    private const MOST_LINES = 200;

    /**
     * @param ?array<string, mixed> $before null when it did not exist
     * @param ?array<string, mixed> $after null when it is gone
     * @param ?string $reason asked when a car of a finished event changes
     */
    public static function add(Kind $kind, int|string $id, ?int $teamId, string $action, string $user, ?array $before, ?array $after, ?string $reason = null): void
    {
        $json = static fn(?array $fields): ?string => $fields === null ? null : json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Records::rowsChanged(
            'INSERT INTO equipe_historico (tipo, registro_id, equipe_permanente_id, acao, user, antes, depois, motivo) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$kind->value, (string) $id, $teamId, $action, $user, $json($before), $json($after), $reason]
        );
    }

    /** How a car is named in the history: "26BR/25". */
    public static function carId(string $eventId, int $car): string
    {
        return "$eventId/$car";
    }

    /** @return ?array{by: string, at: string} who changed this record last */
    public static function last(Kind $kind, int|string $id): ?array
    {
        $rows = Records::rows('SELECT user, quando FROM equipe_historico WHERE tipo = ? AND registro_id = ? ORDER BY historico_id DESC LIMIT 1', [$kind->value, (string) $id]);
        return $rows === [] ? null : ['by' => $rows[0]['user'], 'at' => $rows[0]['quando']];
    }

    /**
     * What happened to a team and to its cars, the newest first.
     *
     * @return list<array{id: int, action: string, username: string, at: string, car: ?string, changes: list<array{field: string, before: ?string, after: ?string}>}>
     */
    public static function ofTeam(int $teamId): array
    {
        $rows = Records::rows(
            'SELECT historico_id, tipo, registro_id, acao, user, quando, CAST(antes AS CHAR) AS antes, CAST(depois AS CHAR) AS depois
             FROM equipe_historico WHERE equipe_permanente_id = ? ORDER BY historico_id DESC LIMIT ' . self::MOST_LINES,
            [$teamId]
        );
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['historico_id'],
            'action' => $row['acao'],
            'username' => $row['user'],
            'at' => $row['quando'],
            'car' => $row['tipo'] === Kind::CAR->value ? $row['registro_id'] : null,
            'changes' => $row['acao'] === self::SAVED ? self::changes(Kind::TEAM, json_decode($row['antes'], true), json_decode($row['depois'], true)) : [],
        ], $rows);
    }

    /**
     * What happened to a car, the newest first: its data, and the team it was
     * linked to. A car that was deleted and added again has both lives here.
     *
     * @return list<array<string, mixed>> schema CarHistoryLine
     */
    public static function ofCar(string $eventId, int $car): array
    {
        $rows = Records::rows(
            'SELECT historico_id, acao, user, quando, motivo, CAST(antes AS CHAR) AS antes, CAST(depois AS CHAR) AS depois
             FROM equipe_historico WHERE tipo = ? AND registro_id = ? ORDER BY historico_id DESC LIMIT ' . self::MOST_LINES,
            [Kind::CAR->value, self::carId($eventId, $car)]
        );
        return array_map(static function (array $row): array {
            [$before, $after] = [json_decode($row['antes'] ?? 'null', true), json_decode($row['depois'] ?? 'null', true)];
            return [
                'id' => (int) $row['historico_id'],
                'action' => $row['acao'],
                'username' => $row['user'],
                'at' => $row['quando'],
                'reason' => $row['motivo'],
                // As it was called then. Only in the lines about the link.
                'team' => ($after ?? $before)['team_name'] ?? null,
                'changes' => $row['acao'] === self::SAVED ? self::changes(Kind::CAR, $before, $after) : [],
            ];
        }, $rows);
    }

    /**
     * The fields that differ, as texts.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<array{field: string, before: ?string, after: ?string}>
     */
    public static function changes(Kind $kind, array $before, array $after): array
    {
        $changes = [];
        foreach (array_keys($kind->columns()) as $field) {
            [$was, $is] = [$before[$field] ?? null, $after[$field] ?? null];
            // For "social", not "!==": MySQL keeps its keys in an order of its own.
            if (is_array($was) && is_array($is) ? $was != $is : $was !== $is) {
                $changes[] = ['field' => $field, 'before' => self::text($was), 'after' => self::text($is)];
            }
        }
        return $changes;
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'sim' : 'não',
            is_array($value) => implode(' ', array_filter($value)) ?: null,
            default => (string) $value,
        };
    }
}
