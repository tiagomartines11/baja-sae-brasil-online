<?php

namespace Baja\Model;

use Baja\Fila\QueueSettings;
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
     * phpBB's number for "nobody is logged in" (Anonymous); 0 is how our own
     * code says the same.
     */
    private const FORUM_ANONYMOUS = 1;

    /**
     * The row of a forum account, by the account's number: THE way to find who
     * is logged in. The number never changes and is never given to somebody
     * else; a name can change hands, so it does not say who a person is
     * (docs/rbac.md, "Whose row is it").
     */
    public function findOneByForumAccount(?int $number, ?ConnectionInterface $con = null): ?User
    {
        return $number === null || $number <= self::FORUM_ANONYMOUS ? null : $this->filterByForumUserId($number)->findOne($con);
    }

    /**
     * The user with exactly this name, for a name that was typed or stored.
     * Never for the name of a forum session: see findOneByForumAccount().
     * Capital letters do not count, accents do, as in the forum, where the
     * names come from.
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
        // MySQL answers with an error, not with "nobody", for letters that the column cannot hold.
        if ($username === null || $username === '' || !QueueSettings::fitsColumn($username)) {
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
