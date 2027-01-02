<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\App\Hr\HrArea;
use Baja\Api\Resultados\Query;
use Baja\Auth\ForumResume;
use Baja\Auth\LoginCsrf;
use Baja\Auth\StaffCookie;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Baja\Url;

/**
 * GET /api/app/session: who am I, and what does the page need to go on?
 *
 * Answers everybody. The first call every page makes, and the one it repeats
 * to notice that the session ended or that somebody else logged in.
 *
 * ?resume=1 says that the page may leave for the forum and come back, to get
 * a "Lembrar-me" session back. Only a page that is just opening sends it: one
 * with a half-filled form must not leave, and offering the trip uses up the
 * loop guard (ForumResume), so it is only offered to who will take it.
 * The one with the form has login.background_resume_url instead, always there
 * when "Lembrar-me" can work.
 */
final class SessionEndpoint
{
    /** Where the forum sends the browser after a login: one fixed page of the app. */
    public const RETURN_PATH = '/entrar/retorno';

    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'GET',
            path: '/api/app/session',
            access: Access::anyone(),
            handler: self::answer(...),
            query: ['resume' => [Query::FLAG, false]],
        );
    }

    /** @return array<string, mixed> */
    public static function answer(Request $request): array
    {
        $user = $request->caller?->user;

        // The cookie that lets staff past the results cache. Logging in lands
        // on the app, so this is where it is first set, as bootstrap.php does
        // for the older pages.
        StaffCookie::sync($user);

        if ($request->caller === null) {
            return [
                'logged_in' => false,
                'user' => null,
                'permissions' => [],
                'csrf_token' => null,
                'login' => self::loginForm(isset($request->query['resume']) ? ForumResume::offerToApp() : null),
                'logout_url' => null,
                'keep_alive_url' => null,
            ];
        }

        return [
            'logged_in' => true,
            'user' => [
                'username' => $request->caller->username,
                // Whose marks are waiting on this phone (attendance): it says nothing about who it is, and stays the same when they change their name.
                'code' => $user === null ? null : (string) $user->getUserId(),
                'has_account' => $user !== null,
                'has_roles' => Authorization::isStaff($user),
                // A link too: who has the permission on a whole program is HR, and leads nothing by that.
                // Who led an activity marks who came for two more days, when the permission has already ended.
                'leads_activity' => array_filter(Authorization::nodesGiving($user, Permission::VOLUNTARIO_DEMAND), static fn(ScopeNode $node): bool => $node->type === ScopeType::ATIVIDADE) !== []
                    || ($user !== null && HrArea::services()->presencas->lideraAlgo($user)),
            ],
            // Only hints, to draw menus. Every endpoint checks for itself.
            'permissions' => array_values(array_map(
                static fn(Permission $permission): string => $permission->value,
                array_filter(Permission::cases(), static fn(Permission $permission): bool => Authorization::canAnywhere($user, $permission))
            )),
            'csrf_token' => SessionToken::current(),
            // Also now: "entrar com outra conta", when somebody else logged in
            // while a form was open. The forum replaces the session.
            'login' => self::loginForm(null),
            'logout_url' => LogoutEndpoint::forumLogoutUrl(),
            'keep_alive_url' => ForumResume::keepAliveUrl(),
        ];
    }

    /** @return array<string, ?string> what the app's login page needs */
    private static function loginForm(?string $resumeUrl): array
    {
        return [
            'action' => Url::forum('/app.php/baja/login?redirect=' . rawurlencode(Url::subdomain('app', self::RETURN_PATH))),
            'csrf_token' => LoginCsrf::token(),
            'register_url' => Url::forum('/ucp.php?mode=register'),
            'forgot_password_url' => Url::forum('/ucp.php?mode=sendpassword'),
            'forum_login_url' => Url::forum('/ucp.php?mode=login'),
            'resume_url' => $resumeUrl,
            'background_resume_url' => ForumResume::backgroundResumeUrl(),
        ];
    }
}
