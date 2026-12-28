<?php
namespace Baja\Fila;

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
     */
    static function getFilasUsuario($usuario) {
        $usuario = UserQuery::create()->findOneByUsername($usuario);

        if ($usuario === null) return false;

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

        if (!$usr) return false;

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
     * @throws UsernameTaken with a message to show, when the new user's name is too close to an existing one
     */
    static function addPermissaoFila($evento_id, $fila_id, $equipe_id, $novo_usuario): bool {
        // An empty username must never reach setUsername() below. The shim
        // represents an anonymous session as username => '', so a row with
        // an empty username would be matched by every unauthenticated
        // visitor in Session::initSession and hand them this permission.
        // initSession refuses to query on '' as well; this is the other
        // half, keeping the row from existing at all.
        $novo_usuario = trim((string) $novo_usuario);
        if ($novo_usuario === '') {
            return false;
        }

        $codigo = $evento_id.'_FILA_'.$fila_id.'_'.$equipe_id;
        $con = Propel::getWriteConnection('resultados');
        for ($tentativa = 1; ; $tentativa++) {
            $con->beginTransaction();
            try {
                self::gravarCodigo($con, $codigo, $novo_usuario);
                $con->commit();
                return true;
            } catch (\Throwable $erro) {
                $con->rollBack();
                // Two people creating the same user at the same moment: one of
                // them tries again and finds the user there.
                if ($tentativa < QueueChange::ATTEMPTS && QueueChange::isPassing($erro)) {
                    continue;
                }
                throw $erro;
            }
        }
    }

    private static function gravarCodigo(ConnectionInterface $con, string $codigo, string $username): void {
        $con->prepare('SELECT user_id FROM user WHERE username = ? FOR UPDATE')->execute([$username]);
        $usuario = UserQuery::create()->findOneByUsername($username, $con);
        if ($usuario === null) {
            $usuario = new User();
            $usuario->setUsername($username);
        } else {
            // Not the copy an earlier read left in this process.
            $usuario->reload(false, $con);
        }
        if (!$usuario->hasPermission($codigo)) {
            $usuario->addPermission($codigo);
            $usuario->save($con);
        }
    }
}
