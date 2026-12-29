<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Rbac\Scope\ScopeNode;

/** What a handler receives, once every check has passed. */
final class Request
{
    /** @var list<\Closure(): void> */
    private array $afterwards = [];

    /**
     * @param ?Caller $caller null only with Access::anyone(), when nobody is logged in
     * @param ?ScopeNode $place where, when the endpoint has a Place. It exists.
     * @param array<string, string> $query the address's parameters
     * @param array<string, mixed> $body the JSON sent; [] for a GET. Only
     *        known to be a JSON object: the handler checks each value and
     *        throws ApiError::invalidFields() for the wrong ones.
     */
    public function __construct(
        public readonly ?Caller $caller,
        public readonly ?ScopeNode $place = null,
        public readonly array $query = [],
        public readonly array $body = [],
    ) {
    }

    /**
     * Work to do once the app has its answer, with nobody waiting for it. It
     * runs only when the handler returned: not after an ApiError. It must
     * handle its own errors, since there is no answer left to carry them.
     *
     * @param \Closure(): void $work
     */
    public function afterAnswer(\Closure $work): void
    {
        $this->afterwards[] = $work;
    }

    /** @return list<\Closure(): void> */
    public function afterwards(): array
    {
        return $this->afterwards;
    }

    /** The caller, for an endpoint that requires login. */
    public function caller(): Caller
    {
        return $this->caller ?? throw ApiError::notLoggedIn();
    }
}
