<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Model\Evento;
use Baja\Model\Map\EventoTableMap;
use Baja\Programa\SitePrograma;

/**
 * GET resultados/eventos.php
 *
 * The events a consumer can pick from, newest first, each with what
 * evento.php says about it in "event" and "status", and the URL of that
 * endpoint for the rest (resultados, provas, teams).
 *
 * The events are those of the site's program, by the address asked
 * (SitePrograma): Baja's on api.<domain>, its regional events included.
 *
 * Three kinds of event are left out:
 *
 *   - those not listed (evento.ativo off), which the results site's archive
 *     menu leaves out too. They are still public at their own address, as
 *     on the site: this list is not where they are announced.
 *   - test events (evento.teste), open at their own address as well;
 *   - those of type "Outro", for now: side events, which are not
 *     the competitions a consumer of this list is after. An event with no
 *     type at all is kept; it is not "Outro".
 */
final class EventosEndpoint
{
    public const PARAMS = [];

    /** @param array<string, string> $params */
    public static function handle(array $params): Response
    {
        $eventos = SitePrograma::doPedido()->eventos()
            ->orderByAno('desc')
            // The enum's position: Nacional first, as the site's menu has it.
            ->orderByTipo('asc')
            ->orderByEventoId('asc')
            ->find()
            ->getData();
        $listed = self::listed($eventos);
        return new Response(self::shape($listed, Programs::load()), CachePolicy::forEvents($listed));
    }

    /**
     * The events this endpoint lists, in the order given.
     *
     * @param list<Evento> $eventos
     * @return list<Evento>
     */
    public static function listed(array $eventos): array
    {
        return array_values(array_filter(
            $eventos,
            static fn(Evento $evento) => $evento->getAtivo()
                && !$evento->isTeste()
                && $evento->getTipo() !== EventoTableMap::COL_TIPO_OUTRO
        ));
    }

    /**
     * The JSON body. No database: the tests pass objects made in memory.
     *
     * @param list<Evento> $eventos already filtered by listed()
     * @return array<string, mixed>
     */
    public static function shape(array $eventos, Programs $programs): array
    {
        $out = [];
        foreach ($eventos as $evento) {
            $out[] = [
                'event' => EventoEndpoint::event($evento, $programs),
                'status' => EventoEndpoint::status($evento),
                'url' => '/resultados/evento.php?evt=' . $evento->getEventoId(),
            ];
        }
        return ['events' => $out];
    }
}
