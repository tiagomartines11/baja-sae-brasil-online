<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * One endpoint of /api/app/: its address, who may call it, and what it does.
 *
 *     new Endpoint(
 *         method:  'GET',
 *         path:    '/api/app/provas',
 *         access:  Access::permission(Permission::PROVA_ENTER_SCORES),
 *         place:   Place::prova(),
 *         handler: fn(Request $request): array => ['name' => ...],
 *     )
 *
 * That is all an endpoint writes. Session, limits, permission, the rules for
 * saving, reading the body and answering errors are the Dispatcher's, the
 * same for all of them. docs/app-api.md shows a complete example.
 */
final class Endpoint
{
    public const SAVING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param \Closure(Request): array<string, mixed>|Content $handler returns the JSON body, or a file, or throws ApiError
     * @param ?Place $place required with Access::permission()
     * @param array<string, array{0: string, 1: bool}> $query other parameters of
     *        the address, as in Baja\Api\Resultados\Query::parse(). Never
     *        personal data: addresses end up in logs and in the history.
     * @param ?StricterLimit $limit on top of the limits every endpoint has
     * @param bool $savesWithoutLogin it saves for somebody not logged in. Only
     *        when the body carries its own proof, such as the secret of a link
     *        we e-mailed. The login is then not even looked at, so another
     *        site gains nothing from the browser's cookie (SavingRules).
     * @param bool $isPicture a list asks for many of them at once, so they have
     *        a count of their own (Limits::USER_PICTURES)
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly Access $access,
        public readonly \Closure $handler,
        public readonly ?Place $place = null,
        public readonly array $query = [],
        public readonly ?StricterLimit $limit = null,
        public readonly bool $savesWithoutLogin = false,
        public readonly bool $isPicture = false,
    ) {
        if ($method !== 'GET' && !in_array($method, self::SAVING_METHODS, true)) {
            throw new \LogicException("Unknown method $method for $path");
        }
        // What nginx sends to app-api/index.php (baja-web.conf.template).
        if (preg_match('#^/api/app/[A-Za-z0-9/_-]+$#', $path) !== 1) {
            throw new \LogicException("Not an address of this API: $path");
        }
        if ($access->permission !== null && $place === null) {
            throw new \LogicException("$method $path asks for a permission without saying where (place)");
        }
        if ($isPicture && $method !== 'GET') {
            throw new \LogicException("$method $path is no picture: it may save");
        }
        if ($savesWithoutLogin && ($method === 'GET' || $access->name !== 'anyone' || $limit === null)) {
            throw new \LogicException("$method $path saves without login: it must be anyone()'s, and have a limit of its own");
        }
    }

    /** Whether calling it may change something. */
    public function saves(): bool
    {
        return $this->method !== 'GET';
    }

    /** @return array<string, array{0: string, 1: bool}> every parameter the address may have */
    public function parameters(): array
    {
        return ($this->place?->parameters ?? []) + $this->query;
    }
}
