<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\Formulario\Dono;

/**
 * "Minha inscrição" in one event, ?event=<code>.
 *
 *     GET  signup            the form while it is open, and what was sent
 *     PUT  signup/draft      as they go
 *     POST signup            "Enviar", the first time or to change it
 *     POST signup/withdraw   leaves one part of the event, or all of it
 */
final class SignupEndpoints
{
    private const PATH = '/api/app/volunteer/signup';
    /** The code HR gives the event's campaign: not personal, so it may be in the address. */
    private const EVENT = ['event' => ['/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/', true]];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $do): Endpoint
            => new Endpoint($method, self::PATH . $path, Access::forumAccount(), VolunteerArea::handler($do), query: self::EVENT);
        return [
            $endpoint('GET', '', self::open(...)),
            $endpoint('PUT', '/draft', self::saveDraft(...)),
            $endpoint('POST', '', self::send(...)),
            $endpoint('POST', '/withdraw', self::withdraw(...)),
        ];
    }

    /**
     * The person's sign-up in one event, as they may know it; null when they
     * never started one.
     *
     * @return array<string, mixed>|null
     */
    public static function status(VolunteerArea $area, int $campaignId, int $personId): ?array
    {
        $signup = $area->services->inscricoes->ler($campaignId, $personId);
        if ($signup === null) {
            return null;
        }
        $campaign = $area->services->campanhas->ler($campaignId);
        return [
            'event' => ['code' => $campaign['codigo'], 'name' => $campaign['nome']],
            // Closed, the answers cannot change. Withdrawing still can.
            'is_open' => $area->isOpen($campaign),
            'state' => ['rascunho' => 'draft', 'enviada' => 'sent', 'cancelada' => 'withdrawn'][$signup['estado']],
            'sent_at' => VolunteerArea::moment($signup['enviada_em']),
            // They began to change it and did not press "Enviar" again.
            'has_unsent_changes' => $signup['estado'] !== 'rascunho' && ($signup['envio']['estado'] ?? null) === 'rascunho',
            'parts' => array_map(static fn(array $c): array => [
                'code' => $c['codigo'], 'name' => $c['nome'], 'state' => $c['estado'], 'label' => $c['rotulo'], 'contact' => $c['contato'],
            ], $signup['candidaturas']),
        ];
    }

    private static function open(VolunteerArea $area, Request $request): array
    {
        $campaign = $area->campaign($request->query['event']);
        $campaignId = (int) $campaign['campanha_id'];
        $personId = $area->person($request);
        $signup = $area->services->inscricoes->ler($campaignId, $personId);
        $sent = $signup === null ? null : $area->services->envios->ultimo(Dono::inscricao($signup['inscricao_id']));
        $screen = $area->isOpen($campaign) ? $area->services->inscricoes->formulario($campaignId, $personId) : null;
        return [
            'event' => ['code' => $campaign['codigo'], 'name' => $campaign['nome'], 'closes_at' => VolunteerArea::moment($campaign['fecha_em'])],
            'registration' => RegistrationEndpoints::status($area, $personId),
            'signup' => self::status($area, $campaignId, $personId),
            'sent_answers' => $sent === null ? [] : FormView::answers($area->services->envios->ler((int) $sent['envio_id'])),
            // Null once it is closed: what was sent can still be read.
            'form' => $screen === null ? null : FormView::form($screen['formulario']),
            'privacy' => $screen === null ? null : FormView::text($screen['privacidade']),
            'answers' => (object) ($screen['valores'] ?? []),
        ] + Drafts::earlier($screen);
    }

    private static function saveDraft(VolunteerArea $area, Request $request): array
    {
        $campaignId = (int) $area->campaign($request->query['event'])['campanha_id'];
        $personId = $area->person($request);
        return Drafts::save($request, static fn(array $answers, ?int $from) => $area->services->inscricoes->salvarRascunho($campaignId, $personId, $answers, $from));
    }

    private static function send(VolunteerArea $area, Request $request): array
    {
        $campaignId = (int) $area->campaign($request->query['event'])['campanha_id'];
        $personId = $area->person($request);
        $sent = $area->services->inscricoes->enviar($campaignId, $personId, Drafts::number($request, 'version_id'), Drafts::number($request, 'privacy_id'), Drafts::answers($request));
        return ['signup' => self::status($area, $campaignId, $personId), 'warnings' => $sent['avisos']];
    }

    /** {"part": "presencial"} leaves that one, {"part": null} leaves the event. */
    private static function withdraw(VolunteerArea $area, Request $request): array
    {
        $campaignId = (int) $area->campaign($request->query['event'])['campanha_id'];
        $personId = $area->person($request);
        if (!array_key_exists('part', $request->body)) {
            throw ApiError::invalidFields(['part' => 'Diga de que parte quer desistir.']);
        }
        $part = $request->body['part'];
        try {
            if ($part === null) {
                $area->services->inscricoes->cancelar($campaignId, $personId);
            } else {
                // Looked up among the person's own, so nobody can name another's.
                $own = array_column($area->services->inscricoes->ler($campaignId, $personId)['candidaturas'] ?? [], 'candidatura_id', 'codigo');
                $area->services->inscricoes->desistir(is_string($part) ? $own[$part] ?? 0 : 0, $personId);
            }
        } catch (Recusado $refused) {
            throw $refused->motivo === Recusado::ESTADO ? new ApiError(409, ApiError::NOT_POSSIBLE_NOW, 'Esta parte do evento já terminou, então não dá mais para desistir dela.') : $refused;
        }
        return ['signup' => self::status($area, $campaignId, $personId)];
    }
}
