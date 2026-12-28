<?php
declare(strict_types=1);

namespace Baja\Api\App\Profile;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Content;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\StricterLimit;
use Baja\Api\App\Volunteer\Drafts;
use Baja\Api\App\Volunteer\VolunteerArea;

/**
 * The photo of a volunteer (BAJAAPP-141). docs/voluntarios.md, "Photos",
 * says who may see one.
 *
 *     GET    photo?code=&size=   the picture itself: the only address any photo has
 *     PUT    profile/photo       the person sends theirs
 *     DELETE profile/photo       and deletes it
 *
 * The page cuts the square and makes it smaller, so it fits in a normal
 * request, as base64. The service trusts none of that and does it again.
 */
final class PhotoEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', '/api/app/photo', Access::forumAccount(), VolunteerArea::handler(self::see(...)), query: [
                // Random, and new with each photo: it says nothing about the person.
                'code' => ['/^[0-9a-f]{32}$/', true], 'size' => ['/^(small|large)$/', true],
            ], isPicture: true),
            new Endpoint('PUT', '/api/app/profile/photo', Access::forumAccount(), VolunteerArea::handler(self::send(...)), limit: new StricterLimit('photo', perAccount: 60, perAddress: 600)),
            new Endpoint('DELETE', '/api/app/profile/photo', Access::forumAccount(), VolunteerArea::handler(self::delete(...))),
        ];
    }

    /** "There is no such photo" and "you may not see it" are the same 404. */
    private static function see(VolunteerArea $area, Request $request): Content
    {
        $photo = $area->services->fotos->abrir(
            $request->query['code'], $request->query['size'] === 'small' ? 'pequena' : 'grande', $area->personOf($request->caller()), $request->caller()->user
        );
        return new Content($photo['tipo'], $photo['conteudo'], keptFor: 300);
    }

    private static function send(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        self::card($area, $personId);
        $sent = $request->body['photo'] ?? null;
        $photo = is_string($sent) ? base64_decode($sent, true) : false;
        if ($photo === false || $photo === '') {
            throw ApiError::invalidFields(['photo' => 'Escolha uma foto.']);
        }
        $area->services->perfil->registrarCiencia($personId, $area->program, Drafts::number($request, 'privacy_id'));
        CardView::saving('photo', static fn(): array => $area->services->fotos->salvar($personId, $photo));
        return ['card' => self::card($area, $personId)];
    }

    private static function delete(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        self::card($area, $personId);
        $area->services->fotos->apagar($personId);
        return ['card' => self::card($area, $personId)];
    }

    /**
     * Also for somebody who is only now asking to be a volunteer, and has no
     * such card in "Meu perfil" yet.
     *
     * @throws ApiError 404 when this program asks for no photo
     */
    private static function card(VolunteerArea $area, int $personId): array
    {
        $cards = array_column($area->services->voluntariado->situacao($personId, $area->program)['cartoes'], null, 'codigo');
        return CardView::card($cards['foto'] ?? throw ApiError::notFound('Este programa não pede foto.'));
    }
}
