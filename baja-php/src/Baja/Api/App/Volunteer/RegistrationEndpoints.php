<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Profile\CardView;
use Baja\Api\App\Request;
use Baja\Voluntario\EstadoCadastro;

/**
 * Becoming a volunteer (BAJAAPP-135). There is no form: what HR needs is in
 * the profile, and the page asks only for what is missing from it.
 *
 *     GET  registration   where they stand, what is missing, and the cards
 *     POST registration   saves these cards and asks HR, all of it or nothing
 */
final class RegistrationEndpoints
{
    private const PATH = '/api/app/volunteer/registration';
    private const REASONS = ['falta' => 'missing', 'corrigir' => 'wrong', 'confirmar' => 'confirm'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::open(...))),
            new Endpoint('POST', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::send(...))),
        ];
    }

    /**
     * Where the request stands. Null: they never asked.
     *
     * @param array<string, mixed>|null $situation of Voluntariado::situacao(), when it was already read
     * @return array{state: string, label: string, sent_at: ?string, message: ?string}|null
     */
    public static function status(VolunteerArea $area, int $personId, ?array $situation = null): ?array
    {
        $s = $situation ?? $area->services->voluntariado->situacao($personId, $area->program);
        return $s['estado'] === null ? null : ['state' => $s['estado'], 'label' => $s['rotulo'], 'sent_at' => VolunteerArea::moment($s['pedido_em']), 'message' => $s['mensagem']];
    }

    /**
     * What the profile still needs, for the page.
     *
     * @param list<array<string, string>> $missing "faltas" of a service
     * @return list<array{card: string, field: string, reason: string, message: string, why: string}>
     */
    public static function missing(array $missing): array
    {
        return array_map(static fn(array $f): array => [
            'card' => $code = CardView::code($f['cartao']), 'field' => CardView::fieldName($code, $f['campo']),
            'reason' => self::REASONS[$f['motivo']], 'message' => $f['mensagem'], 'why' => $f['porque'],
        ], $missing);
    }

    private static function open(VolunteerArea $area, Request $request): array
    {
        $area->requireOpenRegistration();
        $personId = $area->person($request);
        $s = $area->services->voluntariado->situacao($personId, $area->program);
        return [
            'status' => self::status($area, $personId, $s),
            'contact' => $area->contact(),
            'asks_motivation' => $s['pede_motivacao'],
            'missing' => self::missing($s['faltas']),
            'rules' => FormView::rules($s['regras']),
            'privacy' => CardView::privacy($s['privacidade']),
            'cards' => array_map(CardView::card(...), $s['cartoes']),
        ];
    }

    private static function send(VolunteerArea $area, Request $request): array
    {
        $cards = $request->body['cards'] ?? null;
        $motivation = $request->body['motivation'] ?? null;
        if (!is_array($cards) || ($motivation !== null && !is_string($motivation))) {
            throw ApiError::invalidFields(['cards' => 'Faltam os dados.']);
        }
        $received = [];
        foreach ($cards as $code => $card) {
            $received[CardView::service((string) $code)] = ['versao' => $card['version'] ?? '', 'dados' => CardView::received((string) $code, $card['data'] ?? null)];
        }
        // entrar(): the address in the forum may have changed since the last visit.
        $who = $area->services->contas->entrar($area->account($request->caller()), $area->program);
        $personId = $who['pessoa_id'] ?? $area->person($request);
        $sent = CardView::saving(null, static fn(): array => $area->services->voluntariado->pedir($personId, $area->program, Drafts::number($request, 'privacy_id'), $received, $motivation, Drafts::rulesId($request)));
        return ['state' => $sent['estado'], 'label' => EstadoCadastro::from($sent['estado'])->rotulo(), 'warnings' => $sent['avisos']];
    }
}
