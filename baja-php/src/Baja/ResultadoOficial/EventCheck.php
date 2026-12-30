<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Model\EventoQuery;

/**
 * Compares the official result of one event with what the app has now.
 *
 * Two comparisons, because they ask for different things:
 *
 *   stored        with the points in the database: somebody changed the event
 *                 since, or the code builds its tables in another way
 *   recalculated  with every point calculated again, in memory: a correction
 *                 of one car would change the others too
 */
final class EventCheck extends EventWork
{
    /** What it did not get to stays null. */
    public ?int $version = null;
    /** The formula engine that calculated the saved result; null when not known. */
    public ?string $engine = null;
    /** @var ?list<string> OfficialResults::alterations() */
    public ?array $alterations = null;
    /** @var ?list<Difference> without those known when it was loaded, here and below */
    public ?array $stored = null;
    /** @var ?list<Difference> only what is not in $stored */
    public ?array $recalculated = null;
    /** How many were known. */
    public int $known = 0;
    /** @var list<string> the saved races whose count is nowhere now, by prova */
    public array $lostRaces = [];
    /** Why less was compared than usual. */
    public ?string $note = null;

    public function writes(): bool
    {
        return false;
    }

    protected function work(): void
    {
        $results = OfficialResults::forApp();
        $this->alterations = $results->alterations($this->eventId);
        $official = $results->latest($this->eventId);
        if ($official === null) {
            return;
        }
        $this->version = $official->number;
        $this->engine = $official->formulaEngine;
        $this->note = match (true) {
            $official->kind === VersionKind::Imported => 'Another system worked it out: only the saved versions were checked.',
            !EventoQuery::create()->findPk($this->eventId)->getFinalizado() => 'The event is open again: only the saved versions were checked.',
            default => null,
        };
        if ($this->note !== null) {
            [$this->stored, $this->recalculated] = [[], []];
            return;
        }
        $comparison = new EventComparison($this->eventId, $official->items);
        $this->lostRaces = array_values(array_filter($comparison->now->lostRaces, static fn(string $id): bool => isset($official->items[ItemKind::Race->value . '/' . $id])));

        $known = KnownDifferences::of($official->warnings);
        $this->stored = $known->newInStored($comparison->stored);
        $this->known = count($comparison->stored) - count($this->stored);
        $recalculated = $comparison->recalculate();
        $this->recalculated = $known->newInRecalculated($recalculated);
        $this->known += count($recalculated) - count($this->recalculated);
    }

    /** Whether somebody must look: a number or a position differs, a copy was altered, or it could not be checked. */
    public function failed(): bool
    {
        return $this->error !== null || $this->alterations === null || $this->alterations !== []
            || ($this->version !== null && ($this->stored === null || $this->recalculated === null))
            || Difference::anyResult([...$this->stored ?? [], ...$this->recalculated ?? []]);
    }
}
