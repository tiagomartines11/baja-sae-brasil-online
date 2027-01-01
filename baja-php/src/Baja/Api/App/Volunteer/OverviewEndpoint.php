<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Profile\CardView;
use Baja\Api\App\Request;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\Publico;

/**
 * GET /api/app/volunteer: the page /voluntarios. For a visitor, the events
 * open now. For somebody logged in, only the ones that are for them, and
 * where they stand.
 *
 * Before the program is ready (Programas::cadastro()) nobody may register, and
 * the page says so to everybody alike: "me" is null then.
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
        $isRegistrationOpen = $area->isRegistrationOpen();
        $personId = $isRegistrationOpen ? $area->personOf($request->caller) : null;
        $registration = $personId === null ? null : RegistrationEndpoints::status($area, $personId);
        $theirs = $personId === null ? null : $area->services->campanhas->paraPessoa($area->program, $personId);
        $isVolunteer = in_array($registration['state'] ?? null, [EstadoCadastro::EM_ANALISE->value, EstadoCadastro::APROVADO->value], true);
        // Which one is theirs depends on their education, and we don't know it.
        // A volunteer is asked. Whoever is not one yet tells it when they ask
        // to be, and until then sees all of them, each saying who it is for.
        $isUnknown = $theirs['falta_formacao'] ?? false;
        $open = $theirs === null || ($isUnknown && !$isVolunteer) ? $area->services->campanhas->abertas($area->program) : $theirs['campanhas'];
        // Also after sign-up closed, until the event is over: that is when the
        // result comes. Only this site's events: another one's page is there.
        $signups = $personId === null ? [] : array_filter($area->services->inscricoes->minhas($personId), static fn(array $c): bool => $area->isOurs($c['programa_id']));
        $photo = $personId !== null && $isVolunteer && $area->services->programas->foto($area->program) !== null ? $area->services->fotos->ler($personId) : null;
        return [
            'registration_open' => $isRegistrationOpen,
            'open_events' => array_map(static fn(array $c): array => [
                'code' => $c['codigo'], 'name' => $c['nome'], 'audience' => $c['publico'] === Publico::TODOS->value ? null : $c['publico_rotulo'], 'opens_at' => VolunteerArea::moment($c['abre_em']), 'closes_at' => VolunteerArea::moment($c['fecha_em']),
                'parts' => array_map(static fn(array $r): array => [
                    'code' => $r['codigo'], 'name' => $r['nome'], 'first_day' => $r['inicio'], 'last_day' => $r['fim'], 'on_site' => $r['conclusao'] === 'presenca',
                ], $c['rodadas']),
            ], $open),
            'contact' => $area->contact(),
            // Null for a visitor, for an account that is not connected to anybody yet, and for all before registration opens.
            'me' => $personId === null ? null : [
                'first_name' => $area->firstName($personId),
                'registration' => $registration,
                // Why HR removed their photo, while they have not sent another. No e-mail tells them.
                'photo_removed' => $photo['removida']['motivo'] ?? null,
                // Or why HR chose the one they have. An e-mail sent them to this page (AvisoFoto).
                'photo_changed' => $photo['trocada']['motivo'] ?? null,
                // They are asked for their CPF again. An e-mail sent them to this page (AvisoCpf), and says no more than that there is news.
                'cpf_asked_again' => $area->services->cpfInformado->pedidoDeNovo($personId),
                'education' => !$isUnknown || !$isVolunteer ? null : [
                    'card' => CardView::card($area->services->perfil->cartao($personId, $area->program, CardView::service('education'))),
                    'privacy' => CardView::privacy($area->services->perfil->privacidade($personId, $area->program)),
                ],
                'signups' => array_values(array_map(static fn(array $c): ?array => SignupEndpoints::status($area, $c['campanha_id'], $personId), $signups)),
            ],
        ];
    }
}
