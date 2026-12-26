<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * "The head judge asked for this person" (BAJAAPP-119). HR writes it down,
 * with who asked and why. It only breaks a tie, where the rules say so, and
 * the rules say how many may count in the round. Needs voluntario.manage.
 */
final class PedidosChefe
{
    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas)
    {
    }

    /** @return list<array{pedido_id: int, pessoa_id: int, nome: string, solicitante: string, motivo: string, quem: ?string, quando: string}> the ones that stand, oldest first */
    public function listar(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * @param string $solicitante who asked, in words: "Chefe de Segurança"
     * @return int pedido_id
     * @throws Recusado EM_USO: there is one for this person already. ESTADO: the limit in the rules was reached. NAO_EXISTE: the person did not sign up for the round
     */
    public function registrar(int $rodadaId, int $pessoaId, string $solicitante, string $motivo, User $autor): int
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    public function retirar(int $pedidoId, User $autor): void
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
