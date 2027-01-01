<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

use Baja\Contagem\Engine\PublishedValues;
use Baja\Contagem\Service\ContagemService;
use Baja\Contagem\Service\LockBusy;
use Baja\Contagem\Service\RaceSnapshot;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;

/**
 * The lap-counted races of an event that is about to end: each one's count, of
 * every pass stored until now, against the laps in the scores.
 */
final class Races
{
    /** @var array<string, array{prova: Prova, service: ContagemService, snapshot: RaceSnapshot}> */
    private array $races = [];

    /**
     * Counts again whatever changed since the last count, or was lost with the
     * server's memory. Like opening the review page, this corrects the scores
     * that the count publishes. Not inside FrozenView: its reads must be of now.
     *
     * @throws LockBusy when somebody else is counting and does not finish in time
     */
    public static function count(string $eventId): self
    {
        $races = new self();
        foreach (self::provas($eventId) as $prova) {
            $service = ContagemService::forProva($prova);
            $races->races[(string) $prova->getProvaId()] = ['prova' => $prova, 'service' => $service, 'snapshot' => $service->settledSnapshot()];
        }
        return $races;
    }

    /** @return list<Prova> */
    public static function provas(string $eventId): array
    {
        $laps = [];
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->orderByProvaId()->find() as $prova) {
            if ($prova->getType() === 'laps') {
                $laps[] = $prova;
            }
        }
        return $laps;
    }

    /** False when a pass or a decision arrived after the count. */
    public function areSettled(): bool
    {
        foreach ($this->races as ['service' => $service, 'snapshot' => $snapshot]) {
            if (!$service->isSettled($snapshot)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The cars whose scores are not what was counted. A prova whose count does
     * not publish has none: there the scores were never the count's.
     *
     * @return list<array{id: string, name: string, cars: list<int>, lines: list<string>}> by prova, only those that differ
     */
    public function differences(): array
    {
        $found = [];
        foreach ($this->races as $provaId => ['prova' => $prova, 'service' => $service, 'snapshot' => $snapshot]) {
            $cars = $lines = [];
            foreach ($service->differencesFrom($snapshot) as $difference) {
                $cars[$difference['carro']] = $difference['carro'];
                $lines[] = 'Carro ' . $difference['carro'] . ': ' . self::words($difference['campo'], $difference['calculado'], $difference['publicado']) . '.';
            }
            if ($lines !== []) {
                $found[] = ['id' => (string) $provaId, 'name' => (string) $prova->getNome(), 'cars' => array_values($cars), 'lines' => $lines];
            }
        }
        return $found;
    }

    private static function words(string $field, int $counted, mixed $published): string
    {
        $score = $published === null || $published === '' ? 'nada' : (is_numeric($published) ? (string) ($published + 0) : (string) json_encode($published, JSON_UNESCAPED_UNICODE));
        return match ($field) {
            PublishedValues::VOLTAS => Notice::count($counted, 'volta', 'voltas') . ' na contagem, ' . $score . ' na nota',
            PublishedValues::LAST => 'última passagem aos ' . $counted . ' s na contagem, ' . $score . ' na nota',
            default => 'melhor volta de ' . $counted . ' s na contagem, ' . $score . ' na nota',
        };
    }
}
