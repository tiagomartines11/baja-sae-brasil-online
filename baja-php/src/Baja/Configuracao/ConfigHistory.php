<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/**
 * Who changed each config, when, why and what: the table config_historico.
 * The links of an event keep their history here too (Baja\EventLinks\LinkStore);
 * addLine(), linesOf() and textsOf() are for what is not a config.
 *
 * Only the new editors write here. An old page, the lap counting and the
 * brackets change configs without a line; changedElsewhere() notices that
 * somebody did, by comparing what is stored now with what the last line left.
 */
final class ConfigHistory
{
    public const CREATED = 'criar';
    public const COPIED = 'copiar';
    public const SAVED = 'salvar';
    public const RESTORED = 'restaurar';

    /** Lines listed for one config. Nobody scrolls through more. */
    private const MOST_LINES = 200;

    /**
     * Adds a line. Call it in the transaction that stores the config.
     *
     * @param ?string $reason null today. Lines from before BAJAAPP-160 say why a finished event was changed
     * @param ?string $origin what it was copied from, or the backup put back
     */
    public static function add(string $action, string $user, ?string $reason, ?string $origin, ?StoredConfig $before, StoredConfig $after): void
    {
        $config = $after->config;
        self::addLine(
            $config->kind->value, $config->eventId, $config->id, $action, $user, $reason, $origin,
            $before === null ? null : self::pack($before->config), self::pack($config), $before?->version, $after->version
        );
    }

    /**
     * @param ?string $before what it was, as JSON text; null when it did not exist
     */
    public static function addLine(string $kind, string $eventId, string $id, string $action, string $user, ?string $reason, ?string $origin, ?string $before, string $after, ?string $versionBefore, string $versionAfter): void
    {
        ConfigStore::connection()
            ->prepare('INSERT INTO config_historico (evento_id, tipo, config_id, acao, user, motivo, origem, antes, depois, versao_antes, versao_depois) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$eventId, $kind, $id, $action, $user, $reason, $origin, $before, $after, $versionBefore, $versionAfter]);
    }

    /**
     * The lines of a config, the newest first, without the configs themselves.
     *
     * @return list<array{id: int, action: string, username: string, at: string, reason: ?string, origin: ?string, changed_elsewhere: bool}>
     *         changed_elsewhere: between the line before and this one, somebody changed it outside the editors
     */
    public static function lines(ConfigKind $kind, string $eventId, string $id): array
    {
        return self::linesOf($kind->value, $eventId, $id);
    }

    /** @return list<array<string, mixed>> as lines() */
    public static function linesOf(string $kind, string $eventId, string $id): array
    {
        $statement = ConfigStore::connection()->prepare(
            'SELECT historico_id, acao, user, quando, motivo, origem, versao_antes, versao_depois FROM config_historico
             WHERE evento_id = ? AND tipo = ? AND config_id = ? ORDER BY historico_id DESC LIMIT ' . self::MOST_LINES
        );
        $statement->execute([$eventId, $kind, $id]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        $lines = [];
        foreach ($rows as $index => $row) {
            $previous = $rows[$index + 1] ?? null;
            $lines[] = [
                'id' => (int) $row['historico_id'],
                'action' => $row['acao'],
                'username' => $row['user'],
                'at' => $row['quando'],
                'reason' => $row['motivo'],
                'origin' => $row['origem'],
                'changed_elsewhere' => $previous !== null && $row['versao_antes'] !== null && $previous['versao_depois'] !== $row['versao_antes'],
            ];
        }
        return $lines;
    }

    /** Whether the stored config is not the one the last line left. False when it has no line yet. */
    public static function changedElsewhere(StoredConfig $stored): bool
    {
        $last = self::last($stored->config);
        return $last !== null && $last['versao_depois'] !== $stored->version;
    }

    /**
     * Who left the config as it is now.
     *
     * @return ?array{by: string, at: string} null when it was not one of the new editors
     */
    public static function whoLeft(StoredConfig $stored): ?array
    {
        $last = self::last($stored->config);
        return $last !== null && $last['versao_depois'] === $stored->version ? ['by' => $last['user'], 'at' => $last['quando']] : null;
    }

    /**
     * One line's config before and after it, as text.
     *
     * @return ?array{before: ?Draft, after: Draft} null when the config has no such line
     */
    public static function versions(ConfigKind $kind, string $eventId, string $id, int $lineId): ?array
    {
        $texts = self::textsOf($kind->value, $eventId, $id, $lineId);
        if ($texts === null) {
            return null;
        }
        $unpack = static function (string $packed) use ($kind, $eventId, $id): Draft {
            $json = JsonText::read($packed);
            $config = (string) $json->slice(['config']);
            return new Draft($kind, $eventId, $id, $json->value->name, $json->value->provas, $config === 'null' ? '' : $config);
        };
        return ['before' => $texts['before'] === null ? null : $unpack($texts['before']), 'after' => $unpack($texts['after'])];
    }

    /** @return ?array{before: ?string, after: string} what one line keeps, as JSON text; null when there is no such line */
    public static function textsOf(string $kind, string $eventId, string $id, int $lineId): ?array
    {
        $statement = ConfigStore::connection()->prepare(
            'SELECT CAST(antes AS CHAR) AS antes, CAST(depois AS CHAR) AS depois FROM config_historico WHERE historico_id = ? AND evento_id = ? AND tipo = ? AND config_id = ?'
        );
        $statement->execute([$lineId, $eventId, $kind, $id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : ['before' => $row['antes'], 'after' => (string) $row['depois']];
    }

    /** @return ?array{user: string, quando: string, versao_depois: string} */
    private static function last(Draft $config): ?array
    {
        $statement = ConfigStore::connection()->prepare(
            'SELECT user, quando, versao_depois FROM config_historico WHERE evento_id = ? AND tipo = ? AND config_id = ? ORDER BY historico_id DESC LIMIT 1'
        );
        $statement->execute([$config->eventId, $config->kind->value, $config->id]);
        return $statement->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** The config's own text goes in as it is, so nothing in it changes. */
    private static function pack(Draft $config): string
    {
        return '{"name": ' . json_encode($config->name, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            . ', "provas": ' . json_encode($config->provas, JSON_THROW_ON_ERROR)
            . ', "config": ' . ($config->json->isBlank() ? 'null' : $config->json->text) . '}';
    }
}
