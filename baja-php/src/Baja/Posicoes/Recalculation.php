<?php
declare(strict_types=1);

namespace Baja\Posicoes;

use Baja\Notas\Recalculations;

/**
 * Keeps the points of provas with "posicoes" up to date (BAJAAPP-102) when
 * something OTHER than a score changes.
 *
 * Points are stored. A prova that takes a position from a resultado reads
 * the points of every prova in that resultado, so when one of those
 * changes, it has to be worked out again, and then whatever reads IT, and
 * so on (EventGraph::recalculationOrder()).
 *
 *   a prova is worked out   Baja\Notas\Recalculations marks the provas it
 *                           feeds by itself, however it was worked out (a
 *                           judge's save, Refresh Pontos, lap counting,
 *                           remote.php...)
 *   afterResultadoChanged() when a resultado's config is saved or deleted:
 *                           its "pos", "tiebreak", "filter" or Inputs can
 *                           change its ranking
 *   afterProvaDeleted()     the resultados it was in rank without it now
 *
 * Both come back when the new points are stored.
 */
final class Recalculation
{
    public static function afterProvaDeleted(string $eventId, string $provaId): void
    {
        Recalculations::runAllAndWait($eventId, EventGraph::load($eventId)->recalculationOrder([$provaId]));
    }

    public static function afterResultadoChanged(string $eventId, string $resultadoId): void
    {
        $graph = EventGraph::load($eventId);
        Recalculations::runAllAndWait($eventId, $graph->recalculationOrder([], $graph->provasReading($resultadoId)));
    }
}
