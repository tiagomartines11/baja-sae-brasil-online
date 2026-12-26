<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Rbac\Scope\ScopeNode;

/** What a handler receives, once every check has passed. */
final class Request
{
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

    /** The caller, for an endpoint that requires login. */
    public function caller(): Caller
    {
        return $this->caller ?? throw ApiError::notLoggedIn();
    }
}
