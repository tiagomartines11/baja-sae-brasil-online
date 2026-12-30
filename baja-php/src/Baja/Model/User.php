<?php

namespace Baja\Model;

use Baja\Model\Base\User as BaseUser;
use Baja\Model\Map\UserTableMap;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for representing a row from the 'user' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 */
class User extends BaseUser
{
    // What a user may do is not in this row any more: it is their RBAC
    // grants (user_role, docs/rbac.md, BAJAAPP-76). The `permissions`
    // column is frozen for one release as the way back, and is still
    // read for one thing only: a team's own queue code,
    // {EVT}_FILA_{n}_{team} (Baja\Fila\Fila), which is not a role.

    /**
     * Does this row belong to a forum account? One that does not gives nothing
     * to anybody, whatever roles are written on it (docs/rbac.md).
     */
    public function isTied(): bool
    {
        return $this->getForumUserId() !== null;
    }

    /**
     * The table's unique index follows the column's collation, which ignores
     * accents, while UserQuery::findOneByUsername() does not. So a name can
     * be "not found" and still be refused by the index. This says so in
     * words, before the database answers with an error.
     *
     * @throws UsernameTaken
     */
    public function preSave(?ConnectionInterface $con = null): bool
    {
        $username = (string) $this->getUsername();
        if ($username !== '' && $this->isColumnModified(UserTableMap::COL_USERNAME)) {
            // On purpose by the database's own rule, not findOneByUsername().
            $query = UserQuery::create()->filterByUsername($username);
            if (!$this->isNew()) {
                $query->filterByUserId($this->getUserId(), Criteria::NOT_EQUAL);
            }
            $existing = $query->findOne($con);
            if ($existing !== null) {
                throw new UsernameTaken($username, (string) $existing->getUsername());
            }
        }
        return parent::preSave($con);
    }
}
