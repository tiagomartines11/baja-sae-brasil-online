<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Api\Resultados\TorneioEndpoint;
use Baja\Model\EventoQuery;
use Baja\Model\PremiacaoQuery;
use Baja\Premiacao\Renderer;
use Baja\Premiacao\Resolver;
use RuntimeException;
use Throwable;

/**
 * Every public answer of an ended event, made in both ways and compared as
 * text: what would change for the public with RESULTADO_OFICIAL=oficial.
 *
 * The answers are made by what makes them for a request. Left out: the field
 * "official", and the server's time.
 */
final class PublicCheck extends EventWork
{
    /** How many were compared. */
    public int $answers = 0;
    /** @var list<string> in the event, and not in its version: calculated in both ways */
    public array $notSaved = [];
    /** @var list<string> the saved races whose count is nowhere now, by prova */
    public array $lostRaces = [];
    /** @var list<Difference> new ones */
    public array $differences = [];
    /** @var list<Difference> those that were kept with the version */
    public array $known = [];
    public ?string $note = null;

    public function writes(): bool
    {
        return false;
    }

    protected function work(): void
    {
        $official = OfficialResults::forApp()->latest($this->eventId);
        if ($official === null) {
            return;
        }
        if (!EventoQuery::create()->findPk($this->eventId)->getFinalizado()) {
            $this->note = 'The event is open again: its answers are calculated.';
            return;
        }
        $now = Picture::of($this->eventId);
        $this->notSaved = array_keys(array_diff_key($now->items, $official->items));
        $known = KnownDifferences::of($official->warnings);
        foreach ($official->items as $key => $item) {
            if ($item->kind === ItemKind::Race && in_array($item->id, $now->lostRaces, true)) {
                $this->lostRaces[] = $item->id;
                continue;
            }
            try {
                $difference = $this->differenceIn($item);
            } catch (Throwable $error) {
                throw new RuntimeException($key . ': ' . $error->getMessage(), 0, $error);
            }
            if ($difference === null) {
                continue;
            }
            $found = isset($now->items[$key]) ? Comparison::of([$key => $item], [$key => $now->items[$key]]) : [];
            $found = $found ?: [new Difference(DifferenceKind::Text, $key, $difference)];
            $new = $known->newInStored($found);
            array_push($this->differences, ...$new);
            array_push($this->known, ...array_values(array_filter($found, static fn(Difference $difference): bool => !in_array($difference, $new, true))));
        }
    }

    /** Compares all the answers made from this item. @return ?string where the first one differs; null when none does */
    private function differenceIn(Item $item): ?string
    {
        $saved = $this->answersOf($item, true);
        $this->answers += count($saved);
        foreach ($this->answersOf($item, false) as $name => $calculated) {
            if ($saved[$name] !== $calculated) {
                // The bytes before the first one that is not the same.
                $at = max(0, strspn($saved[$name] ^ $calculated, "\0") - 40);
                return 'the text of an answer differs (' . $name . '): '
                    . mb_strcut($saved[$name], $at, 90, 'UTF-8') . ' -> ' . mb_strcut($calculated, $at, 90, 'UTF-8');
            }
        }
        return null;
    }

    /** @return array<string, string> */
    private function answersOf(Item $item, bool $saved): array
    {
        $table = ['evt' => $this->eventId, 'id' => $item->id];
        return match ($item->kind) {
            ItemKind::Table => [
                'table' => self::text(ResultadoEndpoint::handle($table, $saved)->body),
                'table, display=1' => self::text(ResultadoEndpoint::handle($table + ['display' => '1'], $saved)->body),
            ],
            ItemKind::Bracket => ['bracket' => self::text(TorneioEndpoint::handle($table, $saved)->body)],
            ItemKind::Awards => $this->awards($item->id, $saved),
            ItemKind::Race => [
                'race' => self::text(CorridaEndpoint::handle(['evt' => $this->eventId, 'p' => $item->id], $saved)->body),
                'feed' => self::withoutClock((string) SavedResult::raceFeedJson($this->eventId, $item->id, false, $saved)),
                'feed, pace' => self::withoutClock((string) SavedResult::raceFeedJson($this->eventId, $item->id, true, $saved)),
            ],
        };
    }

    /** @return array<string, string> */
    private function awards(string $id, bool $saved): array
    {
        $awards = PremiacaoQuery::create()->findPk($id) ?? throw new RuntimeException('not in the event any more');
        Resolver::forget();
        $winners = SavedResult::awards($awards, $saved);
        return ['page' => Renderer::renderCategoryTables($winners, 'screen'), 'PDF' => Renderer::renderPdfDocument((string) $awards->getEvento()->getNome(), $awards, $winners)];
    }

    private static function text(array $body): string
    {
        unset($body['official']);
        return self::withoutClock(Endpoint::encode($body));
    }

    /** Without the server's time and, in a race that has no finish, the race's own. */
    private static function withoutClock(string $json): string
    {
        $times = preg_match('/"(finish_ms|encerramento_ms)":null/', $json) === 1 ? 'server_time_ms|gerado_em_ms|elapsed_ms|decorrido_ms' : 'server_time_ms|gerado_em_ms';
        return (string) preg_replace('/"(' . $times . ')":\d+/', '"$1":0', $json);
    }

    public function failed(): bool
    {
        return $this->error !== null || $this->differences !== [] || $this->notSaved !== [];
    }
}
