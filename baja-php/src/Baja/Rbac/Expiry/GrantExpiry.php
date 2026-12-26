<?php
declare(strict_types=1);

namespace Baja\Rbac\Expiry;

use Baja\Rbac\Clock;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Grant\GrantRepository;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Baja\SysConfig;
use Closure;
use DateTimeImmutable;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Throwable;

/**
 * When a new grant ends (user_role.valid_until).
 *
 * A grant on an event, or on one of its provas or queues, is for that
 * event: judges and queue managers should not keep access to an event
 * after it ended. When the granter does not say, it ends with the event's
 * last day (plus DAYS, when a setting asks for more):
 *
 *     valid_until = 23:59:59 on (evento.data_fim + DAYS)
 *
 * DAYS is the config key rbac.dias_apos_evento (Baja\SysConfig), 0 when
 * it is not set (BAJAAPP-116; it was 7 before). The key stays, so the
 * days can be raised again without a code change.
 *
 * A grant on a volunteer activity (BAJAAPP-119) ends the same way, with the
 * last day of its round: a round may have no event yet, and always has dates.
 *
 * An event without data_fim gives no default: the grant is REFUSED unless
 * the granter gives valid_until themselves. Guessing either way is worse:
 * too short and judges are locked out during the event; no end at all and
 * access to the event never goes away.
 *
 * A grant never outlives the granter's own right to grant there (the end
 * of their covering grant, worked out by RoleGranting):
 *
 *   - a valid_until the granter asks for that is later is REFUSED, with a
 *     message saying until when they may grant. It is not shortened
 *     behind their back;
 *   - the default end is brought forward to it when it would be later, and
 *     a grant with no default end (on a program) ends then too. Nobody
 *     asked for those dates, so using the latest one allowed is not a
 *     surprise.
 *
 * A valid_until must be in the future (a grant that would be born expired
 * is refused, not silently made). Grants above an event (program,
 * platform) have no default end.
 */
final class GrantExpiry
{
    public const CONFIG_KEY = 'rbac.dias_apos_evento';
    public const DEFAULT_DAYS_AFTER_EVENT = 0;

    /**
     * @param Closure(string): ?string $eventLastDay evento_id => evento.data_fim ('Y-m-d'), null when not set
     * @param (Closure(int): ?string)|null $activityLastDay atividade_id => the last day of its round, null when there is no such activity
     */
    public function __construct(
        private Closure $eventLastDay,
        private Clock $clock,
        private int $daysAfterEvent = self::DEFAULT_DAYS_AFTER_EVENT,
        private ?Closure $activityLastDay = null,
    ) {
    }

    public static function forDatabase(ConnectionInterface $con, Clock $clock): self
    {
        $eventLastDay = function (string $eventoId) use ($con): ?string {
            $statement = $con->prepare('SELECT data_fim FROM evento WHERE evento_id = ?');
            $statement->execute([$eventoId]);
            $dataFim = $statement->fetchAll(PDO::FETCH_COLUMN)[0] ?? null;
            return $dataFim === null ? null : (string) $dataFim;
        };
        $activityLastDay = function (int $atividadeId) use ($con): ?string {
            $statement = $con->prepare('SELECT r.fim FROM voluntario_atividade a JOIN voluntario_rodada r ON r.rodada_id = a.rodada_id WHERE a.atividade_id = ?');
            $statement->execute([$atividadeId]);
            $fim = $statement->fetchAll(PDO::FETCH_COLUMN)[0] ?? null;
            return $fim === null ? null : (string) $fim;
        };
        return new self($eventLastDay, $clock, self::configuredDays(), $activityLastDay);
    }

    /**
     * The valid_until to store for a new grant on $node.
     *
     * @param DateTimeImmutable|null $requested what the granter asked for; null for the default
     * @param DateTimeImmutable|null $granterRightEnds when the granter's own right to grant on $node ends; null when it never does
     * @throws GrantRefused VALID_UNTIL_REQUIRED, VALID_UNTIL_AFTER_GRANTER or VALID_UNTIL_IN_PAST
     */
    public function validUntilFor(ScopeNode $node, ?DateTimeImmutable $requested, ?DateTimeImmutable $granterRightEnds): ?DateTimeImmutable
    {
        if ($requested !== null) {
            if ($granterRightEnds !== null && $requested > $granterRightEnds) {
                throw new GrantRefused(
                    GrantRefused::VALID_UNTIL_AFTER_GRANTER,
                    'The granter may only give roles here until ' . GrantRepository::format($granterRightEnds)
                    . ', so this grant cannot end later (asked for ' . GrantRepository::format($requested) . ').',
                    $granterRightEnds
                );
            }
            $validUntil = $requested;
        } else {
            $validUntil = $this->defaultEnd($node);
            if ($granterRightEnds !== null && ($validUntil === null || $validUntil > $granterRightEnds)) {
                $validUntil = $granterRightEnds;
            }
        }

        if ($validUntil !== null && $validUntil <= $this->clock->now()) {
            throw new GrantRefused(GrantRefused::VALID_UNTIL_IN_PAST, 'The grant would end before it starts (valid_until is not in the future).');
        }
        return $validUntil;
    }

    /** The event's last day (+ DAYS), for a node inside an event; the round's, for an activity; null above an event. */
    private function defaultEnd(ScopeNode $node): ?DateTimeImmutable
    {
        if ($node->type === ScopeType::ATIVIDADE) {
            $lastDay = $this->activityLastDay === null ? null : ($this->activityLastDay)((int) $node->id);
            if ($lastDay === null) {
                throw new GrantRefused(GrantRefused::VALID_UNTIL_REQUIRED, "Activity {$node->id} has no last day, so this grant needs an explicit end (valid_until).");
            }
            return self::endAfterEvent(new DateTimeImmutable($lastDay), $this->daysAfterEvent);
        }
        if (!$node->type->isInsideAnEvent()) {
            return null;
        }
        $dataFim = ($this->eventLastDay)((string) $node->eventoId());
        $lastDay = $dataFim === null ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $dataFim);
        if ($lastDay === false) {
            throw new GrantRefused(
                GrantRefused::VALID_UNTIL_REQUIRED,
                "Event {$node->eventoId()} has no end date (data_fim), so this grant needs an explicit end (valid_until)."
            );
        }
        return self::endAfterEvent($lastDay, $this->daysAfterEvent);
    }

    /**
     * 23:59:59 on the day $days after $lastDay: when a grant on an event
     * ends by default. Also used by the migration of the legacy codes
     * (Baja\Rbac\Legacy\LegacyGrantPlan), so both work it out the same way.
     */
    public static function endAfterEvent(DateTimeImmutable $lastDay, int $days): DateTimeImmutable
    {
        return $lastDay->modify("+{$days} days")->setTime(23, 59, 59);
    }

    /** rbac.dias_apos_evento, or the default when it is not set or not usable. */
    public static function configuredDays(): int
    {
        try {
            $days = SysConfig::get(self::CONFIG_KEY, self::DEFAULT_DAYS_AFTER_EVENT);
        } catch (Throwable $e) {
            // No config table (it is created by a migration of its own): the default.
            return self::DEFAULT_DAYS_AFTER_EVENT;
        }
        return is_int($days) && $days >= 0 ? $days : self::DEFAULT_DAYS_AFTER_EVENT;
    }
}
