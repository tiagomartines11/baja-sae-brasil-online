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
 * ($forumUserId, $username). Our `user` table says who has roles here, and
 * most people, volunteers above all, are not in it: $user is then null. That
 * is normal, and nothing here ever creates the row.
 */
final class Caller
{
    public function __construct(
        /** phpbb_users.user_id. Not user.user_id, which is $user->getUserId(). */
        public readonly int $forumUserId,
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
        $username = $session->data['username'];
        return new self($session->data['user_id'], $username, self::userNamed($username));
    }

    /** The `user` row with exactly this name; capital letters do not count, as on the forum. */
    public static function userNamed(string $username): ?User
    {
        if ($username === '') {
            return null;
        }
        $user = UserQuery::create()->findOneByUsername($username);
        return $user !== null && self::isSameName((string) $user->getUsername(), $username) ? $user : null;
    }

    public static function isSameName(string $one, string $other): bool
    {
        return mb_strtolower($one, 'UTF-8') === mb_strtolower($other, 'UTF-8');
    }
}
