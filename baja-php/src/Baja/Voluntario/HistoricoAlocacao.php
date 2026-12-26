<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * After the event, writes in each person's history what they were allocated to
 * (BAJAAPP-119), with the certainty "alocado": our records say so, and nobody
 * checked that they were there.
 *
 * One fact for each activity and day. Doing it again adds only what is
 * missing, and cancels what the allocation no longer says.
 */
final class HistoricoAlocacao
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /** @return array{novos: int, iguais: int, anulados: int, impede: ?string} what gravar() would do. impede: in words, why it cannot yet */
    public function previa(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('Not written yet.');
    }

    /** @return array{novos: int, iguais: int, anulados: int} @throws Recusado ESTADO: the round is not over. Needs voluntario.approve */
    public function gravar(int $rodadaId, User $autor): array
    {
        throw new \LogicException('Not written yet.');
    }
}
