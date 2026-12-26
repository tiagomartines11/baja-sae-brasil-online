<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Contagem\Service\ProvaLock;
use Baja\Model\InputQuery;
use Baja\Model\Map\EquipeTableMap;
use Baja\Model\Map\InputTableMap;
use Baja\Model\Map\ProvaTableMap;
use Baja\Model\Map\ResultadoTableMap;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Posicoes\EventGraph;
use Baja\Site\OneSignalClient;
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

    /** What a round found. */
    private const NOTHING = 'nothing';
    private const BUSY = 'busy';
    private const DONE = 'done';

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
            self::finishInterrupted($eventId, 'próxima nota');
        } catch (Throwable $error) {
            // The mark stays, so it is tried again. The judge's values are stored.
            error_log("Notas\Recalculations: $eventId/$provaId: " . $error->getMessage());
        }
    }

    /**
     * Does the prova's pending work, and then that of the provas it feeds.
     * Never waits: what another process is working on is left to it.
     */
    public static function run(string $eventId, string $provaId): void
    {
        $dependents = [];
        do {
            [$found, $marked] = self::round($eventId, $provaId, 0, true);
            $dependents = $marked === [] ? $dependents : $marked;
        } while ($found === self::DONE);
        self::runEach($eventId, $dependents);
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
        return true;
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
        return $ran ? $result : $publish(false);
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
    public static function runEach(string $eventId, array $provaIds): void
    {
        foreach ($provaIds as $provaId) {
            do {
                [$found] = self::round($eventId, $provaId, 0, false);
            } while ($found === self::DONE);
        }
    }

    /**
     * Finishes what an interrupted recalculation left behind. A line in the
     * log says so, for every prova found.
     *
     * @param string|null $eventId null for every event
     * @param string $by who found it, for the log: "verificação" or "próxima nota"
     * @return array{finished: list<string>, failed: array<string, string>} "26BR/AVF" => the error
     */
    public static function finishInterrupted(?string $eventId, string $by): array
    {
        $statement = self::execute(
            'SELECT evento_id, prova_id FROM recalculo
              WHERE pedido > feito AND pendente_desde < NOW() - INTERVAL ' . self::INTERRUPTED_AFTER_SECONDS . ' SECOND'
                . ($eventId === null ? '' : ' AND evento_id = ?') . ' ORDER BY pendente_desde',
            $eventId === null ? [] : [$eventId]
        );
        $outcome = ['finished' => [], 'failed' => []];
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$event, $prova]) {
            try {
                [$found, $dependents] = self::round((string) $event, (string) $prova, 0, true, $by);
                if ($found === self::DONE) {
                    $outcome['finished'][] = "$event/$prova";
                    self::runEach((string) $event, $dependents);
                }
            } catch (Throwable $error) {
                error_log("Notas\Recalculations: $event/$prova: " . $error->getMessage());
                $outcome['failed']["$event/$prova"] = $error->getMessage();
            }
        }
        return $outcome;
    }

    /**
     * Works the prova out ONCE, if it is marked and nobody else is doing it.
     *
     * @param int $waitSeconds how long to wait for whoever is doing it; 0 to leave it to them
     * @param bool $first see requestDependents()
     * @return array{string, list<string>} what it found, and the provas it marked
     */
    private static function round(string $eventId, string $provaId, int $waitSeconds, bool $first, string $by = 'próxima nota'): array
    {
        self::forgetLoadedRows();
        $prova = ProvaQuery::create()->filterByEventoId($eventId)->findOneByProvaId($provaId);
        if ($prova === null || !self::isPending(self::mark($eventId, $provaId))) {
            return [self::NOTHING, []];
        }

        $notices = [];
        $work = function () use (&$prova, $eventId, $provaId, $first, $by, &$notices): array {
            // Read before the scores: a save that arrives from here on raises
            // "pedido" again, and gets a round of its own.
            $mark = self::mark($eventId, $provaId);
            if (!self::isPending($mark)) {
                return [self::NOTHING, []];  // whoever had the lock did it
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

            $marked = self::inTransaction(function () use ($eventId, $provaId, $first, $mark): array {
                // Only the notices read above: later ones wait for their own round.
                $current = self::mark($eventId, $provaId, ' FOR UPDATE');
                $left = array_slice($current['avisos'], count($mark['avisos']));
                self::execute(
                    'UPDATE recalculo SET feito = ?, pendente_desde = IF(pedido > ?, NOW(), NULL), avisos = ? WHERE evento_id = ? AND prova_id = ?',
                    [$mark['pedido'], $mark['pedido'], $left === [] ? null : json_encode($left), $eventId, $provaId]
                );
                return self::requestDependents($eventId, $provaId, $first);
            });
            if ($mark['segundos'] >= self::INTERRUPTED_AFTER_SECONDS) {
                self::log($eventId, $provaId, [
                    'RECALCULO' => 'um recálculo não tinha terminado; foi feito agora',
                    'pendente_desde' => $mark['pendente_desde'],
                    'terminado_por' => $by,
                ]);
            }
            $notices = array_values(array_unique($mark['avisos']));
            return [self::DONE, $marked];
        };

        try {
            $outcome = self::lock($prova)->run($work, $waitSeconds);
        } catch (\Baja\Contagem\Service\LockBusy) {
            return [self::BUSY, []];
        }
        // After the lock: a slow notification service holds nobody up.
        foreach ($notices as $car) {
            self::notify($prova, (int) $car);
        }
        return $outcome;
    }

    /** Tells the team its new points. A failure here never undoes a save. */
    private static function notify(Prova $prova, int $car): void
    {
        $score = InputQuery::create()->filterByEventoId($prova->getEventoId())->filterByProvaId($prova->getProvaId())->findOneByEquipeId($car);
        if ($score === null) {
            return;  // deleted meanwhile
        }
        $points = array_values((array) $score->getPontos());
        OneSignalClient::sendMessage(
            'Pontuação Publicada',
            '#' . $car . ' - ' . $prova->getNome() . ($points === [] ? '' : ': ' . $points[0]),
            'prova.php?id=' . $prova->getProvaId(),
            $car,
            (string) $prova->getEventoId(),
        );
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

    private static function inTransaction(callable $work): mixed
    {
        return Propel::getWriteConnection('resultados')->transaction($work);
    }

    /** @param list<mixed> $params */
    private static function execute(string $sql, array $params)
    {
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
