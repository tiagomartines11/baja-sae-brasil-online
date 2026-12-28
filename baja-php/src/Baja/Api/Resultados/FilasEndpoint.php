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
 * all of its queues, whatever their state, each with how many cars are in
 * line ("waiting_count") and awaited at the door ("at_door_count").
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
            $eventoId = (string) $evento->getEventoId();
            $counts = $view->counts($eventoId);
            $queues = array_map(static fn(array $queue): array => $queue + [
                'waiting_count' => $counts[$queue['id']]['waiting'] ?? 0,
                'at_door_count' => $counts[$queue['id']]['at_door'] ?? 0,
            ], $view->list([], $eventoId));
            return new Response(['queues' => $queues], CachePolicy::forEvent($evento));
        }
        return new Response(['queues' => $view->list(SitePrograma::doPedido()->programas())], CachePolicy::EVENT_RUNNING_SECONDS);
    }
}
