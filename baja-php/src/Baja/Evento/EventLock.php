<?php
declare(strict_types=1);

namespace Baja\Evento;

use Propel\Runtime\Propel;

/**
 * May this event be changed? The one place that decides (BAJAAPP-160,
 * docs/evento.md, "Depois do fim").
 *
 * After an event ends, its scores, configurations, cars, brackets, lap count,
 * queues, timers and own details don't change any more. EVERYTHING that writes
 * to one of those tables asks here first, inside the transaction that writes:
 *
 *   - the Propel classes do it by themselves (HeldByItsEvent, and Evento);
 *   - whoever writes with plain SQL calls hold() or holdSource().
 *
 * hold() keeps the event's row locked for reading until the transaction is
 * over, and ending the event writes that row. So nobody can write between the
 * question and the end: either the write is in before the event ends, or it is
 * refused. Any number of writers hold it at the same time.
 *
 * tests/Evento/WritersListTest.php reads the source and fails when a file
 * writes to one of those tables and is not on its list.
 */
final class EventLock
{
    /** Tables whose rows belong to an event and may not change after its end. */
    public const TABLES = [
        'equipe', 'input', 'nota_apagada', 'recalculo', 'prova', 'resultado', 'premiacao', 'tournament',
        'timer', 'fila', 'senha', 'fila_historico',
        'contagem_fonte', 'contagem_fonte_usuario', 'contagem_dispositivo', 'contagem_passagem',
        'contagem_ocorrencia', 'contagem_decisao', 'contagem_volta', 'contagem_total',
    ];

    /**
     * Call it in the transaction that writes, before writing.
     *
     * @throws EventLocked when the event has ended
     */
    public static function hold(string $eventId): void
    {
        if (self::finished('SELECT finalizado FROM evento WHERE evento_id = ? FOR SHARE', $eventId)) {
            throw new EventLocked($eventId);
        }
    }

    /**
     * hold(), for the tables of the lap counting that know only their source.
     *
     * @throws EventLocked
     */
    public static function holdSource(int $sourceId): void
    {
        $statement = Propel::getWriteConnection('resultados')->prepare('SELECT evento_id FROM contagem_fonte WHERE fonte_id = ?');
        $statement->execute([$sourceId]);
        $eventId = $statement->fetchColumn();
        if ($eventId !== false) {
            self::hold((string) $eventId);
        }
    }

    /**
     * Whether the event may be changed at this instant, holding nothing: for
     * what a page shows, and to stop early. It never replaces hold().
     */
    public static function isLocked(string $eventId): bool
    {
        return self::finished('SELECT finalizado FROM evento WHERE evento_id = ?', $eventId);
    }

    private static function finished(string $sql, string $eventId): bool
    {
        // The write connection: a copy that is behind could still say "open".
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute([$eventId]);
        return (bool) $statement->fetchColumn();
    }
}
