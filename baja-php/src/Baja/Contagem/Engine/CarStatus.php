<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine;

use Baja\Contagem\Engine\Data\CarState;
use Baja\Contagem\Engine\Data\Lap;
use Baja\Contagem\Engine\Data\PassGroup;
use Baja\Contagem\Engine\Data\Source;

/**
 * Step 6: where each car stands at "now" — its official numbers and whether
 * it still seems to be running.
 *
 * Status is a statement about the present, so it is computed from "now" on
 * every read and never stored. That is also why undoing the finish needs no
 * code of its own: with the finish gone, the next read simply finds a race
 * that is running.
 */
final class CarStatus
{
    private Settings $settings;
    private RaceTimeline $timeline;
    private PaceModel $pace;
    private SourceAvailability $availability;

    public function __construct(Settings $settings, RaceTimeline $timeline, PaceModel $pace, SourceAvailability $availability)
    {
        $this->settings = $settings;
        $this->timeline = $timeline;
        $this->pace = $pace;
        $this->availability = $availability;
    }

    /**
     * @param int[] $cars the cars to report on
     * @param array<int, Lap[]> $lapsByCar
     * @param array<int, PassGroup[]> $groupsByCar
     * @return array<int, CarState> carro => state, in standings order
     */
    public function build(array $cars, array $lapsByCar, array $groupsByCar, int $nowMs): array
    {
        $states = [];
        foreach ($cars as $carro) {
            $state = new CarState($carro);
            $this->fillNumbers($state, $lapsByCar[$carro] ?? []);
            $this->fillCountsPerSource($state, $lapsByCar[$carro] ?? [], $groupsByCar[$carro] ?? []);
            $this->fillStatus($state, $nowMs);
            $states[$carro] = $state;
        }
        return self::inStandingsOrder($states);
    }

    /** @param Lap[] $laps */
    private function fillNumbers(CarState $state, array $laps): void
    {
        foreach ($laps as $lap) {
            if (!$lap->isOfficialPass()) {
                continue;
            }
            // Pass zero is an official pass (it is the car's "last pass"
            // until the next one) but completes no lap.
            $state->ultimaPassagemMs = $lap->tsMs;
            if (!$lap->isCounted()) {
                continue;
            }
            $state->voltas = $lap->numeroVolta;
            $state->ultimaVoltaMs = $lap->tempoVoltaMs;
            if ($lap->elegivelMelhorVolta && ($state->melhorVoltaMs === null || $lap->tempoVoltaMs < $state->melhorVoltaMs)) {
                $state->melhorVoltaMs = $lap->tempoVoltaMs;
            }
        }
    }

    /**
     * @param Lap[] $laps
     * @param PassGroup[] $groups
     */
    private function fillCountsPerSource(CarState $state, array $laps, array $groups): void
    {
        // Counted in a local list and handed over at the end: this loop
        // visits every entry of the race.
        $counts = [];
        foreach ($groups as $group) {
            if ($group->antesDaLargada && !$group->contado) {
                // Typed before the start and not accepted as the initial
                // pass: warm-up, not a pass of the race.
                continue;
            }
            foreach (array_merge($group->entries, $group->atrasados) as $entry) {
                if ($entry->fonteId === Source::REVISOR_ID) {
                    continue;
                }
                $counts[$entry->fonteId] = ($counts[$entry->fonteId] ?? 0) + 1;
            }
        }
        $state->contagemPorFonte = $counts;
        $state->contaPorFonte = CounterAccounts::ofCar($laps, $groups, $this->availability);
        $state->passagensSemContador = CounterAccounts::seenByNobody($laps);
    }

    private function fillStatus(CarState $state, int $nowMs): void
    {
        switch ($this->timeline->stateAt($nowMs)) {
            case RaceTimeline::AGUARDANDO:
                $state->voltaEsperadaMs = null;
                break;
            case RaceTimeline::ENCERRADA:
                // The status rule below still needs it: it asks how the car
                // stood at the finish.
                $state->voltaEsperadaMs = $this->pace->expectedLapAtFinishMs($state->carro, (int) $this->timeline->encerramentoMs);
                break;
            default:
                $state->voltaEsperadaMs = $this->pace->expectedLapMs($state->carro, $nowMs);
        }

        $state->voltasEsperadasAntesMs = $this->pace->expectedBeforeTrackChanges($state->carro, $state->ultimaPassagemMs);
        [$state->status, $state->statusDesdeMs] = self::statusAt(
            $nowMs,
            $state->carro,
            $state->ultimaPassagemMs,
            $state->voltaEsperadaMs,
            $this->timeline,
            $this->settings,
            fn(int $momentMs): bool => $this->availability->allSyncedThrough($momentMs),
            $state->voltasEsperadasAntesMs
        );
    }

    /**
     * The status rule itself, as a pure function of a few numbers, so that
     * it exists in exactly one place: the engine uses it here, and whoever
     * shows a stored snapshot later can ask again "and now?" without
     * rebuilding the pace model.
     *
     *   before the start   "fora", every car
     *   while it runs      see statusWhileRunning()
     *   after the finish   see statusAfterTheFinish()
     *
     * @param int|null $ultimaPassagemMs the car's last official pass, null when it has none
     * @param int|null $voltaEsperadaMs what the pace model expects of this car (after the finish: expected of it at the finish), null when unknown
     * @param callable(int): bool $allSyncedThrough tells whether every counting source has uploaded up to the given moment
     * @param array<int, ?int> $voltasEsperadasAntesMs what was expected of the car just before each track change, in order (see LatenessRule)
     * @return array{0: string, 1: ?int} [status (CarState::*), since when (ms) or null]
     */
    public static function statusAt(
        int $nowMs,
        int $carro,
        ?int $ultimaPassagemMs,
        ?int $voltaEsperadaMs,
        RaceTimeline $timeline,
        Settings $settings,
        callable $allSyncedThrough,
        array $voltasEsperadasAntesMs = []
    ): array {
        $raceState = $timeline->stateAt($nowMs);
        if ($raceState === RaceTimeline::AGUARDANDO) {
            return [CarState::FORA, null];
        }
        if ($raceState === RaceTimeline::ENCERRADA) {
            return self::statusAfterTheFinish($carro, $ultimaPassagemMs, $voltaEsperadaMs, $timeline, $settings, $allSyncedThrough, $voltasEsperadasAntesMs);
        }
        return self::statusWhileRunning($nowMs, $carro, $ultimaPassagemMs, $voltaEsperadaMs, $timeline, $settings, $allSyncedThrough, $voltasEsperadasAntesMs);
    }

    /**
     * When the flag falls the cars are all over the track, and most of them
     * still have to come round once more.
     *
     * - A car whose pass after the finish has counted is done: "finalizou",
     *   since that pass.
     * - Until then it keeps the status it had at the finish. The clock
     *   behind "atrasado" and "parado" stops with the race, so nobody
     *   becomes late after it, and a car that broke down long before is
     *   still shown as "parado".
     * - With `apos_encerramento` = "nenhuma" no other pass is expected of
     *   anybody, so a car that was "correndo" is done at the finish itself.
     *   The others keep their status, as above.
     *
     * @param callable(int): bool $allSyncedThrough
     * @param array<int, ?int> $voltasEsperadasAntesMs
     * @return array{0: string, 1: ?int}
     */
    private static function statusAfterTheFinish(
        int $carro,
        ?int $ultimaPassagemMs,
        ?int $voltaEsperadaMs,
        RaceTimeline $timeline,
        Settings $settings,
        callable $allSyncedThrough,
        array $voltasEsperadasAntesMs
    ): array {
        $finishMs = (int) $timeline->encerramentoMs;
        // Strictly after, as PassRoles has it: a pass at the very moment of
        // the finish belongs to the race, and the car still has one to come.
        if ($ultimaPassagemMs !== null && $ultimaPassagemMs > $finishMs) {
            return [CarState::FINALIZOU, $ultimaPassagemMs];
        }

        // The last millisecond of the race, not the finish itself: a stay in
        // the pit lane still open at the finish is closed AT it (StopLog),
        // so at the finish a car in the pits would no longer be there.
        [$status, $sinceMs] = self::statusWhileRunning($finishMs - 1, $carro, $ultimaPassagemMs, $voltaEsperadaMs, $timeline, $settings, $allSyncedThrough, $voltasEsperadasAntesMs);

        if ($status === CarState::CORRENDO && $settings->aposEncerramento === Settings::APOS_NENHUMA) {
            return [CarState::FINALIZOU, $finishMs];
        }
        return [$status, $sinceMs];
    }

    /**
     * The status at a moment of the race, red flags included.
     *
     * Two things can keep a car that has not passed for long from being
     * called late: a track change (LatenessRule) and nearly all the cars
     * becoming late together (MassSlowdown).
     *
     * @param callable(int): bool $allSyncedThrough
     * @param array<int, ?int> $voltasEsperadasAntesMs
     * @return array{0: string, 1: ?int}
     */
    private static function statusWhileRunning(
        int $nowMs,
        int $carro,
        ?int $ultimaPassagemMs,
        ?int $voltaEsperadaMs,
        RaceTimeline $timeline,
        Settings $settings,
        callable $allSyncedThrough,
        array $voltasEsperadasAntesMs
    ): array {
        // The pit lane and the fueling station are separate areas and a
        // car can be logged in both. The one it entered last is where it
        // was last seen going, so that is the one shown.
        $pitEntryMs = $timeline->pitEntryBefore($carro, $nowMs);
        $fuelEntryMs = $timeline->fuelEntryBefore($carro, $nowMs);
        if ($fuelEntryMs !== null && ($pitEntryMs === null || $fuelEntryMs > $pitEntryMs)) {
            return [CarState::ABASTECENDO, $fuelEntryMs];
        }
        if ($pitEntryMs !== null) {
            return [CarState::NO_BOX, $pitEntryMs];
        }

        // The stopwatch for "how long since this car last passed" does not
        // run during a red flag: nobody is passing then.
        // A car that just left the pit lane or the fueling station is known
        // to have been there, so the wait is measured from whichever is
        // latest: its last pass, its last pit exit or its last fueling
        // exit. Otherwise every stop would end "atrasado".
        $lastSeenMs = $ultimaPassagemMs ?? (int) $timeline->largadaMs;
        $lastPitExitMs = $timeline->lastPitExitBefore($carro, $nowMs);
        if ($lastPitExitMs !== null && $lastPitExitMs > $lastSeenMs) {
            $lastSeenMs = $lastPitExitMs;
        }
        $lastFuelExitMs = $timeline->lastFuelExitBefore($carro, $nowMs);
        if ($lastFuelExitMs !== null && $lastFuelExitMs > $lastSeenMs) {
            $lastSeenMs = $lastFuelExitMs;
        }

        $rule = LatenessRule::at($nowMs, $lastSeenMs, $voltaEsperadaMs, $voltasEsperadasAntesMs, $settings->fatorAtrasado, $timeline);
        if ($rule === null || $rule->expectedMs === null) {
            // The track has just changed, or it is too early in the race:
            // nobody knows what "late" means.
            return [CarState::CORRENDO, null];
        }

        $slowdown = $timeline->openMassSlowdownAt($nowMs);
        if ($slowdown !== null) {
            $lateSinceMs = $rule->momentPast($settings->fatorAtrasado, $lastSeenMs, $timeline);
            // The list comes first: the pace moves a little all the time, and
            // by today's pace a car may seem late since some seconds before
            // the slowdown began although it was not late then.
            $wasOnTime = in_array($carro, $slowdown['carros'], true);
            if ($wasOnTime || ($lateSinceMs !== null && $lateSinceMs >= $slowdown['inicio_ms'])) {
                // Late together with nearly everybody else.
                return [CarState::CORRENDO, null];
            }
        }

        $thresholds = [
            CarState::PARADO => $settings->fatorParado,
            CarState::ATRASADO => $settings->fatorAtrasado,
        ];
        foreach ($thresholds as $status => $factor) {
            $thresholdMoment = $rule->momentPast($factor, $lastSeenMs, $timeline);
            if ($thresholdMoment === null || $nowMs <= $thresholdMoment) {
                continue;
            }
            // If a counter has not uploaded up to that moment, the pass that
            // would prove the car is fine may be sitting in a phone.
            if (!$allSyncedThrough($thresholdMoment)) {
                continue;
            }
            return [$status, $thresholdMoment];
        }

        return [CarState::CORRENDO, null];
    }

    /**
     * More laps first; among equals, whoever completed them earlier. Cars
     * with no laps go last, by number, and have no position.
     *
     * @param array<int, CarState> $states
     * @return array<int, CarState>
     */
    private static function inStandingsOrder(array $states): array
    {
        uasort($states, function (CarState $a, CarState $b): int {
            if ($a->voltas !== $b->voltas) {
                return $b->voltas <=> $a->voltas;
            }
            if ($a->voltas > 0 && $a->ultimaPassagemMs !== $b->ultimaPassagemMs) {
                return $a->ultimaPassagemMs <=> $b->ultimaPassagemMs;
            }
            return $a->carro <=> $b->carro;
        });

        $position = 0;
        foreach ($states as $state) {
            if ($state->voltas > 0) {
                $position++;
                $state->posicao = $position;
            }
        }
        return $states;
    }
}
