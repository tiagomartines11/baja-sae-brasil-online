<?php
declare(strict_types=1);

namespace Baja\Tests\Support;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Content;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\StricterLimit;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Session;

/**
 * Endpoints that exist only in the tests.
 *
 * No screen saves anything yet, but the rules for saving have to be proven
 * before the first one does. So the tests give the Dispatcher this list in
 * place of the real one (Baja\Api\App\Endpoints), which does not know these.
 */
final class AppTestEndpoints
{
    /** How many times a saving endpoint really ran: a refused request must leave it alone. */
    public static int $saved = 0;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $save = static function (Request $request): array {
            self::$saved++;
            return ['saved' => $request->body, 'by' => $request->caller()->forumUserId];
        };
        $misbehave = static fn(string $name, \Closure $handler): Endpoint
            => new Endpoint('GET', "/api/app/test/$name", Access::forumAccount(), $handler);

        return [
            new Endpoint('GET', '/api/app/test/open', Access::anyone(), static fn(Request $request): array => ['ok' => true]),
            new Endpoint('GET', '/api/app/test/me', Access::forumAccount(), static fn(Request $request): array => [
                'forum_user_id' => $request->caller()->forumUserId,
                'username' => $request->caller()->username,
                'has_account' => $request->caller()->user !== null,
            ]),
            new Endpoint('POST', '/api/app/test/save', Access::forumAccount(), $save),
            new Endpoint('PUT', '/api/app/test/save', Access::forumAccount(), $save),
            new Endpoint('POST', '/api/app/test/save-without-login', Access::anyone(), static function (Request $request): array {
                self::$saved++;
                return ['saved' => $request->body, 'by' => $request->caller?->username];
            }, limit: new StricterLimit('test-visitor', perAccount: 3, perAddress: 3), withoutLogin: true),
            new Endpoint('GET', '/api/app/test/load-without-login', Access::anyone(), static fn(Request $request): array => ['by' => $request->caller?->username],
                limit: new StricterLimit('test-visitor-load', perAccount: 3, perAddress: 3), withoutLogin: true),
            new Endpoint('POST', '/api/app/test/seldom', Access::forumAccount(), $save, limit: new StricterLimit('test-seldom', perAccount: 2, perAddress: 4)),
            new Endpoint('PATCH', '/api/app/test/save', Access::forumAccount(), $save),
            new Endpoint('DELETE', '/api/app/test/save', Access::forumAccount(), $save),
            new Endpoint('POST', '/api/app/test/scores', Access::permission(Permission::PROVA_ENTER_SCORES), $save, Place::prova()),
            new Endpoint('POST', '/api/app/test/later', Access::forumAccount(), static function (Request $request): array {
                $request->afterAnswer(static function (): void {
                    self::$saved++;
                });
                return ['ok' => true];
            }),
            // A file, alone and with work for after the answer.
            new Endpoint('GET', '/api/app/test/file', Access::forumAccount(), static fn(): Content => new Content('image/webp', 'the bytes', keptFor: 300)),
            new Endpoint('GET', '/api/app/test/file-later', Access::forumAccount(), static function (Request $request): Content {
                $request->afterAnswer(static function (): void {
                    self::$saved++;
                    // Seen from outside the web server (NeverHtmlTest).
                    $trace = getenv('APP_TEST_WORK_DONE');
                    is_string($trace) && touch($trace);
                });
                return new Content('image/webp', 'the bytes', keptFor: 300);
            }),
            new Endpoint('POST', '/api/app/test/form', Access::forumAccount(), static function (Request $request): array {
                throw ApiError::invalidFields(['name' => 'Informe o nome.']);
            }),
            new Endpoint('GET', '/api/app/test/old-current-user', Access::anyone(), static fn(Request $request): array => [
                'username' => Session::getCurrentUserOrNull()?->getUsername(),
            ]),

            // Handlers that do what an API must never do, on purpose.
            $misbehave('dies', static function (): array {
                die('<html><body>Acesso negado</body></html>');
            }),
            $misbehave('redirects', static function (): array {
                header('Location: http://juiz.baja.local/login.php');
                exit;
            }),
            $misbehave('prints', static function (): array {
                echo '<b>Warning</b>: something on line 1';
                return ['ok' => true];
            }),
            $misbehave('throws', static function (): array {
                throw new \RuntimeException('SELECT secret FROM somewhere');
            }),
            $misbehave('fatal', static function (): array {
                eval('class TwiceDeclared {} class TwiceDeclared {}');
                return ['ok' => true];
            }),
            $misbehave('old-login-check', static function (): array {
                Session::getCurrentUser();
                return ['ok' => true];
            }),
            $misbehave('old-permission-check', static function (): array {
                Authorization::require(Permission::EVENTO_MANAGE, ScopeNode::platform());
                return ['ok' => true];
            }),
        ];
    }
}
