<?php
declare(strict_types=1);

namespace Baja\Rbac\Delegation;

use DateTimeImmutable;
use RuntimeException;

/**
 * A grant, revoke or role edit that the rules do not allow. Nothing was
 * written: no grant, no audit row.
 *
 * $reason is one of the constants, for callers (and tests) to tell the
 * cases apart. The message is English, for the logs; a page shows its own
 * words for the reason (Baja\Juiz\Papeis::recusa), never the message.
 *
 * $limit is the date a page needs to explain a refusal about an end: for
 * VALID_UNTIL_AFTER_GRANTER, when the granter's own right to grant ends.
 */
final class GrantRefused extends RuntimeException
{
    /** The node does not exist (or its way up to the platform is broken). */
    public const UNKNOWN_NODE = 'unknown_node';
    public const UNKNOWN_ROLE = 'unknown_role';
    public const UNKNOWN_USER = 'unknown_user';
    /** The user's row belongs to no forum account (docs/rbac.md, "Whose row is it"). */
    public const NO_FORUM_ACCOUNT = 'no_forum_account';
    public const UNKNOWN_GRANT = 'unknown_grant';
    public const ALREADY_REVOKED = 'already_revoked';

    /** The role may not be given on this type of node (a judge on a whole event). */
    public const ROLE_NOT_ALLOWED_HERE = 'role_not_allowed_here';

    /** The granter does not hold role.grant here or above. */
    public const NO_ROLE_GRANT = 'no_role_grant';

    /** The role carries a permission the granter does not hold here. */
    public const ESCALATION = 'escalation';

    /** A system role, and the granter does not hold role.manage. */
    public const SYSTEM_ROLE = 'system_role';

    /** Role definitions may only be edited by holders of role.manage. */
    public const NO_ROLE_MANAGE = 'no_role_manage';

    /**
     * A lap-counting role (only lap-counting permissions: lap counter, pit
     * logger) on a prova that has no lap counting (prova type not "laps").
     */
    public const ROLE_NOT_FOR_THIS_PROVA = 'role_not_for_this_prova';

    /** A role definition that names no node type, or a code that is not valid. */
    public const INVALID_ROLE = 'invalid_role';

    public const VALID_UNTIL_REQUIRED = 'valid_until_required';
    public const VALID_UNTIL_IN_PAST = 'valid_until_in_past';

    /** The asked-for end is after the granter's own right to grant there ends ($limit). */
    public const VALID_UNTIL_AFTER_GRANTER = 'valid_until_after_granter';

    /** grantOnMany() was given no place at all. */
    public const NO_PLACES = 'no_places';

    /** grantOnMany() was given more places than RoleGranting::MAX_PLACES_AT_ONCE. */
    public const TOO_MANY_PLACES = 'too_many_places';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?DateTimeImmutable $limit = null,
    ) {
        parent::__construct($message);
    }
}
