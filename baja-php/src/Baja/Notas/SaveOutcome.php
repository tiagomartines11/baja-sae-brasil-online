<?php
declare(strict_types=1);

namespace Baja\Notas;

/**
 * What happened to a judge's save (ScoreSaver).
 */
final class SaveOutcome
{
    /** Stored. The points are to be worked out: Recalculations::afterAnswer(). */
    public const SAVED = 'saved';
    /** Everything typed is already stored: nothing to do, nothing in the log. */
    public const UNCHANGED = 'unchanged';
    /** A value the form does not allow; see $errors. */
    public const INVALID = 'invalid';
    /** Somebody saved the car since it was opened; see $conflict. */
    public const CONFLICT = 'conflict';
    /** The prova's fields are not the ones the form was opened with; see ScoreSaver::fieldsMark(). */
    public const FORM_CHANGED = 'form_changed';
    /** The event has ended: nothing in it changes any more (Baja\Evento\EventLock). */
    public const EVENT_ENDED = 'event_ended';
    /** The lap counting kept its lock for too long. */
    public const BUSY = 'busy';
    /** Something broke. Nothing was stored. */
    public const FAILED = 'failed';

    /**
     * @param array<string, string> $errors field code => message for the judge
     * @param int|null $version the car's version now, when the save was accepted
     */
    private function __construct(
        public readonly string $status,
        public readonly array $errors = [],
        public readonly ?Conflict $conflict = null,
        public readonly bool $clearing = false,
        public readonly ?int $version = null,
    ) {
    }

    public static function saved(int $version): self
    {
        return new self(self::SAVED, version: $version);
    }

    public static function unchanged(int $version): self
    {
        return new self(self::UNCHANGED, version: $version);
    }

    /** @param array<string, string> $errors */
    public static function invalid(array $errors): self
    {
        return new self(self::INVALID, $errors);
    }

    public static function conflict(Conflict $conflict, bool $clearing): self
    {
        return new self(self::CONFLICT, conflict: $conflict, clearing: $clearing);
    }

    public static function formChanged(): self
    {
        return new self(self::FORM_CHANGED);
    }

    public static function eventEnded(bool $clearing): self
    {
        return new self(self::EVENT_ENDED, clearing: $clearing);
    }

    public static function busy(bool $clearing): self
    {
        return new self(self::BUSY, clearing: $clearing);
    }

    public static function failed(bool $clearing): self
    {
        return new self(self::FAILED, clearing: $clearing);
    }

    /** Nothing was stored, and the judge has to do something about it. */
    public function wasRefused(): bool
    {
        return $this->status !== self::SAVED && $this->status !== self::UNCHANGED;
    }

    /** The HTTP status of the answer to a refused save. */
    public function httpStatus(): int
    {
        return match ($this->status) {
            self::INVALID => 422,
            self::CONFLICT, self::FORM_CHANGED, self::EVENT_ENDED => 409,
            self::BUSY => 503,
            self::FAILED => 500,
            default => 200,
        };
    }
}
