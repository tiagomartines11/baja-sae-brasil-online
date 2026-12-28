<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\Profile\CardView;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\AceiteRegras;
use Baja\Voluntario\EstadoPublico;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * "Minha inscrição" in one event, ?event=<code>.
 *
 *     GET  signup            the form while it is open, what the profile
 *                            still needs before it, and what was sent
 *     PUT  signup/draft      as they go
 *     POST signup            "Enviar", the first time or to change it
 *     POST signup/withdraw   leaves one part of the event, or all of it
 *     POST signup/confirm    "Confirmar que vou", for who got a place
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
            $endpoint('POST', '/confirm', self::confirm(...)),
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
        // Empty for everybody until the result is published.
        $items = $area->services->itens->listas(array_column($signup['candidaturas'], 'candidatura_id'));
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
                'explanation' => $c['explicacao'],
                'confirm' => ($item = self::toConfirm($items[$c['candidatura_id']] ?? [])) === null ? null : ['deadline' => VolunteerArea::moment($item['prazo']), 'is_late' => $item['atrasado']],
                'to_do' => ItemEndpoints::toDo($area, $items[$c['candidatura_id']] ?? []),
                'activities' => ActivitiesEndpoints::inShort($area, $c['candidatura_id'], $personId, $items[$c['candidatura_id']] ?? []),
            ], $signup['candidaturas']),
        ];
    }

    /**
     * Of what a person with a place still has to do, the confirmation of the
     * place; null when it is done, or when HR does not ask for one.
     *
     * @param list<array<string, mixed>> $items see Itens::da()
     * @return array<string, mixed>|null
     */
    private static function toConfirm(array $items): ?array
    {
        return array_values(array_filter($items, static fn(array $i): bool => $i['tipo'] === 'confirmacao' && !$i['feito']))[0] ?? null;
    }

    private static function open(VolunteerArea $area, Request $request): array
    {
        $campaign = $area->campaign($request->query['event']);
        $campaignId = (int) $campaign['campanha_id'];
        $personId = $area->person($request);
        $signup = $area->services->inscricoes->ler($campaignId, $personId);
        $sent = $signup === null ? null : $area->services->envios->ultimo(Dono::inscricao($signup['inscricao_id']));
        [$screen, $refusal] = $area->isOpen($campaign) ? self::form($area, $campaignId, $personId) : [null, null];
        $situation = $area->services->voluntariado->situacao($personId, (string) $campaign['programa_id']);
        $missing = RegistrationEndpoints::missing($screen['faltas'] ?? []);
        $cards = array_map(CardView::card(...), $situation['cartoes']);
        return [
            'event' => ['code' => $campaign['codigo'], 'name' => $campaign['nome'], 'closes_at' => VolunteerArea::moment($campaign['fecha_em'])],
            'registration' => RegistrationEndpoints::status($area, $personId, $situation),
            'signup' => self::status($area, $campaignId, $personId),
            'sent_answers' => $sent === null ? [] : FormView::answers($area->services->envios->ler((int) $sent['envio_id'])),
            'not_for_them' => $refusal,
            'missing' => $missing,
            'cards' => array_values(array_filter($cards, static fn(array $card): bool => in_array($card['code'], array_column($missing, 'card'), true))),
            // Always, and not only when it is missing: the form shows it in short, with a way to change it.
            'history' => $screen === null ? null : array_column($cards, null, 'code')['history'] ?? null,
            'profile_privacy' => CardView::privacy($situation['privacidade']),
            'teams' => ['has_tie' => $screen['equipes']['tem_vinculo'] ?? null, 'text' => $screen['equipes']['texto'] ?? null],
            // Asked here only of who did not agree when they registered: people from an old spreadsheet, or everybody after a new version.
            'rules' => FormView::rules($screen['regras'] ?? null),
            // Null once it is closed: what was sent can still be read.
            'form' => $screen === null ? null : FormView::form($screen['formulario']),
            'privacy' => $screen === null ? null : FormView::text($screen['privacidade']),
            'answers' => (object) ($screen['valores'] ?? []),
        ] + Drafts::earlier($screen);
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} the form, or why it is not for this person */
    private static function form(VolunteerArea $area, int $campaignId, int $personId): array
    {
        try {
            return [$area->services->inscricoes->formulario($campaignId, $personId), null];
        } catch (Recusado $refused) {
            return $refused->motivo === Recusado::ESTADO ? [null, $refused->getMessage()] : throw $refused;
        }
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
        $teams = $request->body['teams'] ?? null;
        if (!array_key_exists('teams', $request->body) || ($teams !== null && !is_array($teams))) {
            throw ApiError::invalidFields(['teams' => 'Diga se a sua ligação com equipes continua igual.']);
        }
        $teams = $teams === null ? null : CardView::received('teams', $teams);
        try {
            $sent = $area->services->inscricoes->inscrever($campaignId, $personId, Drafts::number($request, 'version_id'), Drafts::number($request, 'privacy_id'), Drafts::answers($request), $teams, Drafts::rulesId($request));
        } catch (RespostasInvalidas $invalid) {
            // What is not a question of the form gets the page's name.
            $names = ['equipes' => 'teams', AceiteRegras::CAMPO => 'rules'];
            throw new RespostasInvalidas(array_combine(array_map(static fn(string $f): string => $names[explode('.', $f)[0]] ?? $f, array_keys($invalid->erros)), $invalid->erros));
        }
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

    /**
     * {"part": "presencial"}. Confirming twice is not an error: they may have
     * the page open on the phone and on the computer.
     *
     * Before the result is published everybody gets the same refusal, so that
     * trying it does not tell anybody whether they were selected.
     */
    private static function confirm(VolunteerArea $area, Request $request): array
    {
        $campaignId = (int) $area->campaign($request->query['event'])['campanha_id'];
        $personId = $area->person($request);
        $part = $request->body['part'] ?? null;
        if (!is_string($part)) {
            throw ApiError::invalidFields(['part' => 'Diga que parte quer confirmar.']);
        }
        // Looked up among the person's own, so nobody can name another's.
        $own = array_column($area->services->inscricoes->ler($campaignId, $personId)['candidaturas'] ?? [], null, 'codigo')[$part] ?? throw new Recusado(Recusado::NAO_EXISTE, 'Inscrição não encontrada.');
        if ($own['estado'] !== EstadoPublico::CONFIRMADO->value) {
            $item = self::toConfirm($area->services->itens->da($own['candidatura_id']))
                ?? throw new ApiError(409, ApiError::NOT_POSSIBLE_NOW, 'Não dá para confirmar por aqui agora. Recarregue a página.');
            $area->services->itens->confirmar($item['item_id'], $own['candidatura_id']);
        }
        return ['signup' => self::status($area, $campaignId, $personId)];
    }
}
