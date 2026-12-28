<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Fila\QueueView;
use Baja\Programa\SitePrograma;

/**
 * GET resultados/filas.php[?evt=26BR]
 *
 * Without parameters: the queues that are open or will open by themselves, of
 * the events of this site's program that are not finished. With an event:
 * all of its queues, whatever their state.
 */
final class FilasEndpoint
{
    public const PARAMS = ['evt' => [Query::EVENTO, false]];

    /** @param array<string, string> $params */
    public static function handle(array $params): Response
    {
        $view = QueueView::forRequest();
        if (isset($params['evt'])) {
            $evento = Lookup::evento($params['evt']);
            return new Response(['queues' => $view->list([], (string) $evento->getEventoId())], CachePolicy::forEvent($evento));
        }
        return new Response(['queues' => $view->list(SitePrograma::doPedido()->programas())], CachePolicy::EVENT_RUNNING_SECONDS);
    }
}
