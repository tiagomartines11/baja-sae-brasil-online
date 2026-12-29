<?php
declare(strict_types=1);

namespace Baja\EventLinks;

use Baja\Configuracao\ConfigHistory;
use Baja\Configuracao\ConfigStore;
use Baja\Notas\ScoreRows;

/**
 * Reads and changes the links of an event: the table evento_link. Every change
 * has a line in the history, the same table as the configs' (config_historico,
 * with "links" as its kind).
 *
 * Who may do it is the caller's to check.
 */
final class LinkStore
{
    public const SAVED = 'saved';
    public const UNCHANGED = 'unchanged';
    public const CONFLICT = 'conflict';

    private const KIND = 'links';
    private const COPIED = 'copiar';
    private const CHECKED = 'conferir';
    private const IMPORTED = 'importar';

    public static function read(string $eventId): LinkList
    {
        $statement = ConfigStore::connection()->prepare('SELECT secao, nome, endereco, visivel, copiado_de FROM evento_link WHERE evento_id = ? ORDER BY ordem, link_id');
        $statement->execute([$eventId]);
        $links = [];
        $copiedFrom = null;
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $links[] = new Link(Section::from($row['secao']), $row['nome'], $row['endereco'], (bool) $row['visivel']);
            $copiedFrom ??= $row['copiado_de'];
        }
        return new LinkList($links, $copiedFrom);
    }

    /**
     * Stores the whole list over the one that is there. Whoever saves has
     * checked it, so it no longer counts as copied from another event.
     *
     * @param string $openedVersion LinkList::$version when the screen was opened
     * @return array{0: string, 1: LinkList} what became of it, and what is stored now
     */
    public static function save(string $eventId, LinkList $new, string $openedVersion, string $user): array
    {
        return self::locked($eventId, static function () use ($eventId, $new, $openedVersion, $user): array {
            $stored = self::read($eventId);
            $isTheSame = $new->hasTheSameLinksAs($stored);
            if ($isTheSame && $stored->copiedFrom === null) {
                return [self::UNCHANGED, $stored];
            }
            if ($stored->version !== $openedVersion) {
                return [self::CONFLICT, $stored];
            }
            $checked = new LinkList($new->links);
            self::write($eventId, $checked, $isTheSame ? self::CHECKED : ConfigHistory::SAVED, $user, null, $stored);
            return [self::SAVED, $checked];
        });
    }

    /** For a new event made from another one. Its links wait for somebody to check them. */
    public static function copy(string $fromEventId, string $toEventId, string $user): void
    {
        self::locked($toEventId, static function () use ($fromEventId, $toEventId, $user): void {
            $source = self::read($fromEventId);
            if ($source->links !== []) {
                self::write($toEventId, new LinkList($source->links, $fromEventId), self::COPIED, $user, $fromEventId, null);
            }
        });
    }

    /**
     * Puts in the links that were in the event's menu. Only into an event that
     * never had any here, so a second run changes nothing, not even where
     * somebody has deleted them since.
     *
     * @param list<Link> $links
     * @return bool whether they were stored
     */
    public static function import(string $eventId, array $links, string $user): bool
    {
        return self::locked($eventId, static function () use ($eventId, $links, $user): bool {
            if ($links === [] || self::wasEverUsed($eventId)) {
                return false;
            }
            self::write($eventId, new LinkList($links), self::IMPORTED, $user, 'menu', null);
            return true;
        });
    }

    public static function wasEverUsed(string $eventId): bool
    {
        return self::read($eventId)->links !== [] || self::history($eventId) !== [];
    }

    /** @return list<array<string, mixed>> as ConfigHistory::lines() */
    public static function history(string $eventId): array
    {
        return ConfigHistory::linesOf(self::KIND, $eventId, '');
    }

    /** @return ?array{by: string, at: string} */
    public static function whoSavedLast(string $eventId): ?array
    {
        $last = self::history($eventId)[0] ?? null;
        return $last === null ? null : ['by' => $last['username'], 'at' => $last['at']];
    }

    /** @return ?array{before: ?array<string, mixed>, after: array<string, mixed>} what one line changed; null when there is no such line */
    public static function change(string $eventId, int $lineId): ?array
    {
        $texts = ConfigHistory::textsOf(self::KIND, $eventId, '', $lineId);
        if ($texts === null) {
            return null;
        }
        // MySQL keeps the keys in an order of its own.
        $list = static fn(string $json): array => (static fn(array $list): array => [
            'links' => array_map(static fn(array $link): array => ['section' => $link['section'], 'name' => $link['name'], 'address' => $link['address'], 'visible' => $link['visible']], $list['links']),
            'copied_from' => $list['copied_from'],
        ])(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        return ['before' => $texts['before'] === null ? null : $list($texts['before']), 'after' => $list($texts['after'])];
    }

    /**
     * One change of an event's links at a time.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function locked(string $eventId, callable $work): mixed
    {
        return ScoreRows::step(static function () use ($eventId, $work): mixed {
            ConfigStore::connection()->prepare('SELECT evento_id FROM evento WHERE evento_id = ? FOR UPDATE')->execute([$eventId]);
            return $work();
        });
    }

    private static function write(string $eventId, LinkList $list, string $action, string $user, ?string $origin, ?LinkList $before): void
    {
        $connection = ConfigStore::connection();
        $connection->prepare('DELETE FROM evento_link WHERE evento_id = ?')->execute([$eventId]);
        $insert = $connection->prepare('INSERT INTO evento_link (evento_id, secao, ordem, nome, endereco, visivel, copiado_de) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($list->links as $place => $link) {
            $insert->execute([$eventId, $link->section->value, $place, $link->name, $link->address, (int) $link->visible, $list->copiedFrom]);
        }
        ConfigHistory::addLine(self::KIND, $eventId, '', $action, $user, null, $origin, $before?->json(), $list->json(), $before?->version, $list->version);
    }
}
