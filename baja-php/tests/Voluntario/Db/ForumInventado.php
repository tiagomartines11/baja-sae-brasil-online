<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\ContaForum;
use Baja\Pessoa\ContasForum;
use Baja\Voluntario\Servicos;

/**
 * A made-up forum, for the tests that need a person's forum account
 * (BAJAAPP-119): the username there becomes their login in the judge area.
 * Each account is made by the test. No test asks the real forum.
 */
trait ForumInventado
{
    /** @var array<int, string> the made-up forum: account number => username */
    private array $forum = [];

    protected function novaRequisicao(): void
    {
        parent::novaRequisicao();
        $this->s = new Servicos($this->banco, $this->clock, new class($this->forum) implements ContasForum {
            public function __construct(private array &$contas)
            {
            }

            public function buscar(int $forumUserId): ?ContaForum
            {
                return isset($this->contas[$forumUserId]) ? new ContaForum($forumUserId, $this->contas[$forumUserId], "conta$forumUserId@exemplo.invalid", true, '2099-01-02') : null;
            }
        });
    }

    /** Somebody with a forum account called $usuario, whose name starts with "zzrbac_" so that the tests' cleaning finds the login. */
    protected function comConta(string $nome, string $usuario): int
    {
        $pessoa = $this->novata($nome);
        $this->forum[$this->s->pessoas->contaForum($pessoa)] = $usuario;
        $this->doPrograma($pessoa);
        return $pessoa;
    }

    /** HR only reaches people their program knows. A rank in it is enough. */
    protected function doPrograma(int $pessoa): void
    {
        $this->s->ficha->darCargo($pessoa, $this->cargo('juiz'), '2099-01-01', 'Teste', null);
    }

    protected function login(string $usuario): ?User
    {
        return UserQuery::create()->findOneByUsername($usuario);
    }
}
