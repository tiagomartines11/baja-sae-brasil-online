<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Auth\Csrf;

/**
 * The token that belongs to one login: csrf_token of GET /api/app/session,
 * sent back by the page as X-CSRF-Token.
 *
 * To save, it is required, and proves that our own page made the request
 * (SavingRules).
 *
 * To load, it is optional, and says which login the page was opened with. Two
 * people share a browser: Ana has a page open, and Bia logs in in another
 * window. The browser now sends Bia's cookie with whatever Ana's page asks
 * for, so without this her page would receive Bia's data and show it under
 * Ana's name. A page that has just opened has no token yet, and nothing of
 * anybody's on the screen: it may load without one.
 */
final class SessionToken
{
    /** The form name of the app's token (Baja\Auth\Csrf). Not the judge area's. */
    private const FORM = 'app';

    public static function current(): string
    {
        return Csrf::token(self::FORM);
    }

    /** @param array<string, mixed> $server $_SERVER */
    public static function isCurrent(array $server): bool
    {
        return Csrf::isValid(self::FORM, $server['HTTP_X_CSRF_TOKEN'] ?? null);
    }

    /**
     * @param array<string, mixed> $server $_SERVER
     * @throws ApiError
     */
    public static function checkLoading(array $server): void
    {
        if (isset($server['HTTP_X_CSRF_TOKEN']) && !self::isCurrent($server)) {
            throw new ApiError(403, ApiError::CSRF, 'Nada foi carregado: a sessão mudou desde que a página abriu. Tente de novo.');
        }
    }
}
