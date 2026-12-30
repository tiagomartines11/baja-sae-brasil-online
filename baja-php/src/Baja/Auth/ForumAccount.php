<?php
declare(strict_types=1);

namespace Baja\Auth;

/** An account of the forum, as far as the `user` table cares: its number, and the name it has now. */
final class ForumAccount
{
    public function __construct(
        /** phpbb_users.user_id. It never changes, and is never given to another account. */
        public readonly int $number,
        /** As the forum shows it. It may change, and then somebody else may take the old one. */
        public readonly string $username,
    ) {
    }
}
