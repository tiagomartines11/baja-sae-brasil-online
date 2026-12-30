<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine;

use Baja\Contagem\Engine\Data\Lap;

/**
 * What lap time should we expect from a given car at a given moment?
 *
 *   expected lap = field pace × car factor
 *
 * - Field pace: the median duration of the laps the whole field finished in
 *   the last `janela_ritmo_s` seconds. It follows the track as it gets
 *   muddier and slower through the race.
 * - Car factor: how this car compares to the field (0.9 = ten percent
 *   faster), taken from its own recent clean laps.
 *
 * Only "clean" laps feed the model: full laps (from one crossing of the
 * counting line to the next, so not a lap measured from the start time)
 * that do not overlap a red flag or a pit stay.
 *
 * RED FLAGS. The window is measured in racing time: the clock behind it
 * stops while the race is stopped. A red flag longer than the window would
 * otherwise empty it, and after the restart nobody would know the pace until
 * eight new laps were done.
 *
 * TRACK CHANGES. When race control says the track changed ("mudança de
 * pista"), the laps from before say nothing about the ones after. Each
 * change starts a new PERIOD: the pace of a period is taken only from laps
 * that began and ended in it. The new pace is KNOWN from the moment there
 * are MIN_LAPS_FOR_FIELD_PACE such laps from MIN_CARS_FOR_NEW_PACE cars.
 * Until then paceInForceAt() answers with the old pace, and after
 * RaceTimeline::TRACK_CHANGE_HOLD_MS without knowing, with the slower of
 * the old pace and the median of the few laps there are.
 *
 * Nothing is computed until somebody asks, and every answer is remembered.
 */
final class PaceModel
{
    /** Fewer laps than this in the window and the field pace is unknown. */
    public const MIN_LAPS_FOR_FIELD_PACE = 8;

    /** A lap at or above this many times the field pace says nothing about the car's normal pace. */
    public const MAX_CLEAN_RATIO = 1.6;

    /** After a track change, the laps the new pace is taken from must come from this many cars. */
    public const MIN_CARS_FOR_NEW_PACE = 3;

    public const CAR_FACTOR_SAMPLE_SIZE = 6;
    public const MIN_LAPS_FOR_CAR_FACTOR = 3;

    /**
     * The field pace is evaluated once per minute of the race. It is a
     * median over a quarter of an hour, so it does not move within a
     * minute, and thousands of questions then share a few hundred answers.
     */
    private const GRID_MS = 60000;

    /**
     * The pace chart holds at most a day of minutes. A race is hours long;
     * a prova started and never finished (a test left running) would
     * otherwise grow a point per minute for as long as it stays open.
     */
    public const MAX_HISTORY_POINTS = 1440;

    private int $windowMs;

    private RaceTimeline $timeline;

    /**
     * The clean laps of the field, one list per period (0 is the time before
     * the first track change), each in the order the laps ended.
     *
     * @var array<int, int[]> period => end time of each lap
     */
    private array $fieldLapEnds = [];

    /** @var array<int, int[]> period => duration of the same laps, same order */
    private array $fieldLapDurations = [];

    /** @var array<int, ?int> period => since when its pace is known, null while it is not (nothing for period 0) */
    private array $paceKnownSinceMs = [];

    /** @var array<int, array<int, ?float>> period => grid step => field pace, for every step asked about so far */
    private array $paceByGridStep = [];

    /** @var array<int, array<int, int>> period => grid step => how many laps that pace was taken from */
    private array $lapCountByGridStep = [];

    /** @var array<int, ?float> moment of the finish => field pace then (see expectedLapAtFinishMs()) */
    private array $fieldPaceAtFinish = [];

    // ----- per car -----

    /** @var array<int, Lap[]> carro => its clean laps in time order */
    private array $cleanLapsByCar = [];
    /** @var array<int, int[]> carro => since when each lap that qualifies for the car factor can be used (nearly always its end), ascending */
    private array $carLapEnds = [];
    /** @var array<int, float[]> carro => lap ÷ field pace, same order */
    private array $carLapRatios = [];
    /** @var array<int, array<int, int>> carro => moment => the answer expectedLapMs() gave (0 for "unknown") */
    private array $expectedLapByCarAndMoment = [];
    /** @var array<int, array<int, float>> carro => number of its laps finished => its factor then */
    private array $carFactorByLapsFinished = [];
    /** @var array<int, int> carro => the moment last asked about */
    private array $lastMomentAskedByCar = [];
    /** @var array<int, int> carro => how many of its laps were finished by that moment */
    private array $lapsFinishedThenByCar = [];

    /**
     * @param array<int, Lap[]> $lapsByCar
     * @param RaceTimeline|null $timeline for the red flags and the track changes; without it the race has neither
     */
    public function __construct(array $lapsByCar, Settings $settings, ?RaceTimeline $timeline = null)
    {
        $this->windowMs = $settings->janelaRitmoS * 1000;
        $this->timeline = $timeline ?? new RaceTimeline();

        $endTimes = [];
        $durations = [];
        $cars = [];
        foreach ($lapsByCar as $carro => $laps) {
            $cleanLaps = [];
            foreach ($laps as $lap) {
                if (self::isClean($lap)) {
                    $cleanLaps[] = $lap;
                    $endTimes[] = $lap->tsMs;
                    $durations[] = (int) $lap->tempoVoltaMs;
                    $cars[] = $carro;
                }
            }
            if ($cleanLaps !== []) {
                $this->cleanLapsByCar[$carro] = $cleanLaps;
            }
        }
        asort($endTimes);
        $periodCount = count($this->timeline->trackChanges) + 1;
        $this->fieldLapEnds = array_fill(0, $periodCount, []);
        $this->fieldLapDurations = $this->fieldLapEnds;
        $lapCars = $this->fieldLapEnds;
        foreach ($endTimes as $index => $endTime) {
            $period = $periodCount === 1 ? 0 : $this->periodOfLap($endTime - $durations[$index], $endTime);
            if ($period !== null) {
                $this->fieldLapEnds[$period][] = $endTime;
                $this->fieldLapDurations[$period][] = $durations[$index];
                $lapCars[$period][] = $cars[$index];
            }
        }
        for ($period = 1; $period < $periodCount; $period++) {
            $this->paceKnownSinceMs[$period] = $this->whenNewPaceIsKnown($period, $lapCars[$period]);
        }
    }

    /**
     * For each track change, in order: when the pace after it became known,
     * or null while it is not. The engine writes it on the timeline.
     *
     * @return array<int, ?int>
     */
    public function newPaceKnownMoments(): array
    {
        return array_values($this->paceKnownSinceMs);
    }

    /** The period a moment belongs to: how many times the track had changed by then. */
    private function periodAt(int $tsMs): int
    {
        return $this->timeline->trackChanges === [] ? 0 : $this->timeline->trackChangesBy($tsMs);
    }

    /** The period a lap belongs to. Null when the track changed during the lap: it is of neither. */
    private function periodOfLap(int $startMs, int $endMs): ?int
    {
        // A lap that ended at the very moment of a change was done before it.
        $period = $this->periodAt($startMs);
        return $this->periodAt($endMs - 1) === $period ? $period : null;
    }

    /**
     * The end of the first lap that completes the sample a new pace needs.
     * Laps are taken one at a time, in the order they ended, and counted
     * over the same window measuredPace() uses, so that the pace really is
     * there at the moment returned.
     *
     * @param int[] $lapCars the car of each lap of the period, in order
     */
    private function whenNewPaceIsKnown(int $period, array $lapCars): ?int
    {
        foreach ($this->fieldLapEnds[$period] as $index => $endMs) {
            $firstIndex = Stats::countAtMost($this->fieldLapEnds[$period], $this->windowBeginsMs(self::gridStepOf($endMs)));
            $lapCount = $index + 1 - $firstIndex;
            if ($lapCount < self::MIN_LAPS_FOR_FIELD_PACE) {
                continue;
            }
            if (count(array_unique(array_slice($lapCars, $firstIndex, $lapCount))) >= self::MIN_CARS_FOR_NEW_PACE) {
                return $endMs;
            }
        }
        return null;
    }

    /**
     * Median lap of the field around $tsMs, in ms, as measured. Null while
     * there is too little data; after a track change, until the new pace is
     * known.
     */
    public function fieldPaceAt(int $tsMs): ?float
    {
        $period = $this->periodAt($tsMs);
        if ($period > 0 && !$this->isPaceKnownAt($period, $tsMs)) {
            return null;
        }
        $step = self::gridStepOf($tsMs);
        if (!array_key_exists($step, $this->paceByGridStep[$period] ?? [])) {
            $this->measureFieldAt($period, $step);
        }
        return $this->paceByGridStep[$period][$step];
    }

    /**
     * The pace a car is measured against at $tsMs: the measured one, or,
     * while the track has just changed and the new pace is not known, what
     * stands in for it (see TRACK CHANGES in the class comment).
     */
    private function paceInForceAt(int $tsMs): ?float
    {
        $measured = $this->fieldPaceAt($tsMs);
        $period = $this->periodAt($tsMs);
        if ($measured !== null || $period === 0 || $this->isPaceKnownAt($period, $tsMs)) {
            return $measured;
        }
        $oldPace = $this->paceBeforeChange($period - 1);
        $changeMs = $this->timeline->trackChanges[$period - 1];
        if ($oldPace === null || $this->timeline->racingMsBetween($changeMs, $tsMs) < RaceTimeline::TRACK_CHANGE_HOLD_MS) {
            return $oldPace;
        }
        $lapsSince = Stats::countAtMost($this->fieldLapEnds[$period], $tsMs);
        $medianSince = Stats::median(array_slice($this->fieldLapDurations[$period], 0, $lapsSince));
        return max($oldPace, $medianSince ?? 0.0);
    }

    /**
     * The pace in force when the track changed: that of the last moment
     * before it.
     *
     * @param int $index position in RaceTimeline::$trackChanges
     */
    private function paceBeforeChange(int $index): ?float
    {
        return $this->paceInForceAt($this->timeline->trackChanges[$index] - 1);
    }

    private function isPaceKnownAt(int $period, int $tsMs): bool
    {
        $knownSinceMs = $this->paceKnownSinceMs[$period] ?? null;
        return $knownSinceMs !== null && $tsMs >= $knownSinceMs;
    }

    /**
     * How many clean laps of the field fieldPaceAt($tsMs) is taken from:
     * those that ended in the window (after a track change, only those done
     * entirely since it). Below MIN_LAPS_FOR_FIELD_PACE the pace is unknown,
     * and this says how far it is from being known.
     */
    public function fieldLapCountAt(int $tsMs): int
    {
        $period = $this->periodAt($tsMs);
        $step = self::gridStepOf($tsMs);
        if (!array_key_exists($step, $this->lapCountByGridStep[$period] ?? [])) {
            $this->measureFieldAt($period, $step);
        }
        return $this->lapCountByGridStep[$period][$step];
    }

    /**
     * The field pace at every step of the grid from $fromMs to $untilMs,
     * oldest first: what a chart of the pace through the race draws. Each
     * point carries the moment of its step, except the last, which carries
     * $untilMs itself (its step may be up to a minute later). Only the last
     * MAX_HISTORY_POINTS of them.
     *
     * @return array<int, array{ts_ms: int, volta_mediana_ms: ?int, voltas_na_janela: int}>
     */
    public function fieldPaceHistory(int $fromMs, int $untilMs): array
    {
        $points = [];
        $lastStep = self::gridStepOf($untilMs);
        $firstStep = max(self::gridStepOf($fromMs), $lastStep - self::MAX_HISTORY_POINTS + 1);
        for ($step = $firstStep; $step <= $lastStep; $step++) {
            $momentMs = $step === $lastStep ? $untilMs : $step * self::GRID_MS;
            $pace = $this->fieldPaceAt($momentMs);
            $points[] = [
                'ts_ms' => $momentMs,
                'volta_mediana_ms' => $pace === null ? null : (int) round($pace),
                'voltas_na_janela' => $this->fieldLapCountAt($momentMs),
            ];
        }
        return $points;
    }

    /**
     * The moment is rounded up to the grid, so that a question asked "now"
     * sees every lap completed so far.
     */
    private static function gridStepOf(int $tsMs): int
    {
        return intdiv($tsMs + self::GRID_MS - 1, self::GRID_MS);
    }

    /**
     * The field's laps are kept in the order they ended, so the laps of a
     * window are one stretch of the list, found by two binary searches.
     * A lap that ended exactly at the start of the window is no longer in
     * it; one that ended exactly at its end is.
     */
    private function measureFieldAt(int $period, int $step): void
    {
        $lapEnds = $this->fieldLapEnds[$period];
        $firstIndex = Stats::countAtMost($lapEnds, $this->windowBeginsMs($step));
        $lapCount = Stats::countAtMost($lapEnds, $step * self::GRID_MS) - $firstIndex;
        $this->lapCountByGridStep[$period][$step] = $lapCount;
        $this->paceByGridStep[$period][$step] = $this->medianOf($period, $firstIndex, $lapCount);
    }

    /** Where the window that ends at a grid step begins: that much RACING time earlier. */
    private function windowBeginsMs(int $step): int
    {
        return $this->timeline->momentBeforeRacing($step * self::GRID_MS, $this->windowMs);
    }

    private function medianOf(int $period, int $firstIndex, int $lapCount): ?float
    {
        if ($lapCount < self::MIN_LAPS_FOR_FIELD_PACE) {
            return null;
        }
        $durations = array_slice($this->fieldLapDurations[$period], $firstIndex, $lapCount);
        sort($durations);
        $middle = $lapCount >> 1;
        return $lapCount % 2 === 1
            ? (float) $durations[$middle]
            : ($durations[$middle - 1] + $durations[$middle]) / 2;
    }

    /**
     * How the car compares to the field, from its last clean laps finished
     * by $tsMs. 1.0 (an average car) until it has enough laps of its own.
     */
    public function carFactorAt(int $carro, int $tsMs): float
    {
        if (!isset($this->carLapEnds[$carro])) {
            $this->measureCar($carro);
        }
        $lapsFinished = $this->lapsFinishedBy($carro, $tsMs);
        if ($lapsFinished < self::MIN_LAPS_FOR_CAR_FACTOR) {
            return 1.0;
        }
        // The answer only changes when the car finishes another lap, and
        // it is asked for at least twice per lap (flags, best lap).
        if (!isset($this->carFactorByLapsFinished[$carro][$lapsFinished])) {
            $firstIndex = max(0, $lapsFinished - self::CAR_FACTOR_SAMPLE_SIZE);
            $recentRatios = array_slice($this->carLapRatios[$carro], $firstIndex, $lapsFinished - $firstIndex);
            $this->carFactorByLapsFinished[$carro][$lapsFinished] = (float) Stats::median($recentRatios);
        }
        return $this->carFactorByLapsFinished[$carro][$lapsFinished];
    }

    /**
     * How many of the car's qualifying laps had ended by $tsMs.
     *
     * Questions about one car nearly always come in time order (lap after
     * lap), so the previous answer is remembered and the count simply moves
     * on from there. A question about an earlier moment is answered by a
     * binary search instead.
     */
    private function lapsFinishedBy(int $carro, int $tsMs): int
    {
        $lapEnds = $this->carLapEnds[$carro];
        if ($tsMs < ($this->lastMomentAskedByCar[$carro] ?? PHP_INT_MAX)) {
            $finished = Stats::countAtMost($lapEnds, $tsMs);
        } else {
            $finished = $this->lapsFinishedThenByCar[$carro];
            $lapCount = count($lapEnds);
            while ($finished < $lapCount && $lapEnds[$finished] <= $tsMs) {
                $finished++;
            }
        }
        $this->lastMomentAskedByCar[$carro] = $tsMs;
        $this->lapsFinishedThenByCar[$carro] = $finished;
        return $finished;
    }

    /** Expected lap of the car around $tsMs, in ms. Null while the field pace is unknown. */
    public function expectedLapMs(int $carro, int $tsMs): ?int
    {
        // Asked twice for every lap (is it too short? may it be a best
        // lap?), with the same car and moment both times. The answers are
        // remembered with "unknown" written as 0, so that one look-up tells
        // "not asked yet" (nothing there) from "asked, and unknown".
        $remembered = $this->expectedLapByCarAndMoment[$carro][$tsMs] ?? -1;
        if ($remembered >= 0) {
            return $remembered === 0 ? null : $remembered;
        }
        $fieldPace = $this->paceInForceAt($tsMs);
        $expectedMs = $fieldPace === null ? null : (int) round($fieldPace * $this->carFactorAt($carro, $tsMs));
        $this->expectedLapByCarAndMoment[$carro][$tsMs] = $expectedMs ?? 0;
        return $expectedMs;
    }

    /**
     * What was expected of the car just before each track change, in order,
     * for LatenessRule: a car already late then is still measured by it.
     *
     * The pace moves a little all the time. So a car that last passed before
     * the change gets the slower of two values: the one at the change and
     * the one at that pass. Otherwise a pace that fell by some seconds
     * meanwhile could make cars late before the change that were not.
     *
     * @param int|null $lastPassMs the car's last official pass, null when it has none
     * @return array<int, ?int>
     */
    public function expectedBeforeTrackChanges(int $carro, ?int $lastPassMs = null): array
    {
        return array_map(function (int $changeMs) use ($carro, $lastPassMs): ?int {
            $atTheChangeMs = $this->expectedLapMs($carro, $changeMs - 1);
            if ($atTheChangeMs === null || $lastPassMs === null || $lastPassMs >= $changeMs) {
                return $atTheChangeMs;
            }
            return max($atTheChangeMs, $this->expectedLapMs($carro, $lastPassMs) ?? 0);
        }, $this->timeline->trackChanges);
    }

    /**
     * What was expected of the car when the race ended, in ms. Null when the
     * field pace was unknown then.
     *
     * Not the same as expectedLapMs() at that moment, which rounds the
     * moment up to the next minute. During the race that is harmless: there
     * are no laps after "now". After the finish there are, because every car
     * comes round once more, and its slow last lap must not change what was
     * expected of the others at the finish.
     */
    public function expectedLapAtFinishMs(int $carro, int $finishMs): ?int
    {
        if (!array_key_exists($finishMs, $this->fieldPaceAtFinish)) {
            $this->fieldPaceAtFinish[$finishMs] = $this->measurePaceAtFinish($finishMs);
        }
        $fieldPace = $this->fieldPaceAtFinish[$finishMs];
        return $fieldPace === null ? null : (int) round($fieldPace * $this->carFactorAt($carro, $finishMs));
    }

    private function measurePaceAtFinish(int $finishMs): ?float
    {
        $period = $this->periodAt($finishMs);
        if ($period > 0 && !$this->isPaceKnownAt($period, $finishMs)) {
            // What stands in for the new pace never looks past the moment asked about.
            return $this->paceInForceAt($finishMs);
        }
        $lapEnds = $this->fieldLapEnds[$period];
        $firstIndex = Stats::countAtMost($lapEnds, $this->windowBeginsMs(self::gridStepOf($finishMs)));
        $lapCount = Stats::countAtMost($lapEnds, $finishMs) - $firstIndex;
        return $this->medianOf($period, $firstIndex, max(0, $lapCount));
    }

    /** How each clean lap of the car compares with the field pace at the moment the lap began. */
    private function measureCar(int $carro): void
    {
        $this->carLapEnds[$carro] = [];
        $this->carLapRatios[$carro] = [];
        $lapEnds = [];
        $lapRatios = [];
        foreach ($this->cleanLapsByCar[$carro] ?? [] as $lap) {
            $lapStartMs = $lap->tsMs - (int) $lap->tempoVoltaMs;
            $period = $this->periodOfLap($lapStartMs, $lap->tsMs);
            if ($period === null) {
                continue; // The track changed during the lap.
            }
            $comparableFromMs = $lap->tsMs;
            if ($period > 0 && !$this->isPaceKnownAt($period, $lapStartMs)) {
                // Begun while the new pace was still being learned: it is
                // compared with that pace, once it is known.
                $knownSinceMs = $this->paceKnownSinceMs[$period];
                if ($knownSinceMs === null) {
                    continue;
                }
                $fieldPace = $this->fieldPaceAt($knownSinceMs);
                $comparableFromMs = max($comparableFromMs, $knownSinceMs);
            } else {
                $fieldPace = $this->fieldPaceAt($lapStartMs);
            }
            if ($fieldPace === null || $fieldPace <= 0) {
                continue;
            }
            $ratio = $lap->tempoVoltaMs / $fieldPace;
            if ($ratio < self::MAX_CLEAN_RATIO) {
                $lapEnds[] = $comparableFromMs;
                $lapRatios[] = $ratio;
            }
        }
        $this->carLapEnds[$carro] = $lapEnds;
        $this->carLapRatios[$carro] = $lapRatios;
    }

    private static function isClean(Lap $lap): bool
    {
        return $lap->isCounted()
            && $lap->grupoAnterior !== null
            && $lap->tempoVoltaMs !== null
            && $lap->tempoVoltaMs > 0
            && !$lap->interrompida;
    }
}
