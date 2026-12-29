<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Contagem\Service\PublicFeed;
use Baja\Model\Evento;

/**
 * How long a response of the public results API may be reused, in seconds.
 * The one place these numbers live; docs/results-api.md, "Caching", lists
 * them for consumers.
 *
 * Every successful response is "public" with the same max-age (a browser)
 * and s-maxage (Cloudflare). The audience of a broadcast can be thousands of
 * viewers polling the same URL; with s-maxage = 5 this server sees one
 * request per URL every five seconds, however many there are.
 *
 *   live race        PublicFeed::CACHE_SECONDS (2): the race clock and the
 *                    laps move every few seconds, and the feed behind it is
 *                    itself only rebuilt every 2 s
 *   queue            QUEUE_SECONDS (2): somebody is walking to the door
 *   event running    5: results, brackets and the event change when a judge
 *                    saves, and a few seconds late is what the public pages
 *                    already are
 *   event finished   300: nothing changes any more, except a late
 *                    correction, which then shows within five minutes
 *   permanent teams  TEAMS_SECONDS (300): the registry changes a few times a
 *                    year, and nobody is waiting for it
 *
 * "Finished" is evento.finalizado and nothing else; every event that does
 * not have it counts as running. (evento.em_andamento only marks the site's
 * default event, see Baja\Programa\SitePrograma, and has no say here.)
 *
 * Errors are never cached (forError()). A cached 400 or 404 could be served
 * for a URL that works: Cloudflare's cache key leaves out unknown parameters
 * (see the cache rule in docs/results-api.md), so "?evt=26BR&junk=1" and
 * "?evt=26BR" share a key, and caching the first one's 400 would break the
 * second.
 */
final class CachePolicy
{
    public const QUEUE_SECONDS = 2;
    public const EVENT_RUNNING_SECONDS = 5;
    public const EVENT_FINISHED_SECONDS = 300;
    public const TEAMS_SECONDS = 300;

    /** For data that changes when judges save: everything but the live race. */
    public static function forEvent(Evento $evento): int
    {
        return $evento->getFinalizado() ? self::EVENT_FINISHED_SECONDS : self::EVENT_RUNNING_SECONDS;
    }

    /**
     * For a list of events (eventos.php): as short as its least finished
     * event's, since that one's status can still change. An empty list is
     * kept briefly too: the next event may be listed at any moment.
     *
     * @param list<Evento> $eventos
     */
    public static function forEvents(array $eventos): int
    {
        $seconds = $eventos === [] ? self::EVENT_RUNNING_SECONDS : self::EVENT_FINISHED_SECONDS;
        foreach ($eventos as $evento) {
            $seconds = min($seconds, self::forEvent($evento));
        }
        return $seconds;
    }

    /** For the live race (corrida.php). A finished event's race no longer moves. */
    public static function forRace(Evento $evento): int
    {
        return $evento->getFinalizado() ? self::EVENT_FINISHED_SECONDS : PublicFeed::CACHE_SECONDS;
    }

    /** For a queue (fila.php). A finished event's queues no longer move. */
    public static function forQueue(Evento $evento): int
    {
        return $evento->getFinalizado() ? self::EVENT_FINISHED_SECONDS : self::QUEUE_SECONDS;
    }

    public static function header(int $seconds): string
    {
        return 'Cache-Control: public, max-age=' . $seconds . ', s-maxage=' . $seconds;
    }

    public static function forError(): string
    {
        return 'Cache-Control: no-store';
    }
}
