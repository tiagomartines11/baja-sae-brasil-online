<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Configuracao\EventCalculation;
use Baja\Model\EventoQuery;
use Throwable;

/**
 * Compares the official result of one event with what the app has now. In a
 * process of its own (scripts/resultado-oficial/check-event.php), because a
 * formula may end the process: what was found until then is still told.
 *
 * Two comparisons, because they ask for different things:
 *
 *   stored        with the points in the database: somebody changed the event
 *                 since, or the code builds its tables in another way
 *   recalculated  with every point calculated again, in memory: a correction
 *                 of one car would change the others too
 */
final class EventCheck
{
    /** What it did not get to stays null. */
    public ?int $version = null;
    /** @var ?list<string> OfficialResults::alterations() */
    public ?array $alterations = null;
    /** @var ?list<Difference> */
    public ?array $stored = null;
    /** @var ?list<Difference> only what is not in $stored */
    public ?array $recalculated = null;
    /** @var list<string> the saved races whose count is nowhere now, by prova */
    public array $lostRaces = [];
    /** Why less was compared than usual. */
    public ?string $note = null;
    public ?string $error = null;

    public function __construct(public readonly string $eventId)
    {
    }

    public function run(): void
    {
        try {
            FrozenView::of($this->compare(...));
        } catch (Throwable $error) {
            $this->error = $error::class . ': ' . $error->getMessage();
        }
    }

    private function compare(): void
    {
        $results = OfficialResults::forApp();
        $this->alterations = $results->alterations($this->eventId);
        $official = $results->latest($this->eventId);
        if ($official === null) {
            return;
        }
        $this->version = $official->number;
        $this->note = match (true) {
            $official->kind === VersionKind::Imported => 'Another system worked it out: only the saved versions were checked.',
            !EventoQuery::create()->findPk($this->eventId)->getFinalizado() => 'The event is open again: only the saved versions were checked.',
            default => null,
        };
        if ($this->note !== null) {
            [$this->stored, $this->recalculated] = [[], []];
            return;
        }
        $now = Picture::of($this->eventId);
        $this->lostRaces = array_values(array_filter($now->lostRaces, static fn(string $id): bool => isset($official->items[ItemKind::Race->value . '/' . $id])));
        $this->stored = Comparison::of($official->items, $now->items, $now->lostRaces);

        FrozenView::forget();
        ob_start();
        try {
            $workedOut = EventCalculation::ofAll($this->eventId)->entries();
        } finally {
            ob_end_clean();
        }
        $again = Picture::of($this->eventId, $workedOut);
        $known = $this->stored;
        $this->recalculated = array_values(array_filter(
            Comparison::of($official->items, $again->items, $again->lostRaces),
            static fn(Difference $difference): bool => !in_array($difference, $known, false)
        ));
    }

    /** Whether somebody must look: a number or a position differs, a copy was altered, or it could not be checked. */
    public function failed(): bool
    {
        $isResult = static fn(Difference $difference): bool => $difference->kind === DifferenceKind::Result;
        return $this->error !== null || $this->alterations === null || $this->alterations !== []
            || ($this->version !== null && ($this->stored === null || $this->recalculated === null))
            || array_filter([...$this->stored ?? [], ...$this->recalculated ?? []], $isResult) !== [];
    }
}
