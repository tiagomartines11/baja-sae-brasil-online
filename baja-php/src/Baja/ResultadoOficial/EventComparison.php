<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Configuracao\EventCalculation;
use Baja\Model\Input;

/**
 * An event's results as they should be, against what the app has now: with the
 * points as stored, and with every point calculated again in memory. Inside
 * FrozenView. Two steps, because a formula of the second may end the process:
 * read $stored before calling recalculate().
 */
final class EventComparison
{
    public readonly Picture $now;

    /** @var list<Difference> */
    public readonly array $stored;

    /** @var array<string, list<Input>> what recalculate() worked out, by prova */
    private array $workedOut = [];

    /** @param array<string, Item> $expected */
    public function __construct(private readonly string $eventId, private readonly array $expected, ?Picture $now = null)
    {
        $this->now = $now ?? Picture::of($eventId);
        $this->stored = Comparison::of($expected, $this->now->items, $this->now->lostRaces);
    }

    /** @return list<Difference> only what is not in $stored */
    public function recalculate(): array
    {
        FrozenView::forget();
        ob_start();
        try {
            $this->workedOut = EventCalculation::ofAll($this->eventId)->entries();
        } finally {
            ob_end_clean();
        }
        $again = Picture::of($this->eventId, $this->workedOut);
        return array_values(array_filter(
            Comparison::of($this->expected, $again->items, $again->lostRaces),
            fn(Difference $difference): bool => !in_array($difference, $this->stored, false)
        ));
    }

    /** @return array<string, list<Input>> by prova; after recalculate() */
    public function workedOut(): array
    {
        return $this->workedOut;
    }
}
