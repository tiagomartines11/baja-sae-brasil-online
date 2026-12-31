<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

use PDO;
use Propel\Runtime\Propel;

/**
 * A digest of every row an event's result is made of, so that whoever worked
 * the result out can tell whether something was saved meanwhile. The laps are
 * not here: Races knows when those changed.
 */
final class EventDigest
{
    private const TABLES = ['evento', 'equipe', 'prova', 'input', 'recalculo', 'resultado', 'premiacao', 'tournament'];

    /** What the transaction sees: in FrozenView, the event at its instant. */
    public static function ofTheInstant(string $eventId): string
    {
        return self::digest($eventId, '');
    }

    /**
     * What is stored now, also in the middle of FrozenView: MySQL gives a read
     * that locks the newest rows. Call it holding the event's row for writing,
     * or somebody may be saving at this moment.
     */
    public static function ofNow(string $eventId): string
    {
        return self::digest($eventId, ' FOR SHARE');
    }

    private static function digest(string $eventId, string $lock): string
    {
        $connection = Propel::getWriteConnection('resultados');
        $hash = hash_init('sha256');
        foreach (self::TABLES as $table) {
            $statement = $connection->prepare('SELECT * FROM ' . $table . ' WHERE evento_id = ?' . $lock);
            $statement->execute([$eventId]);
            $rows = array_map(static fn(array $row): string => serialize($row), $statement->fetchAll(PDO::FETCH_NUM));
            sort($rows, SORT_STRING);
            hash_update($hash, serialize([$table, $rows]));
        }
        return hash_final($hash);
    }
}
