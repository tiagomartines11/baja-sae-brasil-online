<?php
declare(strict_types=1);

namespace Baja\Tests\Support;

use Baja\Auth\ForumAccount;
use Baja\Auth\ForumAccounts;
use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;

/**
 * A forum that a test makes up: who has an account, under which name, and
 * whether it answers at all.
 *
 *     UserAccounts::useForum(new FakeForum(['ana' => 700001]));
 */
final class FakeForum implements ForumAccounts
{
    public bool $answers = true;

    /** @param array<string, int> $accounts the account's number by the name it has now */
    public function __construct(public array $accounts)
    {
    }

    public function accountNamed(string $username): ?ForumAccount
    {
        $this->orRefuse();
        foreach ($this->accounts as $name => $number) {
            if (UserQuery::isSameName((string) $name, $username)) {
                return new ForumAccount($number, (string) $name);
            }
        }
        return null;
    }

    public function namesOf(array $numbers): array
    {
        $this->orRefuse();
        return array_intersect_key(array_map(strval(...), array_flip($this->accounts)), array_flip($numbers));
    }

    private function orRefuse(): void
    {
        if (!$this->answers) {
            throw new Recusado(Recusado::FORUM, 'Não consegui consultar o fórum agora. Tente de novo em alguns minutos.');
        }
    }
}
