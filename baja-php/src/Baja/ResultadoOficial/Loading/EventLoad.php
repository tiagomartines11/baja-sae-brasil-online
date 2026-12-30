<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Loading;

use Baja\Contagem\Service\Clock;
use Baja\Formula\FormulaEngines;
use Baja\Model\EventoQuery;
use Baja\ResultadoOficial\Difference;
use Baja\ResultadoOficial\EventComparison;
use Baja\ResultadoOficial\EventWork;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\KnownDifferences;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\VersionKind;

/**
 * Loads one old event: version 1, with what the record shows. Without $apply it
 * does all but saving.
 *
 *   - What a new calculation would change does not stop it: that is what the
 *     saved result is for. It is kept with the version, as known.
 *   - What the app shows NOW, with the stored points, is another matter: if a
 *     number or a position is not the record's, either the event was changed
 *     after the record or the new code shows it in another way. Then somebody
 *     has to say that the record is right ($accepted).
 */
final class EventLoad extends EventWork
{
    public const USER = 'resultado-oficial-carregar.php';
    public const ORIGIN = 'registro da v6.1';
    /** What made the record. */
    public const RECORD_CODE = 'v6.1';
    public const RECORD_ENGINE = FormulaEngines::EVAL;

    /** resultado_oficial.avisos is a TEXT. */
    private const LONGEST_WARNINGS = 65535;

    /** Its version was there already, and nothing was done. */
    public bool $wasLoaded = false;
    /** @var ?list<Difference> record -> now, with the stored points */
    public ?array $stored = null;
    /** @var ?list<Difference> record -> calculated again; only what is not in $stored */
    public ?array $recalculated = null;
    /** Why it was not loaded, besides $error. */
    public ?string $held = null;
    public int $texts = 0;

    public function __construct(string $eventId, private readonly string $recordFolder, private readonly bool $apply, private readonly bool $accepted)
    {
        parent::__construct($eventId);
    }

    public function writes(): bool
    {
        return $this->apply;
    }

    /** Loaded, or with nothing against it. */
    public function isGood(): bool
    {
        return $this->error === null && $this->held === null;
    }

    protected function work(): void
    {
        $results = OfficialResults::forApp();
        if ($results->latest($this->eventId) !== null) {
            $this->wasLoaded = true;
            return;
        }
        $event = EventoQuery::create()->findPk($this->eventId);
        if ($event === null || !$event->getFinalizado()) {
            $this->held = $event === null ? 'It is not in the app any more.' : 'It was finished in the record, and is open now.';
            return;
        }

        $now = Picture::of($this->eventId);
        $texts = new Texts((new Record($this->recordFolder))->texts($this->eventId), $now);
        foreach ($texts->items as $key => $item) {
            if ($item->kind === ItemKind::Table && $item->body()['spoilers_active']) {
                $this->held = 'The record was made with its values hidden: ' . $key;
                return;
            }
        }
        $items = $texts->items + $texts->races;
        $this->texts = count($items);
        // The races are the app's own, so these two never list them.
        $comparison = new EventComparison($this->eventId, $items, $now);
        $this->stored = [...$comparison->stored, ...$texts->raceDifferences];
        $this->recalculated = $comparison->recalculate();

        if (!$this->accepted && Difference::anyResult($this->stored)) {
            $this->held = 'The app shows something else than the record.';
            return;
        }
        $warnings = KnownDifferences::toWarnings($comparison->stored, $this->recalculated);
        if (strlen((string) json_encode($warnings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::LONGEST_WARNINGS) {
            $this->held = 'It has too many differences to keep with its version.';
            return;
        }
        if ($this->apply) {
            $results->add($this->eventId, VersionKind::Loaded, self::USER, self::ORIGIN, $items, Clock::nowMs(), null, $warnings, self::RECORD_CODE, self::RECORD_ENGINE);
        }
    }
}
