<?php
declare(strict_types=1);

namespace Baja\Rbac\Audit;

use Baja\Rbac\Scope\ScopeNode;
use DateTimeImmutable;

/**
 * The record of every change to who may do what (BAJAAPP-12): each grant,
 * each revoke, each edit of a role. Append-only: there is a way to add an
 * entry and none to change or remove one.
 *
 * RoleGranting and RoleEditor write the entry in the same transaction as
 * the change itself, so either both happen or neither does.
 */
interface AuditLog
{
    public const GRANT = 'grant';
    public const REVOKE = 'revoke';
    public const ROLE_CREATE = 'role_create';
    public const ROLE_UPDATE = 'role_update';

    /**
     * A program created or edited on juiz/admin_programas.php (BAJAAPP-90):
     * a program's parent decides whose grants reach it. scope is the
     * program; details hold it before and after.
     */
    public const PROGRAMA_CREATE = 'programa.create';
    public const PROGRAMA_UPDATE = 'programa.update';

    /**
     * Events and provas created, moved and deleted (BAJAAPP-115), on
     * juiz/evento.php, clonar_evento.php and prova.php. Where an event is
     * decides whose grants reach it, so these are part of the record of
     * who may do what. scope is the event or the prova; details say what:
     *
     *   evento.create  the program it was created in (and the event it
     *                  was cloned from, for a clone)
     *   evento.move    the program it left and the one it went to
     *   evento.delete  how many grants on it and below were revoked with it
     *   prova.delete   the same, for the prova
     *
     * Each revoked grant also gets its own 'revoke' row, whose details name
     * the deletion as the reason.
     */
    public const EVENTO_CREATE = 'evento.create';
    public const EVENTO_MOVE = 'evento.move';
    public const EVENTO_DELETE = 'evento.delete';
    public const PROVA_DELETE = 'prova.delete';
    /** A queue deleted in the app's settings (Baja\Fila\QueueSettings): the same as prova.delete. */
    public const FILA_DELETE = 'fila.delete';

    /**
     * @param string     $action  one of the constants above
     * @param int|null   $actorUserId who did it; null for the migration
     * @param array      $details what changed, stored as JSON
     */
    public function record(
        string $action,
        ?int $actorUserId,
        DateTimeImmutable $occurredAt,
        ?int $grantId = null,
        ?int $roleId = null,
        ?int $targetUserId = null,
        ?ScopeNode $scope = null,
        array $details = [],
    ): void;
}
