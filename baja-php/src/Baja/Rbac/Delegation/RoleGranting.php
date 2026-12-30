<?php
declare(strict_types=1);

namespace Baja\Rbac\Delegation;

use Baja\Logger;
use Baja\Rbac\Audit\AuditLog;
use Baja\Rbac\Authorization\Authorizer;
use Baja\Rbac\Clock;
use Baja\Rbac\Expiry\GrantExpiry;
use Baja\Rbac\Grant\Grant;
use Baja\Rbac\Grant\GrantRepository;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Role\Role;
use Baja\Rbac\Role\RoleRepository;
use Baja\Rbac\Scope\ProvaTypes;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeTree;
use Baja\Rbac\Scope\ScopeType;
use DateTimeImmutable;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Throwable;

/**
 * Giving and taking away roles (BAJAAPP-12): delegation.
 *
 * Someone may give role R to a user on node N only when ALL of these hold:
 *
 *   1. N exists;
 *   2. R may be given on N's type (a judge on a prova, not on an event),
 *      and, when N is a prova, on that kind of prova: a lap-counting role
 *      (lap counter, pit logger) only on a prova with lap counting
 *      (Role::fitsProvaOfType, BAJAAPP-116);
 *   3. they hold role.grant on N or above it;
 *   4. they hold, on N, every permission R carries. Nobody can hand out
 *      more than they have: that is what stops escalation;
 *   5. if R is a system role (platform admin), they hold role.manage.
 *
 * And the new grant never outlives the granter's own right to grant there,
 * nor the granter's own hold on any permission the role carries
 * (granterLimit(), applied by GrantExpiry; BAJAAPP-115).
 *
 * The rules are checked INSIDE the transaction that writes the grant,
 * against the granter's grants read again from the database and locked
 * (Authorizer::reloadUserLocked): a granter whose grant another request
 * revoked a moment ago is refused, not served from what this request read
 * at its start (BAJAAPP-115).
 *
 * Taking a grant away (revoke) asks the same of the grant's role and node:
 * whoever could give it may take it away. A grant on a place that no
 * longer exists (a deleted event or prova) may be taken away by anyone
 * holding role.grant on the platform (BAJAAPP-115).
 *
 * revokeAllOnAndBelow() takes away every grant on an event or prova and
 * below it, for the page that deletes that place (Baja\Rbac\NodeLifecycle).
 *
 * Each grant and revoke writes exactly one audit row, in the same
 * transaction. A refusal writes nothing; it is logged as a warning.
 *
 * grantOnMany() gives one role on several places in one go (BAJAAPP-91),
 * each place under the same rules as grant(), all in one transaction:
 * if any place is refused, none is granted.
 *
 * grantByAuthority() and revokeByAuthority() are a second, narrower door,
 * for a page that hands out ONE fixed role as part of its own work: the
 * lap counting's "Usuários" page, where a race controller (no role.grant)
 * adds counters and pit loggers on race morning, as they could before
 * RBAC (BAJAAPP-76). There, rules 3 and 4 become "the granter holds
 * $authority on N", which the page names; rules 1, 2 and 5 stay (a system
 * role is always refused), and so do the expiry cap and the audit row.
 * Only a role carrying nothing but contagem.count and contagem.pit_log
 * goes through this door (AUTHORITY_DOOR_PERMISSIONS, BAJAAPP-115): the
 * roles of counters and pit loggers. A role carrying anything else, even
 * after a platform admin edited lap_counter, is refused: holding an
 * authority never lets you hand on more than counting.
 */
final class RoleGranting
{
    /**
     * The most places grantOnMany() takes in one call. Generous for a real
     * form (every prova of a few events), and a bound on what one request
     * checks and writes.
     */
    public const MAX_PLACES_AT_ONCE = 200;

    /**
     * Everything a role handed out through the authority door may carry
     * (grantByAuthority): counting laps and logging pit stops. Rule 4 does
     * not apply at that door (the race controller need not hold these
     * permissions themselves), so the door itself must be this narrow.
     */
    public const AUTHORITY_DOOR_PERMISSIONS = [Permission::CONTAGEM_COUNT, Permission::CONTAGEM_PIT_LOG];

    /** @var callable(string, array): void */
    private $warn;

    public function __construct(
        private ConnectionInterface $con,
        private ScopeTree $tree,
        private RoleRepository $roles,
        private GrantRepository $grants,
        private Authorizer $authorizer,
        private GrantExpiry $expiry,
        private AuditLog $audit,
        private Clock $clock,
        private ProvaTypes $provaTypes,
        ?callable $warn = null,
    ) {
        $this->warn = $warn ?? [Logger::class, 'warning'];
    }

    /**
     * Gives $roleCode to $userId on $node.
     *
     * @param DateTimeImmutable|null $validUntil when it ends; null for the default (GrantExpiry)
     * @return int the new grant's id
     * @throws GrantRefused when the rules do not allow it; nothing is written then
     */
    public function grant(int $granterId, int $userId, string $roleCode, ScopeNode $node, ?DateTimeImmutable $validUntil = null): int
    {
        try {
            $role = $this->roles->byCode($roleCode);
            if ($role === null) {
                throw new GrantRefused(GrantRefused::UNKNOWN_ROLE, "There is no role '$roleCode'.");
            }
            $this->assertCanReceive($userId);
            $grantId = $this->inTransaction(function () use ($granterId, $userId, $role, $node, $validUntil): int {
                // Checked here, on the granter's grants as the database has
                // them now (see the class comment), and written in the same
                // transaction.
                $this->authorizer->reloadUserLocked($granterId);
                $end = $this->checkHandOut($granterId, $role, $node, $validUntil);
                return $this->writeGrant($granterId, $userId, $role, $node, $this->clock->now(), $end, []);
            });
        } catch (GrantRefused $refused) {
            $this->logRefusal('grant', $granterId, $refused, ['user' => $userId, 'role' => $roleCode, 'node' => $node->key()]);
            throw $refused;
        }
        $this->authorizer->forgetUser($userId);
        return $grantId;
    }

    /**
     * Gives $roleCode to $userId on each of $nodes (BAJAAPP-91): the role
     * page's "several places at once".
     *
     * Exactly what grant() would do for each place (the five rules, the
     * expiry cap, one grant and one audit row each), but ALL OR NOTHING:
     * every place is checked first, and if any is refused nothing is
     * written and BatchRefused lists each refused place with its reason.
     * Otherwise every grant is written in ONE transaction, so a failure
     * half way through leaves none of them.
     *
     * A place with another asked-for place above it (an event and one of
     * its provas) is left out: the grant above already reaches it. The
     * result says which, and under what. The same place asked twice counts
     * once.
     *
     * A place where the user already holds the role gets another grant, as
     * grant() does for one place: grants are not merged.
     *
     * @param ScopeNode[] $nodes
     * @param DateTimeImmutable|null $validUntil the same end for every place; null for each place's default (GrantExpiry)
     * @throws GrantRefused for the request as a whole (no place, too many, unknown role or user); nothing is written then
     * @throws BatchRefused when one or more places are refused; nothing is written then
     */
    public function grantOnMany(int $granterId, int $userId, string $roleCode, array $nodes, ?DateTimeImmutable $validUntil = null): GrantBatch
    {
        $byKey = [];
        foreach ($nodes as $node) {
            $byKey[$node->key()] ??= $node;
        }
        $context = ['user' => $userId, 'role' => $roleCode, 'places' => count($byKey)];

        try {
            if ($byKey === []) {
                throw new GrantRefused(GrantRefused::NO_PLACES, 'No place was given.');
            }
            if (count($byKey) > self::MAX_PLACES_AT_ONCE) {
                throw new GrantRefused(GrantRefused::TOO_MANY_PLACES, count($byKey) . ' places at once; at most ' . self::MAX_PLACES_AT_ONCE . '.');
            }
            $role = $this->roles->byCode($roleCode);
            if ($role === null) {
                throw new GrantRefused(GrantRefused::UNKNOWN_ROLE, "There is no role '$roleCode'.");
            }
            $this->assertCanReceive($userId);
        } catch (GrantRefused $refused) {
            $this->logRefusal('grant', $granterId, $refused, $context);
            throw $refused;
        }

        [$toGrant, $covered] = $this->withoutCovered(array_values($byKey));

        $now = $this->clock->now();
        $granted = $this->inTransaction(function () use ($toGrant, $granterId, $userId, $role, $roleCode, $validUntil, $now): array {
            // Every place checked, on the granter's grants as the database
            // has them now, and every refusal collected, before anything is
            // written. One refusal and the transaction ends with nothing.
            $this->authorizer->reloadUserLocked($granterId);
            $planned = [];
            $refusals = [];
            foreach ($toGrant as $node) {
                try {
                    $planned[] = [$node, $this->checkHandOut($granterId, $role, $node, $validUntil)];
                } catch (GrantRefused $refused) {
                    $this->logRefusal('grant', $granterId, $refused, ['user' => $userId, 'role' => $roleCode, 'node' => $node->key(), 'batch' => true]);
                    $refusals[] = ['node' => $node, 'refused' => $refused];
                }
            }
            if ($refusals !== []) {
                throw new BatchRefused($refusals);
            }

            $granted = [];
            foreach ($planned as [$node, $end]) {
                $granted[] = ['node' => $node, 'grantId' => $this->writeGrant($granterId, $userId, $role, $node, $now, $end, [])];
            }
            return $granted;
        });
        $this->authorizer->forgetUser($userId);
        return new GrantBatch($granted, $covered);
    }

    /**
     * The end grant() would give $roleCode on $node if $granterId gave it
     * now, WITHOUT giving it (BAJAAPP-116): for the role page's note next
     * to "Até" ("termina em 22/11/2026 às 23:59"), so the person sees the
     * date before pressing the button.
     *
     * The same code grant() runs (rules 1 to 5, then GrantExpiry capped by
     * the granter's own end), on what this request has read: nothing is
     * locked or written, and nothing is logged. grant() checks it all again.
     *
     * @param DateTimeImmutable|null $requested the end typed; null for the default
     * @return DateTimeImmutable|null null: no end
     * @throws GrantRefused exactly when grant() would refuse it
     */
    public function previewEnd(int $granterId, string $roleCode, ScopeNode $node, ?DateTimeImmutable $requested = null): ?DateTimeImmutable
    {
        $role = $this->roles->byCode($roleCode);
        if ($role === null) {
            throw new GrantRefused(GrantRefused::UNKNOWN_ROLE, "There is no role '$roleCode'.");
        }
        return $this->checkHandOut($granterId, $role, $node, $requested);
    }

    /**
     * Splits the asked-for places into those to grant and those another
     * asked-for place is above. A left-out place is paired with the
     * HIGHEST asked-for place above it, which is the one granted (with an
     * event, a prova of it and its program all ticked, only the program is).
     * A place the tree does not know stays in, to be refused as unknown.
     *
     * @param ScopeNode[] $nodes no two alike
     * @return array{0: ScopeNode[], 1: array<int, array{node: ScopeNode, by: ScopeNode}>}
     */
    private function withoutCovered(array $nodes): array
    {
        $asked = [];
        foreach ($nodes as $node) {
            $asked[$node->key()] = true;
        }
        $toGrant = [];
        $covered = [];
        foreach ($nodes as $node) {
            $highest = null;
            foreach ($this->tree->ancestorsOf($node) ?? [] as $above) {
                if (isset($asked[$above->key()])) {
                    $highest = $above;
                }
            }
            if ($highest === null) {
                $toGrant[] = $node;
            } else {
                $covered[] = ['node' => $node, 'by' => $highest];
            }
        }
        return [$toGrant, $covered];
    }

    /**
     * Gives $roleCode to $userId on $node because the granter holds
     * $authority there, not role.grant (see the class comment). The end is
     * always the default, capped by the end of the granter's own grants
     * giving $authority.
     *
     * @return int the new grant's id
     * @throws GrantRefused when the rules do not allow it; nothing is written then
     */
    public function grantByAuthority(Permission $authority, int $granterId, int $userId, string $roleCode, ScopeNode $node): int
    {
        try {
            $role = $this->roles->byCode($roleCode);
            if ($role === null) {
                throw new GrantRefused(GrantRefused::UNKNOWN_ROLE, "There is no role '$roleCode'.");
            }
            $this->assertCanReceive($userId);
            $grantId = $this->inTransaction(function () use ($authority, $granterId, $userId, $role, $node): int {
                // As in grant(): checked on fresh, locked grants, then written.
                $this->authorizer->reloadUserLocked($granterId);
                $this->assertHoldsAuthority($authority, $granterId, $role, $node);
                $end = $this->expiry->validUntilFor($node, null, $this->granterLimit($granterId, $node, [$authority]));
                return $this->writeGrant($granterId, $userId, $role, $node, $this->clock->now(), $end, ['authority' => $authority->value]);
            });
        } catch (GrantRefused $refused) {
            $this->logRefusal('grant', $granterId, $refused, ['user' => $userId, 'role' => $roleCode, 'node' => $node->key(), 'authority' => $authority->value]);
            throw $refused;
        }
        $this->authorizer->forgetUser($userId);
        return $grantId;
    }

    /**
     * Takes a grant away. The row stays, with revoked_at and revoked_by.
     *
     * @throws GrantRefused when the rules do not allow it; nothing is written then
     */
    public function revoke(int $revokerId, int $grantId): void
    {
        $this->revokeChecked($revokerId, $grantId, null, fn(Role $role, ScopeNode $node) => $this->assertMayRevoke($revokerId, $role, $node));
    }

    /**
     * Takes several grants away at once, ALL OR NOTHING (BAJAAPP-115): the
     * role page's "remove all" of the grants one user gave. Each grant goes
     * through exactly what revoke() checks, and gets its own audit row; if
     * any is refused, none is taken away and that refusal is thrown.
     *
     * @param int[] $grantIds
     * @throws GrantRefused for the first grant refused; nothing is written then
     */
    public function revokeMany(int $revokerId, array $grantIds): void
    {
        $grantIds = array_values(array_unique(array_map('intval', $grantIds)));
        if ($grantIds === []) {
            return;
        }
        $affected = [];
        try {
            $this->inTransaction(function () use ($revokerId, $grantIds, &$affected): void {
                foreach ($grantIds as $grantId) {
                    $affected[] = $this->revokeInTransaction($revokerId, $grantId, null,
                        fn(Role $role, ScopeNode $node) => $this->assertMayRevoke($revokerId, $role, $node));
                }
            });
        } catch (GrantRefused $refused) {
            $this->logRefusal('revoke', $revokerId, $refused, ['grants' => $grantIds]);
            throw $refused;
        }
        foreach ($affected as $userId) {
            $this->authorizer->forgetUser($userId);
        }
    }

    /**
     * Would revoke() let $revokerId take $grant away? For a page deciding
     * which grants to offer a "Remover" for. Writes nothing and logs
     * nothing; revoke() checks again when it is used.
     */
    public function mayRevoke(int $revokerId, Grant $grant): bool
    {
        $role = $this->roles->byId($grant->roleId);
        $node = $grant->scope();
        if ($grant->revokedAt !== null || $role === null || $node === null) {
            return false;
        }
        try {
            $this->assertMayRevoke($revokerId, $role, $node);
            return true;
        } catch (GrantRefused) {
            return false;
        }
    }

    /**
     * Takes away every grant not yet revoked on $node (an event or a prova)
     * and on everything under it, because the place is being deleted
     * (BAJAAPP-115). One 'revoke' audit row per grant, naming $reason
     * (AuditLog::EVENTO_DELETE or PROVA_DELETE).
     *
     * No rule is checked here: the page that deletes the place has checked
     * that the actor may delete it, and a grant on a place that is gone
     * must not stay behind (it would come back if the id were reused). Run
     * it in the same transaction as the delete (NodeLifecycle does).
     *
     * @return int how many grants were taken away
     */
    public function revokeAllOnAndBelow(int $actorId, ScopeNode $node, string $reason): int
    {
        $affected = [];
        $this->inTransaction(function () use ($actorId, $node, $reason, &$affected): void {
            $now = $this->clock->now();
            foreach ($this->grants->unrevokedOnAndBelowLocked($node) as $grant) {
                $this->grants->markRevoked($grant->id, $actorId, $now);
                $role = $this->roles->byId($grant->roleId);
                // scope() is never null here: only event, prova and queue grants are read.
                $this->audit->record(AuditLog::REVOKE, $actorId, $now, $grant->id, $grant->roleId, $grant->userId, $grant->scope(), [
                    'role' => $role?->code,
                    'reason' => $reason,
                ]);
                $affected[] = $grant->userId;
            }
        });
        foreach (array_unique($affected) as $userId) {
            $this->authorizer->forgetUser($userId);
        }
        return count($affected);
    }

    /**
     * Takes a grant away because the revoker holds $authority on its node
     * (the other door: see the class comment). Only for a grant of
     * $roleCode, so a page that hands out one role can take away that role
     * and nothing else.
     *
     * @throws GrantRefused when the rules do not allow it; nothing is written then
     */
    public function revokeByAuthority(Permission $authority, string $roleCode, int $revokerId, int $grantId): void
    {
        $this->revokeChecked($revokerId, $grantId, $authority, function (Role $role, ScopeNode $node) use ($authority, $roleCode, $revokerId, $grantId): void {
            if ($role->code !== $roleCode) {
                throw new GrantRefused(GrantRefused::ROLE_NOT_ALLOWED_HERE, "Grant $grantId is of the role '{$role->code}', not '$roleCode'.");
            }
            $this->assertHoldsAuthority($authority, $revokerId, $role, $node);
        });
    }

    /** @param callable(Role, ScopeNode): void $assertAllowed throws GrantRefused */
    private function revokeChecked(int $revokerId, int $grantId, ?Permission $authority, callable $assertAllowed): void
    {
        try {
            $userId = $this->inTransaction(
                fn(): int => $this->revokeInTransaction($revokerId, $grantId, $authority, $assertAllowed)
            );
        } catch (GrantRefused $refused) {
            $this->logRefusal('revoke', $revokerId, $refused, ['grant' => $grantId] + ($authority === null ? [] : ['authority' => $authority->value]));
            throw $refused;
        }
        $this->authorizer->forgetUser($userId);
    }

    /**
     * One revoke, checked and written. The caller holds the transaction.
     *
     * @param callable(Role, ScopeNode): void $assertAllowed throws GrantRefused
     * @return int the user who held the grant
     */
    private function revokeInTransaction(int $revokerId, int $grantId, ?Permission $authority, callable $assertAllowed): int
    {
        // Locked first, so that two revokes of one grant cannot both pass.
        $grant = $this->grants->findForUpdate($grantId);
        if ($grant === null) {
            throw new GrantRefused(GrantRefused::UNKNOWN_GRANT, "There is no grant $grantId.");
        }
        if ($grant->revokedAt !== null) {
            throw new GrantRefused(GrantRefused::ALREADY_REVOKED, "Grant $grantId was already revoked.");
        }
        $role = $this->roles->byId($grant->roleId);
        $node = $grant->scope();
        if ($role === null || $node === null) {
            throw new GrantRefused(GrantRefused::UNKNOWN_NODE, "Grant $grantId refers to a role or a kind of node that no longer exists.");
        }
        // The revoker's rights as the database has them now (see the class comment).
        $this->authorizer->reloadUserLocked($revokerId);
        $assertAllowed($role, $node);

        $now = $this->clock->now();
        $this->grants->markRevoked($grantId, $revokerId, $now);
        $details = ['role' => $role->code];
        if ($authority !== null) {
            $details['authority'] = $authority->value;
        }
        $this->audit->record(AuditLog::REVOKE, $revokerId, $now, $grantId, $role->id, $grant->userId, $node, $details);
        return $grant->userId;
    }

    /**
     * The rules for taking a grant away with revoke(): the same as for
     * giving it (rules 1 to 5), except on a place that no longer exists.
     * There, only someone holding role.grant on the platform may (and
     * role.manage too for a system role): nobody below the platform can be
     * said to cover a place that is not in the tree any more (BAJAAPP-115).
     */
    private function assertMayRevoke(int $revokerId, Role $role, ScopeNode $node): void
    {
        if ($this->tree->exists($node)) {
            $this->assertMayHandOut($revokerId, $role, $node);
            return;
        }
        if (!$this->authorizer->can($revokerId, Permission::ROLE_GRANT, ScopeNode::platform())) {
            throw new GrantRefused(GrantRefused::UNKNOWN_NODE, "There is no {$node->key()}; only holders of role.grant on the platform may take away grants on it.");
        }
        if ($role->isSystem && !$this->authorizer->can($revokerId, Permission::ROLE_MANAGE, ScopeNode::platform())) {
            throw new GrantRefused(GrantRefused::SYSTEM_ROLE, "The role '{$role->code}' is a system role: only holders of role.manage may give or take it.");
        }
    }

    /**
     * Rules 1 to 5, then the end the new grant gets (GrantExpiry, capped by
     * granterLimit()). Throws GrantRefused when a rule says no.
     */
    private function checkHandOut(int $granterId, Role $role, ScopeNode $node, ?DateTimeImmutable $requested): ?DateTimeImmutable
    {
        $this->assertMayHandOut($granterId, $role, $node);
        return $this->expiry->validUntilFor($node, $requested, $this->granterLimit($granterId, $node, [Permission::ROLE_GRANT, ...$role->permissions]));
    }

    /** Rules 1 to 5 above. */
    private function assertMayHandOut(int $granterId, Role $role, ScopeNode $node): void
    {
        if (!$this->tree->exists($node)) {
            throw new GrantRefused(GrantRefused::UNKNOWN_NODE, "There is no {$node->key()}.");
        }
        if (!$role->isAllowedAt($node->type)) {
            throw new GrantRefused(GrantRefused::ROLE_NOT_ALLOWED_HERE, "The role '{$role->code}' cannot be given on a {$node->type->value}.");
        }
        if (!$this->authorizer->can($granterId, Permission::ROLE_GRANT, $node)) {
            throw new GrantRefused(GrantRefused::NO_ROLE_GRANT, "User $granterId may not give roles on {$node->key()}.");
        }
        $missing = array_values(array_filter(
            $role->permissions,
            fn(Permission $p) => !$this->authorizer->holdsAt($granterId, $p, $node)
        ));
        if ($missing !== []) {
            $codes = implode(', ', array_map(fn(Permission $p) => $p->value, $missing));
            throw new GrantRefused(GrantRefused::ESCALATION, "The role '{$role->code}' carries permissions user $granterId does not hold on {$node->key()}: $codes.");
        }
        if ($role->isSystem && !$this->authorizer->can($granterId, Permission::ROLE_MANAGE, ScopeNode::platform())) {
            throw new GrantRefused(GrantRefused::SYSTEM_ROLE, "The role '{$role->code}' is a system role: only holders of role.manage may give or take it.");
        }
        // Last, so that somebody who may not give roles here at all hears
        // that first.
        $this->assertFitsTheProva($role, $node);
    }

    /** The second half of rule 2: a lap-counting role only on a prova with lap counting. */
    private function assertFitsTheProva(Role $role, ScopeNode $node): void
    {
        if ($node->type === ScopeType::PROVA && !$role->fitsProvaOfType($this->provaTypes->of($node))) {
            throw new GrantRefused(GrantRefused::ROLE_NOT_FOR_THIS_PROVA, "The role '{$role->code}' is for lap counting, and {$node->key()} has no lap counting.");
        }
    }

    /**
     * Rules 1, 2 and 5 of the class comment, with "holds $authority on the
     * node" in place of 3 and 4: for grantByAuthority/revokeByAuthority.
     */
    private function assertHoldsAuthority(Permission $authority, int $granterId, Role $role, ScopeNode $node): void
    {
        if (!$this->tree->exists($node)) {
            throw new GrantRefused(GrantRefused::UNKNOWN_NODE, "There is no {$node->key()}.");
        }
        if (!$role->isAllowedAt($node->type)) {
            throw new GrantRefused(GrantRefused::ROLE_NOT_ALLOWED_HERE, "The role '{$role->code}' cannot be given on a {$node->type->value}.");
        }
        if ($role->isSystem) {
            throw new GrantRefused(GrantRefused::SYSTEM_ROLE, "The role '{$role->code}' is a system role: only holders of role.manage may give or take it.");
        }
        // This door hands on counting and nothing else: never the authority
        // itself, nor the right to give roles, nor anything a platform admin
        // may have added to the role since (a controller adds counters, not
        // other controllers or prova editors).
        $beyondTheDoor = array_values(array_filter(
            $role->permissions,
            fn(Permission $p) => !in_array($p, self::AUTHORITY_DOOR_PERMISSIONS, true)
        ));
        if ($beyondTheDoor !== []) {
            $codes = implode(', ', array_map(fn(Permission $p) => $p->value, $beyondTheDoor));
            throw new GrantRefused(GrantRefused::ESCALATION, "The role '{$role->code}' carries $codes, which cannot be handed on by holding {$authority->value}: only contagem.count and contagem.pit_log can.");
        }
        if (!$this->authorizer->can($granterId, $authority, $node)) {
            throw new GrantRefused(GrantRefused::NO_ROLE_GRANT, "User $granterId does not hold {$authority->value} on {$node->key()}.");
        }
        $this->assertFitsTheProva($role, $node);
    }

    /**
     * The latest a grant made now by $granterId on $node may end
     * (BAJAAPP-115): the EARLIEST, over every permission listed, of the
     * moment the granter stops holding that permission there
     * (granterRightEnds()). Null when the granter holds every one of them
     * with no end.
     *
     * For grant() the list is role.grant plus every permission of the role
     * handed out: the granter may only give what they hold, so the grant
     * must not outlive their hold on any part of it. Example: the right to
     * give roles on a program forever, but "manage this event" only until
     * 20 March; an event manager role given on that event ends by 20 March.
     *
     * @param Permission[] $permissions
     */
    private function granterLimit(int $granterId, ScopeNode $node, array $permissions): ?DateTimeImmutable
    {
        $limit = null;
        $byCode = [];
        foreach ($permissions as $permission) {
            $byCode[$permission->value] = $permission;
        }
        foreach ($byCode as $permission) {
            $end = $this->granterRightEnds($granterId, $node, $permission);
            if ($end !== null && ($limit === null || $end < $limit)) {
                $limit = $end;
            }
        }
        return $limit;
    }

    /**
     * When the granter stops holding $permission on $node: the end of the
     * latest-ending of their grants giving it there (on $node or above).
     * Null when one of them never ends (a platform admin's, usually).
     *
     * A grant made now must not outlive it (GrantExpiry): otherwise a head
     * judge whose role ends in five days could make a judge for a year.
     */
    private function granterRightEnds(int $granterId, ScopeNode $node, Permission $permission): ?DateTimeImmutable
    {
        $covering = $this->authorizer->grantsGiving($granterId, $permission, $node);
        if ($covering === []) {
            // The assertions before this have already refused it; never read
            // "no covering grant" as "no limit".
            throw new GrantRefused(GrantRefused::NO_ROLE_GRANT, "User $granterId does not hold {$permission->value} on {$node->key()}.");
        }
        $latest = null;
        foreach ($covering as $grant) {
            if ($grant->validUntil === null) {
                return null;
            }
            if ($latest === null || $grant->validUntil > $latest) {
                $latest = $grant->validUntil;
            }
        }
        return $latest;
    }

    /** The grant row and its audit row. The caller holds the transaction. */
    private function writeGrant(int $granterId, int $userId, Role $role, ScopeNode $node, DateTimeImmutable $now, ?DateTimeImmutable $validUntil, array $extraDetails): int
    {
        $grantId = $this->grants->insert($userId, $role->id, $node, $granterId, $now, $validUntil);
        $this->audit->record(
            AuditLog::GRANT, $granterId, $now, $grantId, $role->id, $userId, $node,
            ['role' => $role->code, 'valid_until' => $validUntil === null ? null : GrantRepository::format($validUntil)] + $extraDetails
        );
        return $grantId;
    }

    /** A row of no forum account may not get a role: nobody could use it, until the day somebody is tied to it. */
    private function assertCanReceive(int $userId): void
    {
        $statement = $this->con->prepare('SELECT forum_user_id FROM user WHERE user_id = ?');
        $statement->execute([$userId]);
        $accounts = $statement->fetchAll(PDO::FETCH_COLUMN);
        if ($accounts === []) {
            throw new GrantRefused(GrantRefused::UNKNOWN_USER, "There is no user $userId.");
        }
        if ($accounts[0] === null) {
            throw new GrantRefused(GrantRefused::NO_FORUM_ACCOUNT, "User $userId is not tied to a forum account.");
        }
    }

    /**
     * Runs $work in a transaction: committed if it returns, rolled back if
     * it throws (and the exception goes on).
     */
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

    private function logRefusal(string $what, int $actorId, GrantRefused $refused, array $context): void
    {
        ($this->warn)("RBAC: $what refused", ['actor' => $actorId, 'reason' => $refused->reason, 'message' => $refused->getMessage()] + $context);
    }
}
