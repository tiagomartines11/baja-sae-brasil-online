<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Auth\LoginCsrf;
use Baja\Auth\PhpbbSessionShim;
use Baja\Auth\StaffCookie;
use Baja\Url;

/**
 * POST /api/app/logout: our half of logging out, what Session::endSession()
 * does for the older pages. The session itself is the forum's to end: the
 * browser goes to logout_url next, and does so even when this call fails
 * (GET /api/app/session gives the same address).
 */
final class LogoutEndpoint
{
    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'POST',
            path: '/api/app/logout',
            access: Access::forumAccount(),
            handler: self::answer(...),
        );
    }

    /** @return array<string, mixed> */
    public static function answer(Request $request): array
    {
        // Our cached copy of the session: without this it would go on
        // answering "logged in" for up to SESSION_CACHE_TTL_SECONDS, to
        // whoever kept a copy of the cookies.
        $session = $GLOBALS['user'] ?? null;
        if ($session instanceof PhpbbSessionShim) {
            $session->session_kill();
        }
        StaffCookie::clear();

        return ['logout_url' => self::forumLogoutUrl()];
    }

    /** The forum's logout, coming back to the app's front page. */
    public static function forumLogoutUrl(): string
    {
        return Url::forum(
            '/app.php/baja/logout?redirect=' . rawurlencode(Url::subdomain('app', '/'))
            . '&csrf=' . rawurlencode(LoginCsrf::token())
        );
    }
}
