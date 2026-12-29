<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\ContasForum;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;

/**
 * The judge-area login of a volunteer (BAJAAPP-119). Signing up never makes
 * one. It is made here, and only when an authorised person gives them a role:
 * leading an activity (Lideres), or what their allocation needs
 * (PapeisAlocacao). The caller has checked that they may.
 */
final class LoginsJuizes
{
    public function __construct(private Banco $banco, private Pessoas $pessoas, private ContasForum $forum)
    {
    }

    /** @param int[] $registros every record of the person, see Pessoas::registros() */
    public function de(array $registros): ?int
    {
        $id = $this->banco->valor('SELECT user_id FROM pessoa WHERE user_id IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros);
        return $id === null ? null : (int) $id;
    }

    /**
     * Theirs, or the login of the forum account they are connected to, created if there is none.
     *
     * @param int[] $registros
     * @return int|null null: no account connected
     */
    public function garantir(array $registros): ?int
    {
        $userId = $this->de($registros);
        if ($userId !== null) {
            return $userId;
        }
        $contaId = $this->pessoas->contaForum($registros[0]);
        $conta = $contaId === null ? null : $this->forum->buscar($contaId);
        if ($conta === null) {
            return null;
        }
        // Compared again in PHP: for MySQL, "jose" and "josé" are the same username.
        $iguais = array_values(array_filter(
            $this->banco->linhas('SELECT u.user_id, u.username, p.pessoa_id FROM user u LEFT JOIN pessoa p ON p.user_id = u.user_id WHERE u.username = ?', [$conta->usuario]),
            static fn(array $u) => mb_strtolower((string) $u['username']) === mb_strtolower($conta->usuario)
        ));
        if (($iguais[0]['pessoa_id'] ?? null) !== null) {
            throw new Recusado(Recusado::CONTA_EM_USO, 'O login desta conta do fórum está ligado ao cadastro de outra pessoa. Resolva isso antes.');
        }
        $userId = $iguais === [] ? $this->banco->inserir('user', ['username' => $conta->usuario]) : (int) $iguais[0]['user_id'];
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE forum_user_id = ?', [$userId, $contaId]);
        return $userId;
    }
}
