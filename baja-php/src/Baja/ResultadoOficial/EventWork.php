<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Throwable;

/** What EachEvent does with one event, in a process of its own. What was found until it ends is still told. */
abstract class EventWork
{
    /** Why it did not get to the end. */
    public ?string $error = null;

    public function __construct(public readonly string $eventId)
    {
    }

    final public function run(): void
    {
        try {
            FrozenView::of($this->work(...));
        } catch (Throwable $error) {
            $this->error = $error::class . ': ' . $error->getMessage();
        }
    }

    /** Whether the database lets it write. */
    abstract public function writes(): bool;

    /** Inside FrozenView. What it writes is stored when it ends well. */
    abstract protected function work(): void;
}
