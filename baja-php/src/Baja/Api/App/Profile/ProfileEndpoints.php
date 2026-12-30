<?php
declare(strict_types=1);

namespace Baja\Api\App\Profile;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\Drafts;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Perfil\ListasFormacao;

/**
 * "Meu perfil", for everybody with a forum account (BAJAAPP-135). The rules
 * are in Baja\Perfil; docs/voluntarios.md explains them.
 *
 *     GET    profile                who they are, and the cards they have
 *     GET    profile/card?card=     one card, as it is now
 *     PUT    profile/card?card=     saves that card, and nothing else
 *     POST   profile/suggestions    courses or schools, while they type one
 *     DELETE profile/kept-answers   the diet kept for the next event
 */
final class ProfileEndpoints
{
    private const PATH = '/api/app/profile';
    private const CARD = ['card' => ['/^[a-z]{1,20}$/', true]];

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::read(...))),
            new Endpoint('GET', self::PATH . '/card', Access::forumAccount(), VolunteerArea::handler(self::readCard(...)), query: self::CARD),
            new Endpoint('PUT', self::PATH . '/card', Access::forumAccount(), VolunteerArea::handler(self::saveCard(...)), query: self::CARD),
            // Not a change. What somebody types about themselves does not belong in an address.
            new Endpoint('POST', self::PATH . '/suggestions', Access::forumAccount(), VolunteerArea::handler(self::suggest(...))),
            new Endpoint('DELETE', self::PATH . '/kept-answers', Access::forumAccount(), VolunteerArea::handler(self::deleteKept(...))),
        ];
    }

    private static function read(VolunteerArea $area, Request $request): array
    {
        $area->requireOpenRegistration();
        $profile = $area->services->perfil->ler($area->person($request), $area->program);
        $top = $profile['topo'];
        return [
            'top' => ['name' => $top['nome'], 'call_me' => $top['chamar'], 'initials' => $top['iniciais'], 'roles' => $top['papeis']],
            'privacy' => CardView::privacy($profile['privacidade']),
            'cards' => array_map(CardView::card(...), $profile['cartoes']),
        ];
    }

    private static function readCard(VolunteerArea $area, Request $request): array
    {
        return CardView::card($area->services->perfil->cartao($area->person($request), $area->program, CardView::service($request->query['card'] ?? '')));
    }

    private static function suggest(VolunteerArea $area, Request $request): array
    {
        $area->person($request);
        [$field, $text] = [$request->body['field'] ?? null, $request->body['text'] ?? null];
        if (!in_array($field, ['course', 'school'], true) || !is_string($text)) {
            throw ApiError::invalidFields(['field' => 'Diga se é um curso ou uma escola.']);
        }
        if (mb_strlen($text) > ListasFormacao::MAXIMO) {
            throw ApiError::invalidFields(['text' => 'Use até ' . ListasFormacao::MAXIMO . ' letras para procurar.']);
        }
        $education = $area->services->formacao;
        return ['names' => array_column($field === 'course' ? $education->cursos($area->program, $text) : $education->escolas($text), 'nome')];
    }

    private static function saveCard(VolunteerArea $area, Request $request): array
    {
        $code = $request->query['card'] ?? '';
        $version = $request->body['version'] ?? null;
        if (!is_string($version)) {
            throw ApiError::invalidFields(['version' => 'Falta a versão.']);
        }
        $data = CardView::received($code, $request->body['data'] ?? null);
        $personId = $area->person($request);
        $saved = CardView::saving($code, static fn(): array => $area->services->perfil->salvar(
            $personId, $area->program, CardView::service($code), $version, Drafts::number($request, 'privacy_id'), $data
        ));
        $suggestions = [];
        foreach ($saved['sugestoes'] as $field => $better) {
            $suggestions[CardView::fieldName($code, $field)] = $better;
        }
        return ['card' => CardView::card($saved), 'suggestions' => (object) $suggestions];
    }

    private static function deleteKept(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        $card = static fn(): array => CardView::card($area->services->perfil->cartao($personId, $area->program, 'preferencias'));
        $card(); // Refused here for somebody who does not have this card.
        $area->services->guardadas->apagar($personId);
        // The whole card: its version changed too, and the page may save it next.
        return ['card' => $card()];
    }
}
