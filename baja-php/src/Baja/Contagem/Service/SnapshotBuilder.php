<?php
declare(strict_types=1);

namespace Baja\Contagem\Service;

use Baja\Contagem\Engine\Data\EngineInput;
use Baja\Contagem\Engine\Data\EngineResult;
use Baja\Contagem\Engine\PublishedValues;
use Baja\Contagem\Review\StateSnapshot;

/**
 * Turns one full engine run into the plain array stored as a RaceSnapshot.
 *
 * The array has four parts, one per consumer, and the number of its format:
 *
 *   estado      what the review screen draws (built by Review\StateSnapshot)
 *   feed        the clock-independent part of the public feed
 *   tempo_real  the numbers LiveStatus needs to work out, at read time,
 *               the race clock and each car's status
 *   publicaveis each car's VOLTAS, LAST and BEST as they would be published,
 *               to compare with the scores of an event that has ended
 *   formato     FORMATO, below
 */
final class SnapshotBuilder
{
    /**
     * Raise it when a new version of the code needs something that older
     * snapshots do not have. A snapshot is only recalculated when the race
     * changes, and a race that ended months ago never does: without this
     * number it would be read by the new rules with the old contents for
     * ever. A snapshot of another format is stale (SnapshotService).
     *
     * 2: after the finish, `tempo_real.carros` keeps each car's expected
     *    lap; `publicaveis` instead of `melhores` (which nothing read).
     * 3: `tempo_real` carries the track changes, the mass slowdowns and what
     *    was expected of each car before each change.
     * 4: each car's account per counter (`conta_por_fonte`) and the passes no
     *    counter recorded (`passagens_sem_contador`).
     */
    public const FORMATO = 4;

    /**
     * @return array<string, mixed>
     */
    public static function build(ContagemService $service, EngineInput $input, EngineResult $result): array
    {
        $publishableByCar = [];
        $liveCars = [];
        foreach ($result->cars as $carro => $state) {
            $publishableByCar[$carro] = PublishedValues::forCar($state, $result->timeline);
            $liveCars[$carro] = [
                'ultima_passagem_ms' => $state->ultimaPassagemMs,
                'volta_esperada_ms' => $state->voltaEsperadaMs,
                'voltas_esperadas_antes_ms' => $state->voltasEsperadasAntesMs,
            ];
        }

        return [
            'formato' => self::FORMATO,
            'estado' => StateSnapshot::fromResult($service, $input, $result),
            'feed' => PublicFeed::fromResult($result, $service->loadTeams(false)),
            'tempo_real' => [
                'corrida' => RaceContext::describeTimeline($result->timeline),
                'sinc_min_ms' => self::earliestSyncMark($input),
                'carros' => $liveCars,
            ],
            'publicaveis' => $publishableByCar,
        ];
    }

    /**
     * How far EVERY counting source has uploaded: the earliest of their
     * marks. A car is only called late once all counters have uploaded past
     * the moment it became late; until then the pass that would prove it is
     * fine may be sitting in a phone. Null when some source has never synced.
     */
    private static function earliestSyncMark(EngineInput $input): ?int
    {
        $earliestMs = PHP_INT_MAX;
        foreach ($input->sources as $source) {
            if (!$source->countsPasses()) {
                continue;
            }
            if ($source->sincronizadoAteMs === null) {
                return null;
            }
            $earliestMs = min($earliestMs, $source->sincronizadoAteMs);
        }
        return $earliestMs;
    }
}
