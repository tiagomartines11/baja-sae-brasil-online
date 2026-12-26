<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;

/**
 * Who leads each activity of a round (BAJAAPP-119). Leading gives the role
 * activity_leader on that activity: its demand, and who is allocated there and
 * below. It ends with the round.
 *
 * APPOINTING creates the judge-area login of somebody who has none. This is
 * the one place where a volunteer gets one, and it is a person of HR deciding.
 * It needs role.grant and voluntario.approve, which "RH de voluntários" has.
 */
final class Lideres
{
    public function __construct(private Banco $banco, private Pessoas $pessoas, private Rodadas $rodadas)
    {
    }

    /**
     * @return array<int, list<array{pessoa_id: int, nome: string, tem_acesso: bool}>> by atividade_id, only activities with a leader. tem_acesso: false when the
     *         person has no forum account connected, or the role was taken away on the users' page
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * @return bool did they get access? False when they have no forum account connected yet: appoint them again when they do
     * @throws Recusado SEM_PERMISSAO
     */
    public function nomear(int $atividadeId, int $pessoaId, User $autor): bool
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** Takes the lead and the access away. */
    public function tirar(int $atividadeId, int $pessoaId, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
