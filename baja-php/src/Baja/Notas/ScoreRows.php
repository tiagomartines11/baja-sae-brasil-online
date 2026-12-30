<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Evento\EventLock;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Reads and writes the scores PEOPLE save, each write with the car's next
 * version (BAJAAPP-136, docs/notas.md).
 *
 * The version is what tells a judge that somebody else saved the car since
 * they opened it. It counts the saves made by a person: working the points
 * out, the lap counting and the spreadsheet write the same rows without
 * changing it. A deleted score has no row, so its version is kept in
 * nota_apagada, and the numbers go on from there: a form opened before the
 * deletion can never match a score typed after it.
 *
 * Plain SQL and not Propel objects, because the check and the write have to
 * be one step in the database.
 */
final class ScoreRows
{
    /** Tries of a step that met somebody else's at the same instant. */
    private const TRIES = 10;

    /**
     * Runs $work in one transaction: what it reads with $lock stays as it
     * was read until it has written. When two people write the same car at
     * the same instant, the second one's $work is run again from the start,
     * and then sees what the first one stored.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function step(callable $work): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return Propel::getWriteConnection('resultados')->transaction($work);
            } catch (Throwable $error) {
                if ($try === self::TRIES || !($error instanceof RowMoved || self::isDeadlock($error))) {
                    throw $error;
                }
                usleep(random_int(1, 10) * 1000 * $try);
            }
        }
    }

    /**
     * @param bool $lock true inside step(), when the row is going to be written
     */
    public static function read(string $eventId, string $provaId, int $car, bool $lock = false): ScoreRow
    {
        $key = [$eventId, $provaId, $car];
        $sql = 'SELECT dados, versao FROM input WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?';
        $row = self::fetch($sql, $key);
        if ($row !== null && $lock) {
            // Locked only when there is one. Locking a row that does not exist
            // locks the gap around it, and judges giving their first scores to
            // different cars would block one another. For those, write() relies
            // on the table's key, which lets only one in.
            $row = self::fetch($sql . ' FOR UPDATE', $key);
        }
        $rowVersion = (int) ($row[1] ?? 0);
        // A row with version 0 may have been made by the lap counting after
        // the score was deleted.
        $version = $rowVersion > 0 ? $rowVersion
            : (int) (self::fetch('SELECT versao FROM nota_apagada WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?', $key)[0] ?? 0);
        return new ScoreRow($eventId, $provaId, $car, $row !== null, (array) json_decode((string) ($row[0] ?? ''), true), $version, $rowVersion);
    }

    /**
     * Stores the car's values, all of them, as its next version.
     *
     * @param ScoreRow $read what this change was based on, read in the same step()
     * @param array<string, mixed> $values
     */
    public static function write(ScoreRow $read, array $values): void
    {
        EventLock::hold($read->eventId);
        $key = [$read->eventId, $read->provaId, $read->car];
        $json = (string) json_encode($values);
        if ($read->exists) {
            $written = self::execute(
                'UPDATE input SET dados = ?, versao = ? WHERE evento_id = ? AND prova_id = ? AND equipe_id = ? AND versao = ?',
                [$json, $read->version + 1, ...$key, $read->rowVersion]
            );
        } else {
            try {
                $written = self::execute(
                    'INSERT INTO input (evento_id, prova_id, equipe_id, dados, versao)
                     SELECT ?, ?, ?, CAST(? AS JSON), ? FROM DUAL
                      WHERE COALESCE((SELECT versao FROM nota_apagada WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?), 0) = ?',
                    [...$key, $json, $read->version + 1, ...$key, $read->version]
                );
            } catch (Throwable $error) {
                throw self::isDuplicateKey($error) ? new RowMoved() : $error;  // the table's key let another first score in
            }
        }
        if ($written !== 1) {
            throw new RowMoved();
        }
    }

    /** Removes the car's score. Its version goes on in nota_apagada. */
    public static function delete(ScoreRow $read): void
    {
        EventLock::hold($read->eventId);
        $key = [$read->eventId, $read->provaId, $read->car];
        if (self::execute('DELETE FROM input WHERE evento_id = ? AND prova_id = ? AND equipe_id = ? AND versao = ?', [...$key, $read->rowVersion]) !== 1) {
            throw new RowMoved();
        }
        self::execute(
            'INSERT INTO nota_apagada (evento_id, prova_id, equipe_id, versao) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE versao = ?',
            [...$key, $read->version + 1, $read->version + 1]
        );
    }

    /** Removes every score of the prova, as the spreadsheet's "truncate" does, keeping the versions. */
    public static function deleteAll(string $eventId, string $provaId): void
    {
        self::step(function () use ($eventId, $provaId): void {
            EventLock::hold($eventId);
            self::execute(
                'INSERT INTO nota_apagada (evento_id, prova_id, equipe_id, versao)
                 SELECT evento_id, prova_id, equipe_id, input.versao + 1 FROM input WHERE evento_id = ? AND prova_id = ?
                 ON DUPLICATE KEY UPDATE versao = GREATEST(nota_apagada.versao, input.versao) + 1',
                [$eventId, $provaId]
            );
            self::execute('DELETE FROM input WHERE evento_id = ? AND prova_id = ?', [$eventId, $provaId]);
        });
    }

    /** @return list<mixed>|null the first row */
    private static function fetch(string $sql, array $params): ?array
    {
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetchAll(\PDO::FETCH_NUM)[0] ?? null;
        return $row;
    }

    private static function execute(string $sql, array $params): int
    {
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    /** MySQL chose this transaction to give way (1213), or it waited too long (1205). */
    private static function isDeadlock(Throwable $error): bool
    {
        return in_array(self::mysqlError($error), [1213, 1205], true);
    }

    public static function isDuplicateKey(Throwable $error): bool
    {
        return self::mysqlError($error) === 1062;
    }

    private static function mysqlError(Throwable $error): ?int
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
                return (int) $e->errorInfo[1];
            }
        }
        return null;
    }
}
