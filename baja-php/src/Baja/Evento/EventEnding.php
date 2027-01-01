<?php
declare(strict_types=1);

namespace Baja\Evento;

use Baja\Configuracao\ConfigHistory;
use Baja\Contagem\Service\LockBusy;
use Baja\Contagem\Service\ProvaLock;
use Baja\Model\ProvaQuery;

/**
 * Ending an event, and opening it again (BAJAAPP-160, docs/evento.md, "Depois
 * do fim"): the lap countings' locks, and who did it. ResultadoOficial\Finishing
 * does the rest. What may change in between is EventLock's.
 */
final class EventEnding
{
    public const LONGEST_REASON = 500;

    /** The event's own lines in config_historico, beside those of its configs and links. */
    private const HISTORY_KIND = 'evento';
    private const REOPENED = 'reabrir';
    private const ENDED = 'finalizar';

    private const OPEN = '{"finalizado": false}';
    private const CLOSED = '{"finalizado": true}';

    /**
     * Runs $save, which ends the event, while no operation of its lap
     * countings is half way: they write in more than one transaction.
     *
     * @param callable(): mixed $save
     * @return mixed what $save returned
     * @throws LockBusy when one of them does not finish in time
     */
    public static function end(string $eventId, callable $save): mixed
    {
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->orderByProvaId('desc')->find() as $prova) {
            if ($prova->getType() === 'laps') {
                $next = $save;
                $save = static fn(): mixed => (new ProvaLock($prova))->run($next);
            }
        }
        return $save();
    }

    /** Records who ended the event. Call it in the transaction that ends it. */
    public static function recordEnd(string $eventId, string $user, ?string $reason): void
    {
        self::record($eventId, self::ENDED, $user, $reason, self::OPEN, self::CLOSED);
    }

    /** Records who opened it again, and why. Call it in the transaction that does it. */
    public static function recordReopening(string $eventId, string $user, string $reason): void
    {
        self::record($eventId, self::REOPENED, $user, $reason, self::CLOSED, self::OPEN);
    }

    /** @return ?array{username: string, at: string, reason: string} the last time it was opened again */
    public static function lastReopening(string $eventId): ?array
    {
        return self::last($eventId, self::REOPENED);
    }

    /** @return ?array{username: string, at: string, reason: string} the last time it ended; null when that was before this was recorded */
    public static function lastEnd(string $eventId): ?array
    {
        return self::last($eventId, self::ENDED);
    }

    /** @return ?array{username: string, at: string, reason: string} */
    private static function last(string $eventId, string $action): ?array
    {
        foreach (ConfigHistory::linesOf(self::HISTORY_KIND, $eventId, '') as $line) {
            if ($line['action'] === $action) {
                return ['username' => (string) $line['username'], 'at' => (string) $line['at'], 'reason' => (string) $line['reason']];
            }
        }
        return null;
    }

    private static function record(string $eventId, string $action, string $user, ?string $reason, string $before, string $after): void
    {
        ConfigHistory::addLine(self::HISTORY_KIND, $eventId, '', $action, $user, $reason, null, $before, $after, self::mark($before), self::mark($after));
    }

    private static function mark(string $json): string
    {
        return substr(sha1($json), 0, 16);
    }
}
