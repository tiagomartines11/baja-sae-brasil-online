<?php

namespace Baja\Model;

use Baja\Model\Base\UserQuery as BaseUserQuery;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for performing query and update operations on the 'user' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 */
class UserQuery extends BaseUserQuery
{
    /**
     * The user with exactly this name. Capital letters do not count, accents
     * do, as in the forum, where the names come from.
     *
     * The column's collation is looser than that (it ignores accents), so
     * the row the database finds is compared again here. The other methods
     * Propel offers for this column (filterByUsername() and so on) still
     * follow the collation: to find who a name belongs to, use this one.
     *
     * An empty name is nobody: it is how "no forum session" is written.
     */
    public function findOneByUsername(?string $username, ?ConnectionInterface $con = null): ?User
    {
        if ($username === null || $username === '') {
            return null;
        }
        $user = $this->filterByUsername($username)->findOne($con);
        return $user !== null && self::isSameName((string) $user->getUsername(), $username) ? $user : null;
    }

    public static function isSameName(string $one, string $other): bool
    {
        return mb_strtolower($one, 'UTF-8') === mb_strtolower($other, 'UTF-8');
    }
}
