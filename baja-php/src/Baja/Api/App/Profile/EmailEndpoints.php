<?php
declare(strict_types=1);

namespace Baja\Api\App\Profile;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\StricterLimit;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;

/**
 * More than one e-mail address in the profile (BAJAAPP-135). The main one is
 * the forum's, and is changed there.
 *
 *     POST   profile/email          e-mails a link to this address. The same one again: another link
 *     DELETE profile/email          removes it, also while it waits for its link
 *     POST   profile/email/confirm  they opened the link
 *
 * An address travels only in a body. That it is on somebody else's record is
 * never said here: the services tell HR.
 */
final class EmailEndpoints
{
    private const PATH = '/api/app/profile/email';

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            // Each one may be an e-mail to a stranger. The services allow five new addresses a day.
            new Endpoint('POST', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::ask(...)), limit: new StricterLimit('profile-email', perAccount: 15, perAddress: 60)),
            new Endpoint('DELETE', self::PATH, Access::forumAccount(), VolunteerArea::handler(self::remove(...))),
            new Endpoint('POST', self::PATH . '/confirm', Access::forumAccount(), VolunteerArea::handler(self::confirm(...))),
        ];
    }

    private static function ask(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        $area->services->emailsPessoa->pedir($personId, $area->program, self::email($request));
        return self::card($area, $personId);
    }

    private static function remove(VolunteerArea $area, Request $request): array
    {
        $personId = $area->person($request);
        $email = self::email($request);
        $isWaiting = false;
        foreach ($area->services->perfil->cartao($personId, $area->program, 'contato')['dados']['emails'] as $onFile) {
            $isWaiting = $isWaiting || ($onFile['email'] === Pessoas::email($email) && $onFile['esperando']);
        }
        $isWaiting ? $area->services->emailsPessoa->cancelar($personId, $email) : $area->services->emailsPessoa->remover($personId, $email);
        return self::card($area, $personId);
    }

    private static function confirm(VolunteerArea $area, Request $request): array
    {
        $secret = $request->body['secret'] ?? null;
        try {
            $area->services->emailsPessoa->confirmar(is_string($secret) ? $secret : '', $area->account($request->caller()));
        } catch (Recusado $refused) {
            // Its words say that the account may be the wrong one, which is the usual reason.
            throw $refused->motivo === Recusado::LINK_INVALIDO ? new ApiError(422, ApiError::INVALID_LINK, $refused->getMessage()) : $refused;
        }
        return ['confirmed' => true];
    }

    private static function email(Request $request): string
    {
        $email = $request->body['email'] ?? null;
        return is_string($email) ? $email : throw ApiError::invalidFields(['email' => 'Escreva o e-mail.']);
    }

    private static function card(VolunteerArea $area, int $personId): array
    {
        return ['card' => CardView::card($area->services->perfil->cartao($personId, $area->program, 'contato'))];
    }
}
