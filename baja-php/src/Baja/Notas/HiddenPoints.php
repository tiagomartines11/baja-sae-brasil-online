<?php
declare(strict_types=1);

namespace Baja\Notas;

use Baja\Model\EventoQuery;
use Baja\Model\Prova;
use Baja\Model\ResultadoQuery;
use Baja\Results\EventStatus;
use Baja\Results\ResultsConfig;
use Baja\Results\ViewerContext;

/**
 * Whether a prova's points are not to be said now: the event hides spoilers,
 * and the prova is in a resultado with a hidden column ("val_spoilers"). The
 * same moment and the same tables in which the public sees no ranking.
 */
final class HiddenPoints
{
    public static function of(Prova $prova): bool
    {
        $event = EventoQuery::create()->findPk($prova->getEventoId());
        if ($event === null) {
            return false;
        }
        $public = ViewerContext::publicView(EventStatus::of($event));
        foreach (ResultadoQuery::create()->findByEventoId($prova->getEventoId()) as $resultado) {
            if (
                in_array((string) $prova->getProvaId(), array_map(static fn(mixed $id): string => is_scalar($id) ? trim((string) $id) : '', (array) $resultado->getInputs()), true)
                && $public->hidesRanking(ResultsConfig::fromColunas($resultado->getColunas()))
            ) {
                return true;
            }
        }
        return false;
    }
}
