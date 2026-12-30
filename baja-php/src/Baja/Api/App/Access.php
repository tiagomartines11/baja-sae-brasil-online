<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Rbac\Permission\Permission;

/**
 * Who may call an endpoint of /api/app/. Every endpoint names one of the
 * three; there is no default (Endpoint's constructor requires it).
 *
 *   anyone()          logged in or not
 *   forumAccount()    whoever is logged in on the forum. Most volunteers have
 *                     no row in our `user` table and must not get one, so the
 *                     handler works with the forum's id and username
 *                     (Caller), and Caller::$user may be null.
 *   permission(...)   whoever holds this permission at the place the address
 *                     names (Endpoint's $place), as Baja\Rbac\Authorization
 *                     decides. With two permissions, either one is enough
 */
final class Access
{
    private function __construct(
        /** The same word the contract has in x-access (docs/app-api.yaml). */
        public readonly string $name,
        /** @var Permission[] one of them is enough; empty: no permission is asked for */
        public readonly array $permissions = [],
    ) {
    }

    public static function anyone(): self
    {
        return new self('anyone');
    }

    public static function forumAccount(): self
    {
        return new self('forum_account');
    }

    public static function permission(Permission ...$oneOf): self
    {
        return new self('permission:' . implode('|', array_map(static fn(Permission $p): string => $p->value, $oneOf)), $oneOf);
    }

    public function needsLogin(): bool
    {
        return $this->name !== 'anyone';
    }
}
