<?php
declare(strict_types=1);

namespace Baja\Pessoa;

/** Where forum accounts are read from. The real one is Baja\Auth\PhpbbContas; tests use a made-up one. */
interface ContasForum
{
    /**
     * @return ContaForum|null null when there is no such account, or it is not an active person's
     * @throws Recusado FORUM when the forum's database does not answer
     */
    public function buscar(int $forumUserId): ?ContaForum;
}
