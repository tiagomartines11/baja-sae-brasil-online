<?php
declare(strict_types=1);

namespace Baja\Fila;

use DateTimeImmutable;

/**
 * Whether a queue is open at a given moment.
 *
 * It is worked out every time, from what the event's manager chose, and never
 * written back. So the queue opens and closes on time for everybody, even
 * when nobody has a page open.
 */
final class Schedule
{
    /** fila.status, with the values it always had. */
    public const CLOSED = 0;
    public const OPEN = 1;
    /** Closed until `opens`; then open, until `closes` when there is one. */
    public const OPENS_LATER = 2;
    /** Open until `closes`. */
    public const CLOSES_LATER = 3;

    /** The words the API uses, by value. */
    public const WORDS = [
        self::CLOSED => 'closed',
        self::OPEN => 'open',
        self::OPENS_LATER => 'opens_at',
        self::CLOSES_LATER => 'closes_at',
    ];

    public function __construct(
        public readonly int $mode,
        public readonly ?DateTimeImmutable $opens = null,
        public readonly ?DateTimeImmutable $closes = null,
    ) {
    }

    public function isOpenAt(DateTimeImmutable $now): bool
    {
        return match ($this->mode) {
            self::OPEN => true,
            // A time that is missing can only come from old rows: closed is
            // the answer that gives nobody a number by accident.
            self::OPENS_LATER => $this->opens !== null && $now >= $this->opens && !$this->hasClosedAt($now),
            self::CLOSES_LATER => $this->closes !== null && !$this->hasClosedAt($now),
            default => false,
        };
    }

    /** When it will open by itself, or null when it will not, or already did. */
    public function willOpenAt(DateTimeImmutable $now): ?DateTimeImmutable
    {
        $will = $this->mode === self::OPENS_LATER && $this->opens !== null && $now < $this->opens
            && ($this->closes === null || $this->closes > $this->opens);
        return $will ? $this->opens : null;
    }

    /** When it will close by itself, or null when it will not, or already did. */
    public function willCloseAt(DateTimeImmutable $now): ?DateTimeImmutable
    {
        $scheduled = $this->mode === self::OPENS_LATER || $this->mode === self::CLOSES_LATER;
        return $scheduled && !$this->hasClosedAt($now) ? $this->closes : null;
    }

    private function hasClosedAt(DateTimeImmutable $now): bool
    {
        return $this->closes !== null && $now >= $this->closes;
    }
}
