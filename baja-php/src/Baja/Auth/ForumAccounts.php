<?php
declare(strict_types=1);

namespace Baja\Auth;

use Baja\Pessoa\Recusado;

/**
 * What UserAccounts asks the forum. PhpbbUsernames answers from the forum's
 * database; the tests have a forum of their own (tests/Support/FakeForum.php).
 */
interface ForumAccounts
{
    /**
     * The account of a person with exactly this name (capital letters do not
     * count), or null. Robots, "Anonymous" and accounts that are switched off
     * are nobody.
     *
     * @throws Recusado when the forum does not answer
     */
    public function accountNamed(string $username): ?ForumAccount;

    /**
     * The names these accounts have now. An account that is gone is left out.
     *
     * @param int[] $numbers
     * @return array<int, string> the name by the account's number
     * @throws Recusado when the forum does not answer
     */
    public function namesOf(array $numbers): array;
}
