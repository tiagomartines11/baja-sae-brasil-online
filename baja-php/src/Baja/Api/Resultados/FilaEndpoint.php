<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Fila\QueueView;

/**
 * GET resultados/fila.php?evt=26BR&id=2
 *
 * One queue as the public sees it: who was called last, who is awaited at the
 * door and until when, and the line. Numbers, cars and teams only; never the
 * name of a person.
 *
 * It is what every phone and the big screen ask for every few seconds, so it
 * is one small answer, the same for everybody, which Cloudflare may keep for
 * CachePolicy::QUEUE_SECONDS. "server_time_ms" is when it was made: with the
 * answer's Age, a screen counts down without trusting its own clock.
 * "version" goes up with every change.
 */
final class FilaEndpoint
{
    public const PARAMS = ['evt' => [Query::EVENTO, true], 'id' => [Query::FILA, true]];

    /** @param array<string, string> $params */
    public static function handle(array $params): Response
    {
        $evento = Lookup::evento($params['evt']);
        $queue = QueueView::forRequest()->publicly((string) $evento->getEventoId(), (int) $params['id'])
            ?? throw ApiError::notFound('Fila não encontrada neste evento.');
        return new Response($queue, CachePolicy::forQueue($evento));
    }
}
