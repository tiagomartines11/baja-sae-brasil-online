<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use InvalidArgumentException;
use LogicException;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The saved results: the only code that touches the resultado_oficial tables
 * (docs/resultado-oficial.md). A version is added and read, never changed.
 */
final class OfficialResults
{
    private const LONGEST_REASON = 500;

    public function __construct(private readonly ConnectionInterface $con)
    {
    }

    public static function forApp(): self
    {
        return new self(Propel::getWriteConnection('resultados'));
    }

    /**
     * Adds the event's next version. Call it in the transaction that built the
     * items (FrozenView) and, when the event ends with it, marks it ended.
     *
     * @param array<string, Item> $items Picture::$items
     * @param list<string> $warnings
     * @return int its number
     */
    public function add(
        string $eventId,
        VersionKind $kind,
        string $user,
        string $origin,
        array $items,
        int $nowMs,
        ?string $reason = null,
        array $warnings = [],
        ?string $codeVersion = null,
        ?string $formulaEngine = null,
    ): int {
        if (!$this->con->inTransaction()) {
            throw new LogicException('All of a version is saved, or none of it: open a transaction.');
        }
        if ($items === []) {
            throw new InvalidArgumentException('An event without results has no version.');
        }
        if ($reason !== null && mb_strlen($reason) > self::LONGEST_REASON) {
            throw new InvalidArgumentException('The reason has more than ' . self::LONGEST_REASON . ' characters.');
        }
        // Without a lock: with one, two events that get their first version at
        // the same time block each other. If somebody else has just saved this
        // version, the key (evento_id, versao) refuses this one.
        $last = $this->rows('SELECT versao, assinatura FROM resultado_oficial WHERE evento_id = ? ORDER BY versao DESC LIMIT 1', [$eventId])[0] ?? null;
        $version = new Version($eventId, (int) ($last['versao'] ?? 0) + 1, $kind, $user, $reason, $origin, $nowMs, $codeVersion, $formulaEngine, $warnings, $items);

        $this->run(
            'INSERT INTO resultado_oficial (evento_id, versao, tipo, motivo, usuario, criado_em_ms, origem, codigo_versao, motor_formulas, avisos, assinatura)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $eventId, $version->number, $kind->value, $reason, $user, $nowMs, $origin, $codeVersion, $formulaEngine,
                $warnings === [] ? null : json_encode($warnings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $version->signatureAfter($last['assinatura'] ?? null),
            ]
        );
        $id = (int) $this->con->lastInsertId();
        foreach ($items as $item) {
            $this->run(
                'INSERT INTO resultado_oficial_item (oficial_id, tipo, item_id, nome, formato, corpo, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $item->kind->value, $item->id, $item->name, $item->format, $item->text, $item->sha256()]
            );
            foreach (array_chunk(Placings::of($item), 200) as $rows) {
                $values = [];
                foreach ($rows as $row) {
                    array_push($values, $id, $item->id, $row['linha'], $eventId, $row['equipe_id'], $row['posicao'], $row['valor'] === null ? null : json_encode($row['valor'])); // PDO would round it
                }
                $this->run(
                    'INSERT INTO resultado_oficial_linha (oficial_id, resultado_id, linha, evento_id, equipe_id, posicao, valor) VALUES '
                        . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?)')),
                    $values
                );
            }
        }
        return $version->number;
    }

    /** The version in force; null when the event has none. */
    public function latest(string $eventId): ?Version
    {
        $row = $this->rows('SELECT * FROM resultado_oficial WHERE evento_id = ? ORDER BY versao DESC LIMIT 1', [$eventId])[0] ?? null;
        return $row === null ? null : $this->version($row);
    }

    /**
     * What every version of the event says of one item, the oldest first,
     * without opening its texts. Where a version does not have it, the
     * item's columns are null.
     *
     * @return list<array{oficial_id: int, versao: int, criado_em_ms: int, item_id: ?string, formato: ?int, sha256: ?string}>
     */
    public function versionsOf(string $eventId, ItemKind $kind, string $id): array
    {
        return $this->rows(
            'SELECT v.oficial_id, v.versao, v.criado_em_ms, i.item_id, i.formato, i.sha256
             FROM resultado_oficial v LEFT JOIN resultado_oficial_item i ON i.oficial_id = v.oficial_id AND i.tipo = ? AND i.item_id = ?
             WHERE v.evento_id = ? ORDER BY v.versao',
            [$kind->value, $id, $eventId]
        );
    }

    /** One item of a version that has it. */
    public function item(int $officialId, ItemKind $kind, string $id): Item
    {
        return self::itemOf($this->rows('SELECT * FROM resultado_oficial_item WHERE oficial_id = ? AND tipo = ? AND item_id = ?', [$officialId, $kind->value, $id])[0]);
    }

    /**
     * What is wrong with the event's saved versions, in words: a text, a
     * version or an index row that is not as it was saved. Empty when all are.
     *
     * @return list<string>
     */
    public function alterations(string $eventId): array
    {
        $wrong = [];
        $before = null;
        $expected = 1;
        foreach ($this->rows('SELECT * FROM resultado_oficial WHERE evento_id = ? ORDER BY versao', [$eventId]) as $row) {
            $name = 'version ' . $row['versao'];
            if ((int) $row['versao'] !== $expected) {
                $wrong[] = 'version ' . $expected . ' is missing';
            }
            $id = (int) $row['oficial_id'];
            $version = $this->version($row);
            $textsAreWhole = true;
            foreach ($this->rows('SELECT tipo, item_id, sha256 FROM resultado_oficial_item WHERE oficial_id = ? ORDER BY tipo, item_id', [$id]) as $item) {
                $key = $item['tipo'] . '/' . $item['item_id'];
                if ($version->items[$key]->sha256() !== $item['sha256']) {
                    $wrong[] = $name . ': the text of ' . $key . ' is not the one that was saved';
                    $textsAreWhole = false;
                }
            }
            if ($version->signatureAfter($before) !== $version->signature) {
                $wrong[] = $name . ': it, one of its texts or the version before was changed';
            }
            // An altered text may not even be JSON any more.
            if ($textsAreWhole && !$this->placingsMatch($id, $version)) {
                $wrong[] = $name . ': the placings (resultado_oficial_linha) are not those of its tables';
            }
            $before = $version->signature;
            $expected = $version->number + 1;
        }
        return $wrong;
    }

    /** For Evento\EventDeletion only: the database refuses to delete an event that has versions. */
    public function deleteAll(string $eventId): void
    {
        $this->run('DELETE FROM resultado_oficial WHERE evento_id = ?', [$eventId]); // the rest goes with it
    }

    private function placingsMatch(int $id, Version $version): bool
    {
        $expected = [];
        foreach ($version->items as $item) {
            foreach (Placings::of($item) as $row) {
                $expected[] = [$item->id, $row['linha'], $version->eventId, $row['equipe_id'], $row['posicao'], $row['valor']];
            }
        }
        $stored = array_map(static fn(array $row): array => [
            $row['resultado_id'], (int) $row['linha'], $row['evento_id'], (int) $row['equipe_id'],
            $row['posicao'] === null ? null : (int) $row['posicao'], $row['valor'] === null ? null : (float) $row['valor'],
        ], $this->rows('SELECT * FROM resultado_oficial_linha WHERE oficial_id = ?', [$id]));
        sort($expected);
        sort($stored);
        return $expected === $stored;
    }

    /** @param array<string, mixed> $row of resultado_oficial */
    private function version(array $row): Version
    {
        $items = [];
        foreach ($this->rows('SELECT * FROM resultado_oficial_item WHERE oficial_id = ? ORDER BY tipo, item_id', [$row['oficial_id']]) as $item) {
            $item = self::itemOf($item);
            $items[$item->key()] = $item;
        }
        return new Version(
            $row['evento_id'],
            (int) $row['versao'],
            VersionKind::from($row['tipo']),
            $row['usuario'],
            $row['motivo'],
            $row['origem'],
            (int) $row['criado_em_ms'],
            $row['codigo_versao'],
            $row['motor_formulas'],
            json_decode($row['avisos'] ?? '[]', true, 512, JSON_THROW_ON_ERROR),
            $items,
            $row['assinatura'],
        );
    }

    /** @param array<string, mixed> $row of resultado_oficial_item */
    private static function itemOf(array $row): Item
    {
        return new Item(ItemKind::from($row['tipo']), $row['item_id'], $row['nome'], (int) $row['formato'], $row['corpo']);
    }

    /** @param list<mixed> $values */
    private function run(string $sql, array $values): void
    {
        $this->con->prepare($sql)->execute($values);
    }

    /**
     * @param list<mixed> $values
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $values): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
