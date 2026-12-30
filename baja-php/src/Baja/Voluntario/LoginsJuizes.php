<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Auth\AccountRefused;
use Baja\Auth\ForumAccount;
use Baja\Auth\UserAccounts;
use Baja\Model\UsernameTaken;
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
     * The login their record points to, and the one of the forum account they
     * are connected to, by the account's number. Nearly always the same one.
     *
     * @param int[] $registros
     * @return int[]
     */
    public function todos(array $registros): array
    {
        $em = Banco::marcas($registros);
        return array_map(intval(...), $this->banco->coluna(
            "SELECT user_id FROM pessoa WHERE user_id IS NOT NULL AND pessoa_id IN ($em)
             UNION SELECT u.user_id FROM pessoa p JOIN user u ON u.forum_user_id = p.forum_user_id WHERE p.pessoa_id IN ($em)",
            [...$registros, ...$registros]
        ));
    }

    /**
     * Theirs, or the login of the forum account they are connected to, created if there is none.
     *
     * The login is the account's by its number, never by its name
     * (docs/rbac.md, "Whose row is it"). Call it inside a transaction: when it
     * refuses, what it wrote before that has to be undone.
     *
     * @param int[] $registros
     * @return int|null null: no account connected
     * @throws Recusado CONTA_EM_USO the login of that name, or of that account, is somebody else's or has to be checked first
     */
    public function garantir(array $registros): ?int
    {
        $userId = $this->de($registros);
        if ($userId !== null && $this->banco->valor('SELECT forum_user_id FROM user WHERE user_id = ?', [$userId]) !== null) {
            return $userId;
        }
        // No login, or one of no forum account, which could not use any role.
        $contaId = $this->pessoas->contaForum($registros[0]);
        $conta = $contaId === null ? null : $this->forum->buscar($contaId);
        if ($conta === null) {
            return null;
        }
        try {
            $login = UserAccounts::forRequest()->rowOf(new ForumAccount($conta->id, $conta->usuario), $this->banco->con);
        } catch (AccountRefused|UsernameTaken $recusa) {
            throw new Recusado(Recusado::CONTA_EM_USO, $recusa->getMessage());
        }
        $userId = (int) $login->getUserId();
        $deOutra = $this->banco->valor('SELECT 1 FROM pessoa WHERE user_id = ? AND pessoa_id NOT IN (' . Banco::marcas($registros) . ') LIMIT 1', [$userId, ...$registros]);
        if ($deOutra !== null) {
            throw new Recusado(Recusado::CONTA_EM_USO, 'O login desta conta do fórum está ligado ao cadastro de outra pessoa. Resolva isso antes.');
        }
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE forum_user_id = ?', [$userId, $contaId]);
        return $userId;
    }
}
