<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Auth\PhpbbSessionShim;
use Baja\Model\User;
use Baja\Model\UserQuery;

/**
 * The person making the request, as the forum's session says.
 *
 * Two separate registers are involved. The forum knows who the person is
 * ($forumUserId). Our `user` table says who has roles here, under that
 * number, never under the name: a name can pass to somebody else. And
 * most people, volunteers above all, are not in it: $user is then null. That
 * is normal, and nothing here ever creates the row.
 */
final class Caller
{
    public function __construct(
        /** phpbb_users.user_id. Not user.user_id, which is $user->getUserId(). */
        public readonly int $forumUserId,
        /**
         * The name of the `user` row when there is one, and the forum's when
         * there is not. The two differ after somebody changes their name on the
         * forum, and everything saved here (the logs, the lap counting) goes on
         * under the row's name: one person, one name.
         */
        public readonly string $username,
        public readonly ?User $user,
    ) {
    }

    /** The person behind this request's cookies, or null when nobody is logged in. */
    public static function fromForumSession(): ?self
    {
        // Reads the forum's cookies and session row into $GLOBALS['user'].
        // bootstrap.php does it for every other page; here it waits until the
        // Dispatcher has counted the request, and an error becomes JSON.
        require_once dirname(__DIR__, 3) . '/phpbb_login.php';
        $session = $GLOBALS['user'] ?? null;
        if (!$session instanceof PhpbbSessionShim || $session->data['username'] === '') {
            return null;
        }
        $user = UserQuery::create()->findOneByForumAccount($session->data['user_id']);
        return new self($session->data['user_id'], $user === null ? $session->data['username'] : (string) $user->getUsername(), $user);
    }
}
