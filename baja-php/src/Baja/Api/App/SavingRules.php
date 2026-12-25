<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Auth\Csrf;

/**
 * What a request that changes something must prove, besides the permission.
 *
 * The browser sends the login cookie with every request to our site, whoever
 * caused it. So the cookie alone does not prove that the person pressed
 * "Salvar" on our page: another site they have open could have sent the
 * request in their name. Each rule here stops that on its own; a mistake in
 * one leaves the others standing.
 */
final class SavingRules
{
    /** The form name of the app's token (Baja\Auth\Csrf). Not the judge area's. */
    public const CSRF_FORM = 'app';

    /** The token GET /api/app/session gives, to be sent as X-CSRF-Token. */
    public static function token(): string
    {
        return Csrf::token(self::CSRF_FORM);
    }

    /**
     * @param array<string, mixed> $server $_SERVER
     * @param string $ownOrigin the app's own address, e.g. https://app.example.test
     * @throws ApiError
     */
    public static function check(array $server, string $ownOrigin): void
    {
        // Browsers write these two headers themselves; a page cannot forge
        // them. Either may be missing (an old browser, plain http), and then
        // the token below still decides.
        $origin = $server['HTTP_ORIGIN'] ?? null;
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if (($origin !== null && $origin !== $ownOrigin) || ($site !== null && $site !== 'same-origin')) {
            throw new ApiError(403, ApiError::FOREIGN_ORIGIN, 'Nada foi salvo: o pedido veio de outro site.');
        }

        // The header only, never a field of the body: another site cannot
        // make a browser send a header of its own invention.
        if (!Csrf::isValid(self::CSRF_FORM, $server['HTTP_X_CSRF_TOKEN'] ?? null)) {
            throw new ApiError(403, ApiError::CSRF, 'Nada foi salvo: a sessão mudou desde que a página abriu. Tente de novo.');
        }

        // An ordinary HTML form cannot send JSON.
        $type = strtolower(trim(explode(';', (string) ($server['CONTENT_TYPE'] ?? ''))[0]));
        if ($type !== 'application/json') {
            throw new ApiError(415, ApiError::JSON_REQUIRED, 'Nada foi salvo: o pedido precisa ser enviado em JSON.');
        }
    }

    /**
     * The JSON object sent.
     *
     * @return array<string, mixed>
     * @throws ApiError
     */
    public static function body(string $raw): array
    {
        $body = json_decode($raw, false, 32);
        if (!$body instanceof \stdClass) {
            throw new ApiError(400, ApiError::INVALID_JSON, 'Nada foi salvo: o conteúdo enviado não é um objeto JSON.');
        }
        return json_decode($raw, true, 32);
    }
}
