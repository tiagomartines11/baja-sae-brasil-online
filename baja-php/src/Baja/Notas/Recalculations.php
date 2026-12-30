<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Contagem\Service\ProvaLock;
use Baja\Evento\EventLock;
use Baja\Fila\QueueChange;
use Baja\Model\InputQuery;
use Baja\Model\Map\EquipeTableMap;
use Baja\Model\Map\InputTableMap;
use Baja\Model\Map\ProvaTableMap;
use Baja\Model\Map\ResultadoTableMap;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Posicoes\EventGraph;
use Baja\Push\Audience;
use Baja\Push\Kind;
use Baja\Push\Notifications;
use Baja\Push\Transaction;
use Baja\Site\ResultsInTheApp;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Who works the points out, and when (BAJAAPP-136, docs/notas.md).
 *
 * One car's score can change the points of every car, so a save is followed
 * by a recalculation of the whole prova, which takes a few tenths of a
 * second. When each save did its own, forty judges saving together waited
 * for forty of them, and two running at the same time could leave a car
 * with points from an older picture. Now:
 *
 *   1. A save stores the typed values and, in the same transaction, adds 1
 *      to the prova's "pedido" (table recalculo): "the points are outdated".
 *   2. One process at a time works the prova out. It covers everything
 *      stored until it starts, and then sets "feito" to the "pedido" it had
 *      read BEFORE starting. Saves that arrive meanwhile leave pedido >
 *      feito, and ONE more round covers all of them.
 *   3. If it is killed half way, "feito" was not set, so the mark is still
 *      there. The next save of the event finishes it, or else
 *      scripts/notas-recalculo.php, from cron.
 *
 * PROVAS THAT FEED ANOTHER ONE ("posicoes", Baja\Posicoes\EventGraph). When
 * a prova is done, the provas that read its positions are marked in the same
 * transaction that sets "feito", and worked out after it, in order.
 *
 * WHOEVER HELD THE LOCK LOOKS AT THE MARK AGAIN AFTER LETTING GO. A save
 * that finds the lock taken leaves its work to the holder, who may already
 * have read the mark. Without the second look nobody would do that work.
 *
 * NO TWO PROCESSES CAN WAIT FOR EACH OTHER. The lock is MySQL's GET_LOCK, one
 * per prova, which MySQL lets go when the process dies. A process holds the
 * lock of one prova at a time, never two. A save never waits for it at all:
 * when it is taken, whoever holds it looks at the mark again after letting
 * go. The lap counting may take it while holding its own lock, without
 * waiting; nobody does it the other way round.
 */
final class Recalculations
{
    /** How long a person's request waits when it has to show the new points. */
    public const WAIT_SECONDS = 10;

    /**
     * A mark this old that nobody is working on was left by an interrupted
     * recalculation. The normal case is worked on within milliseconds.
     */
    public const INTERRUPTED_AFTER_SECONDS = 10;

    /** The user name on the log lines nobody typed. */
    private const LOG_USER = 'sistema';

    private const BY_THE_NEXT_SAVE = 'próxima nota';

    /** What a round found. */
    private const NOTHING = 'nothing';
    private const BUSY = 'busy';
    private const DONE = 'done';
    /** Took the lock, and somebody else had just done it. */
    private const LOOKED = 'looked';
    /** After these the lock was held, so the mark needs another look. */
    private const HELD = [self::DONE, self::LOOKED];

    /**
     * Marks the prova's points as outdated. Call it in the transaction that
     * stores the values, LAST: judges saving in the same prova meet on this
     * row, so it should be held for as short as possible.
     *
     * @param int|null $notifyCar the car whose team is to be told its points, once they exist
     * @return int the number to wait for; see runAndWait()
     */
    public static function request(string $eventId, string $provaId, ?int $notifyCar = null): int
    {
        EventLock::hold($eventId);
        // "pendente_desde" first: MySQL assigns from left to right, and it
        // must still see the old "pedido".
        self::execute(
            'INSERT INTO recalculo (evento_id, prova_id, pedido, feito, pendente_desde, avisos)
             VALUES (?, ?, 1, 0, NOW(), IF(? IS NULL, NULL, JSON_ARRAY(CAST(? AS SIGNED))))
             ON DUPLICATE KEY UPDATE
                 pendente_desde = IF(pedido > feito, pendente_desde, NOW()),
                 pedido = pedido + 1,
                 avisos = IF(? IS NULL, avisos, JSON_ARRAY_APPEND(COALESCE(avisos, JSON_ARRAY()), "$", CAST(? AS SIGNED)))',
            [$eventId, $provaId, $notifyCar, $notifyCar, $notifyCar, $notifyCar]
        );
        return self::mark($eventId, $provaId)['pedido'];
    }

    /**
     * Sends the answer to the browser, and then does the pending work, with
     * nobody waiting. For the end of a request that stored something.
     *
     * Without php-fpm (the tests, a script) the "answer" cannot be sent
     * early, and the work is simply done here.
     */
    public static function afterAnswer(string $eventId, string $provaId): void
    {
        // The judge closing the page must not stop it half way.
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            self::run($eventId, $provaId);
            self::finishInterrupted($eventId);
        } catch (Throwable $error) {
            // The mark stays, so it is tried again. The judge's values are stored.
            error_log("Notas\Recalculations: $eventId/$provaId: " . $error->getMessage());
        }
    }

    /**
     * Does the prova's pending work, and then that of the provas it feeds.
     * Never waits: what another process is working on is left to it.
     *
     * @param float $until when to stop starting new rounds (microtime), for a request somebody waits for
     */
    public static function run(string $eventId, string $provaId, float $until = INF): void
    {
        $dependents = [];
        do {
            [$found, $marked] = self::round($eventId, $provaId, 0, true);
            $dependents = $marked === [] ? $dependents : $marked;
        } while (in_array($found, self::HELD, true) && microtime(true) < $until);
        self::runEach($eventId, $dependents, $until);
    }

    /**
     * For a request that shows the new points ("Refresh Pontos", saving a
     * configuration, the spreadsheet): marks the prova, and comes back when
     * its points, and those of the provas it feeds, include everything
     * stored until now.
     *
     * @return bool false when it gave up after WAIT_SECONDS. Nothing is lost:
     *              the mark stays, and it is written to the log
     */
    public static function runAndWait(string $eventId, string $provaId): bool
    {
        return self::runAllAndWait($eventId, [$provaId], EventGraph::load($eventId)->recalculationOrder([$provaId]));
    }

    /**
     * The same for several provas at once, in this order.
     *
     * @param list<string> $provaIds   the provas to work out
     * @param list<string> $dependents the provas they feed, to wait for as well
     */
    public static function runAllAndWait(string $eventId, array $provaIds, array $dependents = []): bool
    {
        $targets = [];
        foreach ($provaIds as $provaId) {
            $targets[$provaId] = self::request($eventId, $provaId);
        }
        $deadline = microtime(true) + self::WAIT_SECONDS;
        foreach (array_unique([...$provaIds, ...$dependents]) as $provaId) {
            // A dependent was marked by the round of the prova that feeds it.
            $target = $targets[$provaId] ?? self::mark($eventId, $provaId)['pedido'];
            while (self::mark($eventId, $provaId)['feito'] < $target) {
                $left = (int) ceil($deadline - microtime(true));
                if ($left <= 0) {
                    self::log($eventId, $provaId, ['RECALCULO' => 'espera esgotada depois de ' . self::WAIT_SECONDS . ' s; os pontos são recalculados assim que possível']);
                    return false;
                }
                self::round($eventId, $provaId, $left, in_array($provaId, $provaIds, true));
            }
        }
        // What this request waited for is done. Saves that found the lock
        // taken meanwhile left theirs to it. Should it run out of time, the
        // mark stays, for the next save or the check of every minute.
        foreach ($provaIds as $provaId) {
            self::run($eventId, $provaId, $deadline);
        }
        self::runEach($eventId, $dependents, $deadline);
        return true;
    }

    /**
     * Whether the points of the prova, or of one it feeds, do not include
     * everything stored yet. For a page that gave up waiting.
     */
    public static function isOutdated(string $eventId, string $provaId): bool
    {
        foreach ([$provaId, ...EventGraph::load($eventId)->recalculationOrder([$provaId])] as $prova) {
            if (self::isPending(self::mark($eventId, $prova))) {
                return true;
            }
        }
        return false;
    }

    /**
     * For the lap counting, which publishes the laps and works the points
     * out in ONE transaction. Runs $publish(true) holding the prova's lock
     * until after the commit; when somebody else is working the prova out,
     * runs $publish(false) at once instead, which must call request().
     *
     * @param callable(bool): mixed $publish
     * @return mixed what $publish returned
     */
    public static function whileHoldingIfFree(Prova $prova, callable $publish): mixed
    {
        $result = null;
        $ran = self::lock($prova)->runIfFree(function () use ($publish, &$result): void {
            $result = $publish(true);
        });
        if (!$ran) {
            return $publish(false);
        }
        // A judge's save that found the lock taken left its work to this request.
        self::run((string) $prova->getEventoId(), (string) $prova->getProvaId());
        return $result;
    }

    /**
     * Marks the provas that read this one's positions. Call it in the
     * transaction that stores its new points.
     *
     * @param bool $first false when this prova was itself worked out only because another one feeds it
     * @return list<string> the provas marked, in the order to work them out
     */
    public static function requestDependents(string $eventId, string $provaId, bool $first = true): array
    {
        $graph = EventGraph::load($eventId);
        if (!$graph->hasLinks()) {
            return [];  // the usual case: nobody in the event uses "posicoes" from a resultado
        }
        $dependents = $graph->recalculationOrder([$provaId]);
        if (!$first) {
            // A cycle is refused when a configuration is saved. Should one be
            // in the database anyway, its provas must not mark each other forever.
            $dependents = array_values(array_filter(
                $dependents,
                fn(string $dependent) => !in_array($provaId, $graph->recalculationOrder([$dependent]), true),
            ));
        }
        foreach ($dependents as $dependent) {
            self::request($eventId, $dependent);
        }
        return $dependents;
    }

    /** @param list<string> $provaIds provas marked by requestDependents(), in order */
    public static function runEach(string $eventId, array $provaIds, float $until = INF): void
    {
        foreach ($provaIds as $provaId) {
            do {
                [$found] = self::round($eventId, $provaId, 0, false);
            } while (in_array($found, self::HELD, true) && microtime(true) < $until);
        }
    }

    /**
     * The provas whose mark was left by an interrupted recalculation, the
     * oldest first.
     *
     * @param string|null $eventId only this event's; null for every event
     * @return list<array{string, string}> [event, prova]
     */
    public static function interrupted(?string $eventId = null): array
    {
        return self::execute(
            'SELECT evento_id, prova_id FROM recalculo
              JOIN evento USING (evento_id)
              WHERE finalizado = 0 AND pedido > feito AND pendente_desde < NOW() - INTERVAL ' . self::INTERRUPTED_AFTER_SECONDS . ' SECOND'
                . ($eventId === null ? '' : ' AND evento_id = ?') . ' ORDER BY pendente_desde',
            $eventId === null ? [] : [$eventId]
        )->fetchAll(\PDO::FETCH_NUM);
    }

    /**
     * Finishes one of them, and the provas it feeds, and writes to the log
     * that it was found.
     *
     * @param string $by who found it, for the log line
     * @return bool false when there was nothing to do, or somebody is doing it right now
     */
    public static function finish(string $eventId, string $provaId, string $by): bool
    {
        [$found, $dependents] = self::round($eventId, $provaId, 0, true, $by);
        self::runEach($eventId, $dependents);
        if (in_array($found, self::HELD, true)) {
            self::run($eventId, $provaId);
        }
        return $found === self::DONE;
    }

    /** After a save: the marks the event's earlier requests left behind. */
    private static function finishInterrupted(string $eventId): void
    {
        foreach (self::interrupted($eventId) as [$event, $prova]) {
            try {
                self::finish($event, $prova, self::BY_THE_NEXT_SAVE);
            } catch (Throwable $error) {
                self::couldNotFinish($event, $prova, self::BY_THE_NEXT_SAVE, $error->getMessage());
            }
        }
    }

    /**
     * Writes to the log that an interrupted recalculation was found and could
     * not be finished. The check runs every minute, and a prova with a broken
     * formula fails every time: one line for each interruption, not one per try.
     */
    public static function couldNotFinish(string $eventId, string $provaId, string $by, string $why): void
    {
        $since = self::mark($eventId, $provaId)['pendente_desde'];
        $already = self::execute(
            "SELECT COUNT(*) FROM log WHERE pagina = ? AND user = ? AND dados LIKE '%\"erro\":%' AND dados LIKE ?",
            [$eventId . '_' . $provaId, self::LOG_USER, '%"pendente_desde":"' . $since . '"%']
        )->fetchAll(\PDO::FETCH_NUM)[0][0];
        if ((int) $already === 0) {
            self::log($eventId, $provaId, [
                'RECALCULO' => 'um recálculo não tinha terminado, e não foi possível terminá-lo; os pontos estão desatualizados',
                'pendente_desde' => $since,
                'tentado_por' => $by,
                'erro' => $why,
            ]);
        }
    }

    /**
     * Works the prova out ONCE, if it is marked and nobody else is doing it.
     *
     * @param int $waitSeconds how long to wait for whoever is doing it; 0 to leave it to them
     * @param bool $first see requestDependents()
     * @return array{string, list<string>} what it found, and the provas it marked
     */
    private static function round(string $eventId, string $provaId, int $waitSeconds, bool $first, string $by = self::BY_THE_NEXT_SAVE): array
    {
        self::forgetLoadedRows();
        $prova = ProvaQuery::create()->filterByEventoId($eventId)->findOneByProvaId($provaId);
        if ($prova === null || !self::isPending(self::mark($eventId, $provaId)) || EventLock::isLocked($eventId)) {
            return [self::NOTHING, []];  // in an event that has ended the mark stays, and the points too
        }

        $work = function () use (&$prova, $eventId, $provaId, $first, $by): array {
            // Read before the scores: a save that arrives from here on raises
            // "pedido" again, and gets a round of its own.
            $mark = self::mark($eventId, $provaId);
            if (!self::isPending($mark)) {
                return [self::LOOKED, []];  // whoever had the lock did it
            }
            if (function_exists('set_time_limit')) {
                @set_time_limit(120);
            }
            self::forgetLoadedRows();
            $prova = ProvaQuery::create()->filterByEventoId($eventId)->findOneByProvaId($provaId);
            if ($prova === null) {
                return [self::NOTHING, []];  // deleted meanwhile, and its mark with it
            }
            $prova->workOutPoints();

            $marked = Transaction::run(Propel::getWriteConnection('resultados'), function () use ($prova, $eventId, $provaId, $first, $mark): array {
                EventLock::hold($eventId);
                // Only the notices read above: later ones wait for their own round.
                $current = self::mark($eventId, $provaId, ' FOR UPDATE');
                $left = array_slice($current['avisos'], count($mark['avisos']));
                self::execute(
                    'UPDATE recalculo SET feito = ?, pendente_desde = IF(pedido > ?, NOW(), NULL), avisos = ? WHERE evento_id = ? AND prova_id = ?',
                    [$mark['pedido'], $mark['pedido'], $left === [] ? null : json_encode($left), $eventId, $provaId]
                );
                foreach (array_unique($mark['avisos']) as $car) {
                    self::notify($prova, (int) $car);
                }
                return self::requestDependents($eventId, $provaId, $first);
            });
            if ($mark['segundos'] >= self::INTERRUPTED_AFTER_SECONDS) {
                self::log($eventId, $provaId, [
                    'RECALCULO' => 'um recálculo não tinha terminado; foi feito agora',
                    'pendente_desde' => $mark['pendente_desde'],
                    'terminado_por' => $by,
                ]);
            }
            return [self::DONE, $marked];
        };

        try {
            $outcome = self::lock($prova)->run($work, $waitSeconds);
        } catch (\Baja\Contagem\Service\LockBusy) {
            return [self::BUSY, []];
        }
        Notifications::tellWorker();
        return $outcome;
    }

    /**
     * Tells the team its new points, or only that they are there, while a
     * table hides them (HiddenPoints). It is only put in the queue of phone
     * notifications. A failure here never undoes the recalculation.
     */
    private static function notify(Prova $prova, int $car): void
    {
        try {
            $score = InputQuery::create()->filterByEventoId($prova->getEventoId())->filterByProvaId($prova->getProvaId())->findOneByEquipeId($car);
            if ($score === null) {
                return;  // deleted meanwhile
            }
            $points = HiddenPoints::of($prova) ? [] : array_values((array) $score->getPontos());
            Notifications::forRequest()->send(
                Audience::teams((string) $prova->getEventoId(), [$car]),
                'Pontuação Publicada',
                '#' . $car . ' - ' . $prova->getNome() . ($points === [] ? '' : ': ' . $points[0]),
                ResultsInTheApp::teamAddress((string) $prova->getEventoId(), $car),
                Kind::SCORE,
            );
        } catch (Throwable $error) {
            if (QueueChange::isPassing($error)) {
                throw $error;  // MySQL undid the whole transaction: it is done again
            }
            error_log("Notas\Recalculations: {$prova->getEventoId()}/{$prova->getProvaId()}: car $car not notified: " . $error->getMessage());
        }
    }

    /** @return array{pedido: int, feito: int, avisos: list<int>, pendente_desde: ?string, segundos: int} the prova's mark */
    private static function mark(string $eventId, string $provaId, string $lock = ''): array
    {
        $row = self::execute(
            'SELECT pedido, feito, avisos, pendente_desde, TIMESTAMPDIFF(SECOND, pendente_desde, NOW())
               FROM recalculo WHERE evento_id = ? AND prova_id = ?' . $lock,
            [$eventId, $provaId]
        )->fetchAll(\PDO::FETCH_NUM)[0] ?? [0, 0, null, null, 0];
        return [
            'pedido' => (int) $row[0],
            'feito' => (int) $row[1],
            'avisos' => (array) json_decode((string) $row[2], true),
            'pendente_desde' => $row[3],
            'segundos' => (int) $row[4],
        ];
    }

    private static function isPending(array $mark): bool
    {
        return $mark['pedido'] > $mark['feito'];
    }

    /**
     * Another process may have changed any of these since this one loaded
     * them, and Propel would answer from memory.
     */
    private static function forgetLoadedRows(): void
    {
        InputTableMap::clearInstancePool();
        ProvaTableMap::clearInstancePool();
        EquipeTableMap::clearInstancePool();
        ResultadoTableMap::clearInstancePool();
    }

    private static function lock(Prova $prova): ProvaLock
    {
        return new ProvaLock($prova, 'pontos');
    }

    /** A line in the log people read on juiz/prova_log.php. */
    private static function log(string $eventId, string $provaId, array $data): void
    {
        ScoreLog::write(self::LOG_USER, $eventId, $provaId, null, $data);
        error_log("Notas\Recalculations: $eventId/$provaId: " . json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /** @param list<mixed> $params */
    private static function execute(string $sql, array $params)
    {
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
