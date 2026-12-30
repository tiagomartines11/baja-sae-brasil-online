<?php
declare(strict_types=1);

namespace Baja\Auth;

use Baja\Fila\Fila;
use Baja\Fila\QueueSettings;
use Baja\Model\User;
use Baja\Model\UsernameTaken;
use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * The only code that creates a row of `user` (docs/rbac.md, "Whose row is it").
 *
 * Each row belongs to one forum account, and keeps its number. So a name that
 * somebody typed is first looked up on the forum: without an account there is
 * no row, and when the forum does not answer nothing is created.
 *
 * WHY THE NUMBER. A name on the forum can be changed, and then anybody can
 * register the old one. By the name, they would receive the roles of the
 * person who had it before. The number stays with the account for good.
 */
final class UserAccounts
{
    /** user.username */
    private const LONGEST_NAME = 45;

    private static ?ForumAccounts $testForum = null;

    public function __construct(private ForumAccounts $forum)
    {
    }

    public static function forRequest(): self
    {
        return new self(self::$testForum ?? new PhpbbUsernames());
    }

    /** Tests only: ask this forum instead of the real one. Null goes back to the real one. */
    public static function useForum(?ForumAccounts $forum): void
    {
        self::$testForum = $forum;
    }

    /**
     * The row of whoever has this name on the forum, created now if they never had one.
     *
     * @throws AccountRefused|UsernameTaken with a message to show; nothing was written
     */
    public function rowNamed(string $username, ?ConnectionInterface $con = null): User
    {
        return $this->rowOf($this->accountNamed($username), $con);
    }

    /**
     * The forum account with this name.
     *
     * @throws AccountRefused when there is none, or the forum does not answer
     */
    public function accountNamed(string $username): ForumAccount
    {
        try {
            $account = $this->forum->accountNamed($username);
            if ($account !== null) {
                return $account;
            }
            $newName = $this->newNameOf($username);
        } catch (Recusado $noAnswer) {
            throw new AccountRefused($noAnswer->getMessage(), 0, $noAnswer);
        }
        throw new AccountRefused($newName === null
            ? "O usuário \"$username\" não existe no fórum. Confira o nome e tente de novo."
            : "\"$username\" mudou de nome no fórum e agora é \"$newName\". Use o nome novo.");
    }

    /**
     * The row of this forum account, saved and tied to it.
     *
     * @throws AccountRefused|UsernameTaken with a message to show; nothing was written
     */
    public function rowOf(ForumAccount $account, ?ConnectionInterface $con = null): User
    {
        $own = UserQuery::create()->findOneByForumAccount($account->number, $con);
        if ($own !== null) {
            return $own; // Maybe under an old name: that is the name in our logs, so it stays.
        }
        $row = UserQuery::create()->findOneByUsername($account->username, $con);
        if ($row === null) {
            $this->assertNameFits($account->username);
            $row = (new User())->setUsername($account->username);
        } else {
            $this->assertCanBeTied($row, $account);
        }
        $row->setForumUserId($account->number)->save($con);
        return $row;
    }

    /**
     * For the pages that list users: the name each of them has on the forum
     * now, only of those who have another name here.
     *
     * @param iterable<User> $users
     * @return array<int, string> by user_id; empty when the forum does not answer
     */
    public function changedNames(iterable $users): array
    {
        $rows = [];
        foreach ($users as $user) {
            if ($user->isTied()) {
                $rows[(int) $user->getForumUserId()] = $user;
            }
        }
        try {
            $names = $this->forum->namesOf(array_keys($rows));
        } catch (Recusado) {
            return []; // Already in the error log. The page is still useful without this.
        }
        $changed = [];
        foreach ($names as $number => $name) {
            if (!UserQuery::isSameName($name, (string) $rows[$number]->getUsername())) {
                $changed[(int) $rows[$number]->getUserId()] = $name;
            }
        }
        return $changed;
    }

    /** Somebody typed a name that our pages show, but that its owner no longer uses on the forum. */
    private function newNameOf(string $username): ?string
    {
        $row = UserQuery::create()->findOneByUsername($username);
        if ($row === null || !$row->isTied()) {
            return null;
        }
        $number = (int) $row->getForumUserId();
        $name = $this->forum->namesOf([$number])[$number] ?? null;
        return $name === null || UserQuery::isSameName($name, $username) ? null : $name;
    }

    /**
     * There is a row with the account's name, and it is not the account's.
     *
     * Tied to another account, that person changed their name and this one took
     * it. Tied to nobody, it may be this person's row from before the numbers
     * existed, or that of somebody who had the name before: only a person can
     * tell, so a row that would hand over any access waits for
     * scripts/vincular-contas.php.
     */
    private function assertCanBeTied(User $row, ForumAccount $account): void
    {
        $name = $account->username;
        if ($row->isTied()) {
            throw new AccountRefused("Aqui, \"$name\" é o nome antigo de outra pessoa, que mudou de nome no fórum. Quem usa esse nome agora precisa de outro para ser cadastrado.");
        }
        if (Authorization::services()->authorizer->activeGrants((int) $row->getUserId()) !== [] || Fila::codigosDeEquipe($row) !== []) {
            throw new AccountRefused("O usuário \"$name\" já tem acessos aqui, mas não está ligado a uma conta do fórum. Peça a um administrador do servidor para conferir de quem é e ligar (scripts/vincular-contas.php).");
        }
    }

    private function assertNameFits(string $username): void
    {
        if (mb_strlen($username) > self::LONGEST_NAME || !QueueSettings::fitsColumn($username)) {
            throw new AccountRefused("O nome \"$username\" é longo demais ou tem letras que este sistema não guarda.");
        }
    }
}
