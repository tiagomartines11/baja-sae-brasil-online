<?php
declare(strict_types=1);

namespace Baja\Fila;

/**
 * What became of one number of a queue. The values are those stored in
 * senha.status since the first queues, so the past ones read the same.
 *
 *                          ┌───────────────► ATTENDED    the car went in
 *     WAITING ──► AT_DOOR ─┼───────────────► ABSENT      called, did not come
 *        │                 ├───────────────► GAVE_UP     the team left
 *        └─(also directly)─┴───────────────► CANCELLED   by the manager
 *
 * The four on the right are the end. A manager can still correct a mistake:
 * from one end to another, or back to WAITING. A number that goes back takes
 * its old place, because the place IS the number.
 */
enum Status: int
{
    case WAITING = 0;
    case ATTENDED = 1;
    case AT_DOOR = 2;
    case ABSENT = 3;
    case GAVE_UP = 4;
    case CANCELLED = 5;

    /** The word the API uses. */
    public function word(): string
    {
        return strtolower($this->name);
    }

    public static function fromWord(string $word): ?self
    {
        foreach (self::cases() as $status) {
            if ($status->word() === $word) {
                return $status;
            }
        }
        return null;
    }

    /** Still in the queue, or being waited for at the door. */
    public function isOpen(): bool
    {
        return $this === self::WAITING || $this === self::AT_DOOR;
    }

    /** Statuses a number only gets by being called. */
    public function wasCalled(): bool
    {
        return $this === self::AT_DOOR || $this === self::ATTENDED || $this === self::ABSENT;
    }

    /** Whether a manager may change a number from this status to that one. */
    public function mayBecome(self $to): bool
    {
        if ($this === $to) {
            return false;
        }
        // Somebody whose turn ended is not called straight to the door: they
        // go back to the line first, where everybody sees them.
        return $this->isOpen() || $to !== self::AT_DOOR;
    }
}
