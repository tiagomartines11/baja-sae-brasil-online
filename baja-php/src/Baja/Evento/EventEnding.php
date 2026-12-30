<?php
declare(strict_types=1);

namespace Baja\Evento;

use Baja\Configuracao\ConfigHistory;
use Baja\Contagem\Service\LockBusy;
use Baja\Contagem\Service\ProvaLock;
use Baja\Model\ProvaQuery;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Ending an event, and opening it again (BAJAAPP-160, docs/evento.md, "Depois
 * do fim"). What may change in between is EventLock's.
 */
final class EventEnding
{
    public const LONGEST_REASON = 500;

    /** The event's own lines in config_historico, beside those of its configs and links. */
    private const HISTORY_KIND = 'evento';
    private const REOPENED = 'reabrir';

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

    /**
     * Runs $save, which opens the event again, and records who and why. Both,
     * or neither.
     *
     * @param callable(): mixed $save
     * @return mixed what $save returned
     */
    public static function reopen(string $eventId, string $user, string $reason, callable $save): mixed
    {
        return Propel::getWriteConnection('resultados')->transaction(static function () use ($eventId, $user, $reason, $save): mixed {
            $result = $save();
            [$before, $after] = ['{"finalizado": true}', '{"finalizado": false}'];
            ConfigHistory::addLine(self::HISTORY_KIND, $eventId, '', self::REOPENED, $user, $reason, null, $before, $after, self::mark($before), self::mark($after));
            return $result;
        });
    }

    /** @return ?array{username: string, at: string, reason: string} the last time it was opened again */
    public static function lastReopening(string $eventId): ?array
    {
        foreach (ConfigHistory::linesOf(self::HISTORY_KIND, $eventId, '') as $line) {
            if ($line['action'] === self::REOPENED) {
                return ['username' => (string) $line['username'], 'at' => (string) $line['at'], 'reason' => (string) $line['reason']];
            }
        }
        return null;
    }

    /** Why the event was not saved, in words for its page; null when it is no refusal of ours. */
    public static function refusal(Throwable $error): ?string
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof EventLocked || $e instanceof PointsPending) {
                return $e->getMessage();
            }
            if ($e instanceof LockBusy) {
                return 'O evento não foi finalizado: a contagem de voltas ainda está gravando. Espere alguns segundos e tente de novo.';
            }
        }
        return null;
    }

    private static function mark(string $json): string
    {
        return substr(sha1($json), 0, 16);
    }
}
