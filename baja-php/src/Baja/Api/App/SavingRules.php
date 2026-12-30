<?php
declare(strict_types=1);

namespace Baja\Api\App;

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
    /**
     * @param array<string, mixed> $server $_SERVER
     * @param string $ownOrigin the app's own address, e.g. https://app.example.test
     * @throws ApiError
     */
    public static function check(array $server, string $ownOrigin): void
    {
        // Either header may be missing (an old browser, plain http), and then
        // the token below still decides.
        self::checkOrigin($server, $server['HTTP_ORIGIN'] ?? $ownOrigin, $ownOrigin);

        // The header only, never a field of the body: another site cannot
        // make a browser send a header of its own invention.
        if (!SessionToken::isCurrent($server)) {
            throw new ApiError(403, ApiError::CSRF, 'Nada foi salvo: a sessão mudou desde que a página abriu. Tente de novo.');
        }

        self::checkJson($server);
    }

    /**
     * For Endpoint::$withoutLogin. Nobody is logged in, so there is no
     * token, and no cookie to abuse either: what the request may do comes
     * only from the secret in its body, which another site does not have.
     * Origin must be there and be ours: every current browser sends it.
     *
     * @param array<string, mixed> $server $_SERVER
     * @throws ApiError
     */
    public static function checkWithoutLogin(array $server, string $ownOrigin): void
    {
        self::checkOrigin($server, $server['HTTP_ORIGIN'] ?? null, $ownOrigin);
        self::checkJson($server);
    }

    /** Browsers write these two headers themselves; a page cannot forge them. */
    private static function checkOrigin(array $server, ?string $origin, string $ownOrigin): void
    {
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if ($origin !== $ownOrigin || ($site !== null && $site !== 'same-origin')) {
            throw new ApiError(403, ApiError::FOREIGN_ORIGIN, 'Nada foi salvo: o pedido veio de outro site.');
        }
    }

    /**
     * For every request, before it is counted against whoever is logged in.
     * A page of another site can make the browser send requests here, with the
     * person's cookie; they must not use up the person's own limit. "none" is
     * an address the person opened. An old browser does not send the header.
     *
     * @param array<string, mixed> $server $_SERVER
     * @throws ApiError
     */
    public static function checkSite(array $server): void
    {
        if (!in_array($server['HTTP_SEC_FETCH_SITE'] ?? 'none', ['same-origin', 'none'], true)) {
            throw new ApiError(403, ApiError::FOREIGN_ORIGIN, 'O pedido veio de outro site.');
        }
    }

    /** An ordinary HTML form cannot send JSON. */
    private static function checkJson(array $server): void
    {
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
    public static function body(#[\SensitiveParameter] string $raw): array
    {
        // Read once. An object and a list both become an array in PHP, so the
        // first character tells them apart.
        $body = str_starts_with(ltrim($raw, " \t\r\n"), '{') ? json_decode($raw, true, 32) : null;
        if (!is_array($body)) {
            throw new ApiError(400, ApiError::INVALID_JSON, 'Nada foi salvo: o conteúdo enviado não é um objeto JSON.');
        }
        return $body;
    }
}
