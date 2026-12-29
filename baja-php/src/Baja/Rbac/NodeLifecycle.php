<?php
declare(strict_types=1);

namespace Baja\Rbac;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Audit\AuditLog;
use Baja\Rbac\Delegation\RoleGranting;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\EmUso;
use Propel\Runtime\Connection\ConnectionInterface;
use Throwable;

/**
 * Creating, moving and deleting the places grants are given on: events,
 * provas and queues (BAJAAPP-115).
 *
 * Where an event sits decides whose grants reach it, and a grant on a place
 * that is deleted must not wait there for the id to be used again. So the
 * pages that create, move or delete one (juiz/evento.php,
 * juiz/clonar_evento.php, juiz/prova.php, Baja\Fila\QueueSettings) do it through here, and each
 * change is written in ONE transaction with what goes with it:
 *
 *   created   the event row, and an 'evento.create' audit row;
 *   moved     the event row, and an 'evento.move' audit row (from, to);
 *   deleted   every grant not yet revoked on the place and below it is
 *             revoked (one 'revoke' audit row each, naming the deletion),
 *             the place is deleted, and an 'evento.delete', 'prova.delete'
 *             or 'fila.delete' audit row says how many grants went with it.
 *
 * A place the volunteers use is not deleted: Recusado (EM_USO), with the
 * reason in words for the page to show (BAJAAPP-119).
 *
 * If any part fails, none of it happens. The page has already checked that
 * the person may do it; nothing here checks permissions.
 *
 * The save or delete itself is the page's (a Propel save() or delete()),
 * passed in as a function: it runs on the same connection, inside this
 * transaction (Propel nests its own transaction inside ours).
 */
final class NodeLifecycle
{
    public function __construct(
        private ConnectionInterface $con,
        private RoleGranting $granting,
        private AuditLog $audit,
        private Clock $clock,
    ) {
    }

    /** The one for this request, on the request's RBAC objects. */
    public static function forRequest(): self
    {
        $rbac = Authorization::services();
        return new self($rbac->connection, $rbac->granting, $rbac->audit, $rbac->clock);
    }

    /**
     * @param callable(): mixed $save writes the new event
     * @param string|null $clonedFrom the reference event, for a clone
     * @return mixed what $save returned
     */
    public function createEvento(int $actorId, string $eventoId, string $programaId, callable $save, ?string $clonedFrom = null): mixed
    {
        return $this->inTransaction(function () use ($actorId, $eventoId, $programaId, $save, $clonedFrom) {
            $result = $save();
            $details = ['programa_id' => $programaId];
            if ($clonedFrom !== null) {
                $details['cloned_from'] = $clonedFrom;
            }
            $this->audit->record(AuditLog::EVENTO_CREATE, $actorId, $this->clock->now(), null, null, null, ScopeNode::evento($eventoId), $details);
            return $result;
        });
    }

    /**
     * Saves an event that changes program. Only call it when the program
     * really changes; a save that keeps the program is not a move.
     *
     * @param callable(): mixed $save writes the event with its new program
     * @return mixed what $save returned
     */
    public function moveEvento(int $actorId, string $eventoId, string $fromProgramaId, string $toProgramaId, callable $save): mixed
    {
        return $this->inTransaction(function () use ($actorId, $eventoId, $fromProgramaId, $toProgramaId, $save) {
            $result = $save();
            $this->audit->record(AuditLog::EVENTO_MOVE, $actorId, $this->clock->now(), null, null, null, ScopeNode::evento($eventoId), [
                'from' => $fromProgramaId,
                'to' => $toProgramaId,
            ]);
            return $result;
        });
    }

    /**
     * @param callable(): mixed $delete deletes the event (and, by the
     *        database's cascades, everything in it)
     * @return int how many grants were revoked with it
     */
    public function deleteEvento(int $actorId, string $eventoId, callable $delete): int
    {
        return $this->deletePlace($actorId, ScopeNode::evento($eventoId), AuditLog::EVENTO_DELETE, $delete);
    }

    /**
     * @param callable(): mixed $delete deletes the prova
     * @return int how many grants were revoked with it
     */
    public function deleteProva(int $actorId, string $eventoId, string $provaId, callable $delete): int
    {
        return $this->deletePlace($actorId, ScopeNode::prova($eventoId, $provaId), AuditLog::PROVA_DELETE, $delete);
    }

    /**
     * @param callable(): mixed $delete deletes the queue
     * @return int how many grants were revoked with it
     */
    public function deleteFila(int $actorId, string $eventoId, int $filaId, callable $delete): int
    {
        return $this->deletePlace($actorId, ScopeNode::fila($eventoId, $filaId), AuditLog::FILA_DELETE, $delete);
    }

    /** @throws Recusado EM_USO */
    private function deletePlace(int $actorId, ScopeNode $node, string $action, callable $delete): int
    {
        return $this->inTransaction(function () use ($actorId, $node, $action, $delete): int {
            (new EmUso(new Banco($this->con)))->exigirLivre($node);
            // The grants first: they are read by the place's id, which the
            // delete does not change, but doing it first keeps the order of
            // the audit rows the order a reader expects.
            $revoked = $this->granting->revokeAllOnAndBelow($actorId, $node, $action);
            $delete();
            $this->audit->record($action, $actorId, $this->clock->now(), null, null, null, $node, ['revoked_grants' => $revoked]);
            return $revoked;
        });
    }

    private function inTransaction(callable $work): mixed
    {
        $this->con->beginTransaction();
        try {
            $result = $work();
            $this->con->commit();
            return $result;
        } catch (Throwable $e) {
            $this->con->rollBack();
            throw $e;
        }
    }
}
