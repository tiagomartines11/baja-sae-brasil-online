<?php
declare(strict_types=1);

namespace Baja\Rbac\Grant;

use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Reads and writes user_role. There is no delete: a grant ends by being
 * revoked or by expiring, and its row stays.
 *
 * Times are stored as DATETIME in São Paulo wall-clock time
 * (STORED_ZONE), like the rest of the database. They are read and written
 * in that zone whatever PHP's default zone is at the moment: a page that
 * loaded grants before src/bootstrap.php set the default once read them as
 * UTC, and every end came out three hours early.
 */
final class GrantRepository
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** The zone of the wall-clock times in user_role (and the rest of the database). */
    public const STORED_ZONE = 'America/Sao_Paulo';

    private const COLUMNS = 'grant_id, user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until, revoked_at, revoked_by';

    public function __construct(private ConnectionInterface $con)
    {
    }

    /**
     * Every grant of the user that is active now. Revoked and expired ones
     * are left out here, so nothing downstream can forget to.
     *
     * @return Grant[]
     */
    public function activeForUser(int $userId, DateTimeImmutable $now): array
    {
        $statement = $this->con->prepare('SELECT ' . self::COLUMNS . ' FROM user_role WHERE user_id = ? AND revoked_at IS NULL');
        $statement->execute([$userId]);
        $grants = array_map([self::class, 'fromRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
        return array_values(array_filter($grants, fn(Grant $g) => $g->isActiveAt($now)));
    }

    /**
     * The same as activeForUser(), read with SELECT ... FOR UPDATE: the rows
     * stay locked until the caller's transaction ends (BAJAAPP-115).
     *
     * RoleGranting calls it inside the transaction that writes a grant, to
     * check the granter's rights again from the database rather than from
     * what the request read earlier. A revoke of one of these rows by
     * another request then either committed before this read (and the row
     * is no longer returned) or waits until this transaction ends.
     *
     * @return Grant[]
     */
    public function activeForUserLocked(int $userId, DateTimeImmutable $now): array
    {
        $statement = $this->con->prepare('SELECT ' . self::COLUMNS . ' FROM user_role WHERE user_id = ? AND revoked_at IS NULL FOR UPDATE');
        $statement->execute([$userId]);
        $grants = array_map([self::class, 'fromRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
        return array_values(array_filter($grants, fn(Grant $g) => $g->isActiveAt($now)));
    }

    /**
     * Every grant active now that this user GAVE (granted_by), whoever holds
     * it. The role page's "given by this user" list (BAJAAPP-115).
     *
     * @return Grant[]
     */
    public function activeGrantedBy(int $granterId, DateTimeImmutable $now): array
    {
        $statement = $this->con->prepare('SELECT ' . self::COLUMNS . ' FROM user_role WHERE granted_by = ? AND revoked_at IS NULL ORDER BY grant_id');
        $statement->execute([$granterId]);
        $grants = array_map([self::class, 'fromRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
        return array_values(array_filter($grants, fn(Grant $g) => $g->isActiveAt($now)));
    }

    /**
     * Every grant not yet revoked on an event and everything under it (its
     * provas and queues), or on one prova or queue: what deleting that place must
     * take away (BAJAAPP-115). Expired grants are included: they give
     * nothing today, but a grant left unrevoked would be the record of a
     * right on a place that may one day be created again with the same id.
     *
     * Locked (FOR UPDATE) until the caller's transaction ends.
     *
     * @return Grant[]
     */
    public function unrevokedOnAndBelowLocked(ScopeNode $node): array
    {
        $eventoId = $node->eventoId();
        if ($node->type === ScopeType::EVENTO) {
            // An event's provas and queues are stored as "<event>/<local id>".
            $statement = $this->con->prepare(
                'SELECT ' . self::COLUMNS . " FROM user_role
                 WHERE revoked_at IS NULL
                   AND ((scope_type = 'evento' AND scope_id = ?)
                     OR (scope_type IN ('prova', 'fila') AND scope_id LIKE ?))
                 ORDER BY grant_id FOR UPDATE"
            );
            $statement->execute([$eventoId, self::likePrefix($eventoId . '/')]);
            $belongs = fn(Grant $g) => $g->scopeType === 'evento'
                ? $g->scopeId === $eventoId
                : str_starts_with($g->scopeId, $eventoId . '/');
        } elseif ($node->type === ScopeType::PROVA || $node->type === ScopeType::FILA) {
            // Nothing is below a prova or a queue: just the grants on it.
            $statement = $this->con->prepare(
                'SELECT ' . self::COLUMNS . " FROM user_role WHERE revoked_at IS NULL AND scope_type = ? AND scope_id = ? ORDER BY grant_id FOR UPDATE"
            );
            $statement->execute([$node->type->value, $node->id]);
            $belongs = fn(Grant $g) => $g->scopeId === $node->id;
        } else {
            throw new \InvalidArgumentException('Only an event, a prova or a queue can be deleted; not a ' . $node->type->value . '.');
        }
        $grants = array_map([self::class, 'fromRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
        // The database compares ids without case; a place is its exact spelling.
        return array_values(array_filter($grants, $belongs));
    }

    /** A LIKE pattern for "starts with $prefix", with LIKE's own wildcards escaped. */
    private static function likePrefix(string $prefix): string
    {
        return addcslashes($prefix, '\\%_') . '%';
    }

    /**
     * Every grant active now ON this exact node (not above it, not below),
     * optionally of one role only. Who was given what here: a page's list
     * of its counters, its pit loggers.
     *
     * @return Grant[]
     */
    public function activeOnNode(ScopeNode $node, DateTimeImmutable $now, ?int $roleId = null): array
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM user_role WHERE scope_type = ? AND scope_id = ? AND revoked_at IS NULL';
        $params = [$node->type->value, $node->id];
        if ($roleId !== null) {
            $sql .= ' AND role_id = ?';
            $params[] = $roleId;
        }
        $statement = $this->con->prepare($sql . ' ORDER BY grant_id');
        $statement->execute($params);
        $grants = array_map([self::class, 'fromRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
        // The database compares ids without case; a node is its exact spelling.
        return array_values(array_filter($grants, fn(Grant $g) => $g->scopeId === $node->id && $g->isActiveAt($now)));
    }

    /**
     * One grant, locked until the end of the caller's transaction, so two
     * revokes of the same grant cannot both go through.
     */
    public function findForUpdate(int $grantId): ?Grant
    {
        $statement = $this->con->prepare('SELECT ' . self::COLUMNS . ' FROM user_role WHERE grant_id = ? FOR UPDATE');
        $statement->execute([$grantId]);
        $row = $statement->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        return $row === null ? null : self::fromRow($row);
    }

    /** @return int the new grant_id */
    public function insert(int $userId, int $roleId, ScopeNode $node, int $grantedBy, DateTimeImmutable $grantedAt, ?DateTimeImmutable $validUntil): int
    {
        $this->con->prepare(
            'INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId, $roleId, $node->type->value, $node->id, $grantedBy,
            self::format($grantedAt), $validUntil === null ? null : self::format($validUntil),
        ]);
        return (int) $this->con->lastInsertId();
    }

    public function markRevoked(int $grantId, int $revokedBy, DateTimeImmutable $revokedAt): void
    {
        $this->con->prepare('UPDATE user_role SET revoked_at = ?, revoked_by = ? WHERE grant_id = ? AND revoked_at IS NULL')
            ->execute([self::format($revokedAt), $revokedBy, $grantId]);
    }

    public static function format(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(self::zone())->format(self::DATETIME_FORMAT);
    }

    /** A DATETIME as stored ('2026-12-31 23:59:59'): that moment in São Paulo. */
    public static function parse(?string $stored): ?DateTimeImmutable
    {
        return $stored === null ? null : new DateTimeImmutable($stored, self::zone());
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone(self::STORED_ZONE);
    }

    private static function fromRow(array $row): Grant
    {
        return new Grant(
            (int) $row['grant_id'],
            (int) $row['user_id'],
            (int) $row['role_id'],
            (string) $row['scope_type'],
            (string) $row['scope_id'],
            $row['granted_by'] === null ? null : (int) $row['granted_by'],
            self::parse((string) $row['granted_at']),
            self::parse($row['valid_until']),
            self::parse($row['revoked_at']),
            $row['revoked_by'] === null ? null : (int) $row['revoked_by'],
        );
    }
}
