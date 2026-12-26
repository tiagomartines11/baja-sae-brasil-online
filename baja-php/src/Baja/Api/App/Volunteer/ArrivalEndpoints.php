<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\StricterLimit;
use Baja\Pessoa\Recusado;

/**
 * "Is this you?": which person a forum account is. Asked once per account.
 *
 *     arrive     somebody already on file, if the forum confirmed their address
 *     start      "É minha primeira vez"
 *     ask-link   "Já fui voluntário": e-mails a link to the address on file
 *     read-link  they opened a link we e-mailed: whom it was sent to
 *     use-link   "Sou eu": connects the account by that link
 *     stop       "Parar de receber convites", from an e-mail, without login
 *
 * When we cannot tell who somebody is, the answer is the same whatever the
 * reason, and so is the one of ask-link: nobody finds out here which
 * addresses are on file.
 */
final class ArrivalEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $saves = static fn(string $what, \Closure $do, ?StricterLimit $limit = null): Endpoint
            => new Endpoint('POST', "/api/app/volunteer/$what", Access::forumAccount(), VolunteerArea::handler($do), limit: $limit);
        return [
            $saves('arrive', self::arrive(...)),
            $saves('start', self::start(...)),
            $saves('ask-link', self::askLink(...), new StricterLimit('volunteer-link', perAccount: 5, perAddress: 20)),
            // POST, although it saves nothing: the secret goes in the body, not in the address.
            $saves('read-link', self::readLink(...)),
            $saves('use-link', self::useLink(...)),
            new Endpoint(
                'POST', '/api/app/volunteer/stop', Access::anyone(), VolunteerArea::handler(self::stop(...)),
                limit: new StricterLimit('volunteer-stop', perAccount: 30, perAddress: 30), savesWithoutLogin: true
            ),
        ];
    }

    private static function arrive(VolunteerArea $area, Request $request): array
    {
        $who = $area->services->contas->entrar($area->account($request->caller()), $area->program);
        return ['first_name' => $who === null ? null : $area->firstName($who['pessoa_id']), 'connected_now' => $who['conectada_agora'] ?? false];
    }

    private static function start(VolunteerArea $area, Request $request): array
    {
        $name = trim(self::text($request, 'name', 'Escreva o seu nome completo.'));
        try {
            $personId = $area->services->contas->criar($area->account($request->caller()), $name, $area->program);
        } catch (Recusado $refused) {
            throw $refused->motivo === Recusado::VALOR_INVALIDO ? ApiError::invalidFields(['name' => $refused->getMessage()]) : $refused;
        }
        return ['first_name' => $area->firstName($personId)];
    }

    private static function askLink(VolunteerArea $area, Request $request): array
    {
        $email = trim(self::text($request, 'email', 'Escreva o seu e-mail.'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            throw ApiError::invalidFields(['email' => 'Confira o e-mail: ele parece incompleto.']);
        }
        $area->services->contas->pedirLink($email, $area->program);
        // Nothing about what happened: the page always says the same.
        return ['asked' => true];
    }

    private static function readLink(VolunteerArea $area, Request $request): array
    {
        $link = $area->services->contas->lerLink(self::secret($request), $area->account($request->caller()));
        if ($link === null) {
            throw new ApiError(422, ApiError::INVALID_LINK, 'Este link não vale mais.');
        }
        return ['first_name' => $link['primeiro_nome'], 'already_connected' => $link['ja_conectada'], 'event_name' => $link['campanha']['nome'] ?? null];
    }

    private static function useLink(VolunteerArea $area, Request $request): array
    {
        $personId = $area->services->contas->usarLink(self::secret($request), $area->account($request->caller()), $area->program);
        return ['first_name' => $area->firstName($personId)];
    }

    private static function stop(VolunteerArea $area, Request $request): array
    {
        $area->services->convites->parar(self::secret($request));
        return ['stopped' => true];
    }

    private static function secret(Request $request): string
    {
        $secret = $request->body['secret'] ?? null;
        return is_string($secret) ? $secret : throw new ApiError(422, ApiError::INVALID_LINK, 'Este link está incompleto. Abra de novo o do e-mail.');
    }

    private static function text(Request $request, string $field, string $whenMissing): string
    {
        $text = $request->body[$field] ?? null;
        return is_string($text) && trim($text) !== '' ? $text : throw ApiError::invalidFields([$field => $whenMissing]);
    }
}
