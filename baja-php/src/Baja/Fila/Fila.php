<?php
namespace Baja\Fila;

use Baja\Auth\AccountRefused;
use Baja\Auth\ForumAccount;
use Baja\Auth\UserAccounts;
use Baja\Model\FilaQuery;
use Baja\Model\EventoQuery;
use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Model\UsernameTaken;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Who may use a queue: its managers, by their role, and its teams, by their
 * code. What may be done with the numbers is in QueueService.
 */
class Fila
{
    /** The database lock held while somebody is given a team's code. */
    private const TRAVA = 'fila_codigo_de_equipe';

    /**
     * The queues this user may use, in events not yet finalized, as
     * ['evento_id', 'fila_id', 'permissao']: 'ADMIN' to run the queue, or
     * a team number to take tickets for that team.
     *
     * Two sources since BAJAAPP-76:
     *
     *   ADMIN    fila.manage on the queue (RBAC: queue_manager on it, or a
     *            role above it). Was the code {EVT}_FILA_{n}_ADMIN.
     *   a team   the team's own code {EVT}_FILA_{n}_{team} in
     *            user.permissions. Not a role: it belongs to the team, and
     *            moves with the teams package. Still read here.
     *
     * A row that belongs to no forum account has none (User::isTied()).
     */
    static function getFilasUsuario($usuario) {
        $usuario = UserQuery::create()->findOneByUsername($usuario);

        if ($usuario === null || !$usuario->isTied()) return false;

        $permissoes_filas = array();

        foreach (FilaQuery::create()->orderByEventoId()->orderByFilaId()->find() as $fila) {
            $evento = EventoQuery::create()->findPk($fila->getEventoId());
            if ($evento === null || $evento->isFinalizado()) continue;
            if (Authorization::can($usuario, Permission::FILA_MANAGE, ScopeNode::fila($fila->getEventoId(), (int) $fila->getFilaId()))) {
                array_push($permissoes_filas, array("evento_id"=>$fila->getEventoId(),"fila_id"=>(string) $fila->getFilaId(),"permissao"=>'ADMIN'));
            }
        }

        foreach(self::codigosDeEquipe($usuario) as $p) {
            $permissao_detalhes = explode('_', $p);

            $evento = EventoQuery::create()->findPk($permissao_detalhes[0]);
            if ($evento !== null && !$evento->isFinalizado()) {
                array_push($permissoes_filas, array("evento_id"=>$permissao_detalhes[0],"fila_id"=>$permissao_detalhes[2],"permissao"=>$permissao_detalhes[3]));
            }
        }

        return $permissoes_filas;
    }

    /**
     * May this user act on the queue: as its manager (fila.manage on it),
     * or for this team (the team's own code)?
     *
     * With $check_admin, only as its manager: that is what the manager's
     * own operations ask (changing a ticket's status, giving a team's code
     * to someone). A team's code does not let its holder hand it to any
     * other username (BAJAAPP-115).
     */
    static function checkPermissaoFila($usuario, $evento_id, $fila_id, $equipe_id, $check_admin=false) {
        $usr = UserQuery::create()->findOneByUsername($usuario);

        if (!$usr || !$usr->isTied()) return false;

        if (self::gerenciaFila($usr, $evento_id, $fila_id)) {
            return true;
        }

        if ($check_admin) return false;

        // Never the old {EVT}_FILA_{n}_ADMIN code, which stays in the column
        // for one release (rollback) but means nothing now: a team called
        // "ADMIN" would read it back.
        if ((string) $equipe_id === 'ADMIN') return false;

        return $usr->hasPermission($evento_id.'_FILA_'.$fila_id.'_'.$equipe_id);
    }

    /** fila.manage on this queue (queue_manager on it, or a role above it). */
    static function gerenciaFila(User $usuario, $evento_id, $fila_id): bool {
        return preg_match('/^\d+$/', (string) $fila_id) === 1
            && Authorization::can($usuario, Permission::FILA_MANAGE, ScopeNode::fila((string) $evento_id, (int) $fila_id));
    }

    /**
     * The team queue codes ({EVT}_FILA_{n}_{team}) in user.permissions:
     * the one kind of legacy code still read (see getFilasUsuario).
     *
     * @return string[]
     */
    static function codigosDeEquipe(User $usuario) {
        return array_values(array_filter(
            (array) $usuario->getPermissions(),
            fn($p) => preg_match('/^[^_]+_FILA_[^_]+_(?!ADMIN$)[^_]+$/', (string) $p) === 1
        ));
    }

    /**
     * Gives a username the code of a team on a queue.
     *
     * The codes of a person are one text in one row. The row is held from
     * reading to writing, so that two managers giving codes to the same person
     * at the same moment do not erase each other's.
     *
     * @return bool false for an empty name
     * @throws AccountRefused|UsernameTaken with a message to show, when the name has no forum account or cannot be used
     */
    static function addPermissaoFila($evento_id, $fila_id, $equipe_id, $novo_usuario): bool {
        $novo_usuario = trim((string) $novo_usuario);
        if ($novo_usuario === '') {
            return false;
        }

        // Before the lock: the forum may be slow, and others are waiting for it.
        $contas = UserAccounts::forRequest();
        $conta = $contas->accountNamed($novo_usuario);

        $codigo = $evento_id.'_FILA_'.$fila_id.'_'.$equipe_id;
        $con = Propel::getWriteConnection('resultados');
        for ($tentativa = 1; ; $tentativa++) {
            // One at a time. A new user has no row yet to be held, and MySQL
            // would end all but one of those creating the same one at once.
            $trava = $con->prepare('SELECT GET_LOCK(?, 10)');
            $trava->execute([self::TRAVA]);
            $trava->closeCursor();
            $con->beginTransaction();
            try {
                self::gravarCodigo($con, $codigo, $contas, $conta);
                $con->commit();
                return true;
            } catch (\Throwable $erro) {
                $con->rollBack();
                // Another page may still be writing to the same row.
                if ($tentativa < QueueChange::ATTEMPTS && QueueChange::isPassing($erro)) {
                    usleep(random_int(5_000, 40_000));
                    continue;
                }
                throw $erro;
            } finally {
                $trava = $con->prepare('SELECT RELEASE_LOCK(?)');
                $trava->execute([self::TRAVA]);
                $trava->closeCursor();
            }
        }
    }

    private static function gravarCodigo(ConnectionInterface $con, string $codigo, UserAccounts $contas, ForumAccount $conta): void {
        // Two, each by an index of its own: one with OR may hold every row of the table.
        $con->prepare('SELECT user_id FROM user WHERE forum_user_id = ? FOR UPDATE')->execute([$conta->number]);
        $con->prepare('SELECT user_id FROM user WHERE username = ? FOR UPDATE')->execute([$conta->username]);
        $usuario = $contas->rowOf($conta, $con);
        // Not the copy an earlier read left in this process.
        $usuario->reload(false, $con);
        if (!$usuario->hasPermission($codigo)) {
            $usuario->addPermission($codigo);
            $usuario->save($con);
        }
    }
}
