<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;

/**
 * Publishing the result of a round (BAJAAPP-119). Before it, the people of
 * the round read "Inscrito", and have no items and no reminders. Done once:
 * who is called from the waitlist later sees it at once.
 */
final class Publicacao
{
    /**
     * @throws \Baja\Pessoa\Recusado SEM_PERMISSAO without voluntario.approve; ESTADO when it was already published
     */
    public function publicar(int $rodadaId, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /** @return array{em: string, por: ?string}|null when, and the username of who did it */
    public function quando(int $rodadaId): ?array
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }
}
