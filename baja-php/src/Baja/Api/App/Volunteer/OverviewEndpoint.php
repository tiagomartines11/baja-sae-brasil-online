<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;

/**
 * GET /api/app/volunteer: the page /voluntarios. For a visitor, the events
 * open now. For somebody logged in, also where they stand.
 *
 * Only reads. Connecting an account to a person already on file, which is
 * what may happen on a first visit, is ArrivalEndpoints' job.
 */
final class OverviewEndpoint
{
    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'GET',
            path: '/api/app/volunteer',
            access: Access::anyone(),
            handler: VolunteerArea::handler(self::answer(...)),
        );
    }

    /** @return array<string, mixed> */
    private static function answer(VolunteerArea $area, Request $request): array
    {
        $personId = $area->personOf($request->caller);
        $open = $area->services->campanhas->abertas($area->program);
        // Also after sign-up closed, until the event is over: that is when the
        // result comes. Only this site's events: another one's page is there.
        $signups = $personId === null ? [] : array_filter($area->services->inscricoes->minhas($personId), static fn(array $c): bool => $area->isOurs($c['programa_id']));
        return [
            'open_events' => array_map(static fn(array $c): array => [
                'code' => $c['codigo'], 'name' => $c['nome'], 'opens_at' => VolunteerArea::moment($c['abre_em']), 'closes_at' => VolunteerArea::moment($c['fecha_em']),
                'parts' => array_map(static fn(array $r): array => [
                    'code' => $r['codigo'], 'name' => $r['nome'], 'first_day' => $r['inicio'], 'last_day' => $r['fim'], 'on_site' => $r['conclusao'] === 'presenca',
                ], $c['rodadas']),
            ], $open),
            'contact' => $area->contact(),
            // Null for a visitor, and for an account that is not connected to anybody yet.
            'me' => $personId === null ? null : [
                'first_name' => $area->firstName($personId),
                'registration' => RegistrationEndpoints::status($area, $personId),
                'signups' => array_values(array_map(static fn(array $c): ?array => SignupEndpoints::status($area, $c['campanha_id'], $personId), $signups)),
            ],
        ];
    }
}
