<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\ApiLogger;
use Baja\Api\RateLimiter;
use Baja\Api\Resultados\ApiError as ResultadosApiError;
use Baja\Api\Resultados\Endpoint as ResultadosEndpoint;
use Baja\Api\Resultados\Query;
use Baja\Auth\PhpbbSessionShim;
use Baja\Auth\SessionStoreException;
use Baja\Evento\EventLocked;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Session;
use Baja\Url;

/**
 * Runs one request of /api/app/, from the address to the JSON answer.
 *
 * In this order, stopping at the first that fails:
 *
 *   1. address and method        404, 405
 *   2. ceiling per address, when
 *      there is a session cookie 429
 *      sent by another site      403
 *   3. session                   401 when the endpoint needs login; 403 when
 *                                the page loads with another login's token
 *   4. limit per person, and the
 *      endpoint's own, if any   429
 *   5. place, from the address   400 (its shape)
 *   6. permission there          403, the same whether the place exists or not
 *   7. rules for saving          403, 415
 *   8. body                      413 (its size), 400
 *   9. the endpoint's handler
 *
 * The answer is JSON and never cached, except for a file that a handler gives
 * on purpose (Content). A page of HTML or a redirect,
 * which older code called by a handler might produce, becomes a 500
 * (serve() and Session::useForApi()).
 */
final class Dispatcher
{
    /** @var \Closure(): ?Caller */
    private \Closure $findCaller;
    private Limits $limits;

    /**
     * @param Endpoint[] $endpoints
     * @param ?\Closure(): ?Caller $findCaller tests put a person of their own here
     */
    public function __construct(private array $endpoints, ?\Closure $findCaller = null, ?Limits $limits = null)
    {
        $this->findCaller = $findCaller ?? Caller::fromForumSession(...);
        $this->limits = $limits ?? Limits::real();
    }

    /** Answers the request PHP is handling now. */
    public function serve(): void
    {
        ini_set('display_errors', 'Off');
        ApiLogger::initRequest();

        // Code that ends the request by itself (die(), exit, a fatal error)
        // skips everything below. What it printed is dropped and a JSON error
        // is sent in its place.
        $answered = false;
        ob_start();
        register_shutdown_function(static function () use (&$answered): void {
            if (!$answered) {
                self::send(self::internalError());
            }
        });

        $answer = $this->respond($_SERVER, (string) file_get_contents('php://input'));
        $answered = true;
        self::send($answer);
        foreach ($answer->afterwards as $work) {
            $work();
        }
    }

    /**
     * @param array<string, mixed> $server $_SERVER
     * @param string $rawBody the body as sent
     */
    public function respond(array $server, #[\SensitiveParameter] string $rawBody = ''): Answer
    {
        ob_start();
        try {
            return $this->run($server, $rawBody);
        } catch (ApiError $error) {
            return new Answer($error->status, $error->body(), $error->headers);
        } catch (ResultadosApiError $error) {
            return new Answer($error->status, $error->body());
        } catch (SessionStoreException $error) {
            // Not "you are not logged in": the person may well be.
            ApiLogger::error('App API: the forum session could not be read', $error);
            $unavailable = new ApiError(503, ApiError::UNAVAILABLE, 'O servidor está indisponível. Tente de novo em instantes.');
            return new Answer(503, $unavailable->body());
        } catch (\Throwable $error) {
            if (EventLocked::in($error) !== null) {
                $ended = ApiError::eventFinished();
                return new Answer($ended->status, $ended->body());
            }
            ApiLogger::error('App API failed', $error);
            return self::internalError();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    private function run(array $server, #[\SensitiveParameter] string $rawBody): Answer
    {
        $endpoint = $this->find((string) ($server['REQUEST_URI'] ?? ''), (string) ($server['REQUEST_METHOD'] ?? ''));

        // nginx makes REMOTE_ADDR the visitor's real address; no header the
        // visitor sends is trusted (RateLimiter::clientIdentifier()).
        $address = RateLimiter::clientIdentifier($server);
        // Without a session cookie it is a visitor, and countCaller() below
        // has the visitors' own limit. What that one refuses must not use up
        // the address's, which the people logged in there share.
        if (!$endpoint->withoutLogin && PhpbbSessionShim::hasSessionCookie()) {
            $this->limits->countAddress($address);
        }
        SavingRules::checkSite($server);

        // An endpoint without login never learns who is logged in.
        $caller = $endpoint->withoutLogin ? null : ($this->findCaller)();
        Session::useForApi($caller?->user);
        ApiLogger::setUser($caller?->user);
        $this->limits->countCaller($caller, $address, $endpoint->saves(), $endpoint->isPicture);
        if ($caller === null && $endpoint->access->needsLogin()) {
            throw ApiError::notLoggedIn();
        }
        if ($endpoint->limit !== null) {
            $this->limits->countStricter($endpoint->limit, $caller, $address);
        }
        if (!$endpoint->saves() && !$endpoint->withoutLogin) {
            SessionToken::checkLoading($server);
        }

        $query = Query::parse((string) ($server['QUERY_STRING'] ?? ''), $endpoint->parameters());
        $place = $endpoint->place?->node($query);
        $this->checkPlace($endpoint, $caller, $place);

        $body = [];
        if ($endpoint->saves()) {
            $app = rtrim(Url::subdomain('app'), '/');
            $endpoint->withoutLogin ? SavingRules::checkWithoutLogin($server, $app) : SavingRules::check($server, $app);
            BodySize::check($endpoint->path, $rawBody);
            $body = SavingRules::body($rawBody);
        }

        $request = new Request($caller, $place, $query, $body);
        $result = ($endpoint->handler)($request);
        // A file or a body. What is left for after the answer goes with both.
        return $result instanceof Content
            ? new Answer(200, [], content: $result, afterwards: $request->afterwards())
            : new Answer(200, $result, afterwards: $request->afterwards());
    }

    private function find(string $uri, string $method): Endpoint
    {
        $path = explode('?', $uri, 2)[0];
        $allowed = [];
        foreach ($this->endpoints as $endpoint) {
            if ($endpoint->path === $path) {
                if ($endpoint->method === $method) {
                    return $endpoint;
                }
                $allowed[] = $endpoint->method;
            }
        }
        if ($allowed === []) {
            throw ApiError::notFound();
        }
        throw new ApiError(405, ApiError::METHOD_NOT_ALLOWED, 'Método não permitido.', headers: ['Allow' => implode(', ', $allowed)]);
    }

    private function checkPlace(Endpoint $endpoint, ?Caller $caller, ?ScopeNode $place): void
    {
        $permissions = $endpoint->access->permissions;
        if ($permissions !== []) {
            // Also false for a place that does not exist: the same answer.
            if ($place === null || array_filter($permissions, static fn(Permission $p): bool => Authorization::can($caller?->user, $p, $place)) === []) {
                throw ApiError::forbidden();
            }
        } elseif ($place !== null && !Authorization::services()->tree->exists($place)) {
            throw ApiError::notFound('Este lugar não existe.');
        }
    }

    private static function internalError(): Answer
    {
        return new Answer(500, (new ApiError(500, ApiError::INTERNAL_ERROR, 'Erro interno. Tente de novo em instantes.'))->body());
    }

    private static function send(Answer $answer): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (headers_sent()) {
            return;
        }
        header_remove('Location');
        http_response_code($answer->status);
        header('Content-Type: ' . ($answer->content->type ?? 'application/json; charset=utf-8'));
        header('Cache-Control: private, ' . ($answer->content === null ? 'no-store' : 'max-age=' . $answer->content->keptFor));
        foreach ($answer->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $answer->content->bytes ?? ResultadosEndpoint::encode($answer->body);
    }
}
