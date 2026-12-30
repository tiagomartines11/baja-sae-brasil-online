<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine;

use Baja\Contagem\Engine\Data\Lap;

/**
 * Finds the times nearly all the cars became late TOGETHER.
 *
 * One late car has a problem. When nearly all of them are late at once, it
 * is the track: rain, mud, a new obstacle. Race control may not have told
 * the system yet, and without this the results page would call the whole
 * field "atrasado" and then "parado". So the cars that became late together
 * are held as "correndo" and the review page asks: did the track change?
 *
 * WHAT COUNTS. At every moment of the race:
 *
 * - A car is RUNNING when it is neither in the pit lane nor fueling and was
 *   seen in the last GONE_AFTER_LAPS expected laps. A car that broke down
 *   half an hour ago says nothing about the track now.
 * - It is SLOW when it is late now, or when its last lap took longer than
 *   what makes a car late. The second half is needed: on a track where a lap
 *   takes twice as long, each car is late only during the last quarter of
 *   each lap, and hardly ever are all of them late at the same instant.
 *
 * A slowdown lasts while at least MIN_RUNNING cars are running and more
 * than MIN_SLOW_SHARE of them are slow.
 *
 * WHAT IS LEFT OUT. Laps with a red flag or a stop in them, and anything
 * during the hold that follows a track change: race control has already
 * said why the cars are slow. And a car is only late once every counter has
 * uploaded past that moment, exactly as for its status: a phone with no
 * signal must not look like a slow track.
 *
 * It changes no lap, no time and no best lap: it only writes periods on the
 * timeline, which the status rule and the review page read.
 */
final class MassSlowdown
{
    public const MIN_RUNNING = 4;
    public const MIN_SLOW_SHARE = 0.75;
    public const GONE_AFTER_LAPS = 3.0;

    /** With no answer the hold ends after this long, in racing time. */
    public const MAX_HOLD_MS = 10 * 60000;

    /** The slowdown is taken to have begun when no more than this share of the cars were slow. */
    private const BEGINNING_SHARE = 0.25;

    /**
     * The share must stay at or below the limit this long, in racing time,
     * for the slowdown to be over. One car passing at the right moment must
     * not close the question and open a new one a few seconds later.
     */
    public const RECOVERY_MS = 2 * 60000;

    /**
     * @param array<int, Lap[]> $lapsByCar the laps of the default counting rule, pass zero first
     * @param int $untilMs now, or the finish when the race is over
     * @param callable(int): bool $allSyncedThrough see CarStatus::statusAt()
     * @return array<int, array{inicio_ms: int, de_ms: int, ate_ms: ?int, carros: int[]}> oldest first, never overlapping:
     *   `inicio_ms` when the cars began to slow down, `de_ms` when nearly all
     *   were slow, `ate_ms` when they no longer are, or will no longer be if nothing changes (null: they still are),
     *   `carros` the cars that were running and not yet late when it began
     */
    public static function find(array $lapsByCar, RaceTimeline $timeline, PaceModel $pace, Settings $settings, int $untilMs, callable $allSyncedThrough): array
    {
        if ($timeline->largadaMs === null) {
            return [];
        }
        $changes = [];
        foreach ($lapsByCar as $carro => $laps) {
            array_push($changes, ...self::changesOfCar($carro, $laps, $timeline, $pace, $settings, $allSyncedThrough));
        }
        $changes = array_filter($changes, fn(array $change): bool => $change[0] <= $untilMs);
        usort($changes, fn(array $a, array $b): int => $a[0] <=> $b[0]);
        return self::periodsOver($changes, $timeline);
    }

    /**
     * The moments at which the car starts or stops being running or slow.
     *
     * Each time the car is seen, this writes what follows if it is not seen
     * again: it becomes late, then it is gone. Only what came before the
     * next sighting (or the next stop) really happened, and is kept.
     *
     * @param Lap[] $laps
     * @param callable(int): bool $allSyncedThrough
     * @return array<int, array{0: int, 1: int, 2: bool, 3: bool, 4: bool}> [moment, car, running, slow, late now], each from then on
     */
    private static function changesOfCar(int $carro, array $laps, RaceTimeline $timeline, PaceModel $pace, Settings $settings, callable $allSyncedThrough): array
    {
        $sightings = self::sightings($carro, $laps, $timeline, $pace, $settings);
        $stopEntries = array_merge(
            array_column($timeline->pitIntervals[$carro] ?? [], 0),
            array_column($timeline->fuelIntervals[$carro] ?? [], 0)
        );
        $changes = array_map(fn(int $entryMs): array => [$entryMs, $carro, false, false, false], $stopEntries);

        foreach ($sightings as $index => [$seenMs, $lastLapWasSlow]) {
            $isInside = $timeline->isInPitAt($carro, $seenMs) || $timeline->isFuelingAt($carro, $seenMs);
            $expectedMs = $pace->expectedLapMs($carro, $seenMs);
            if ($isInside || $expectedMs === null || $timeline->isHeldByTrackChangeAt($seenMs)) {
                // Stopped, or nothing to compare it with: the car takes no
                // part until it is seen again.
                $changes[] = [$seenMs, $carro, false, false, false];
                continue;
            }
            $nextMs = $sightings[$index + 1][0] ?? PHP_INT_MAX;
            foreach ($stopEntries as $entryMs) {
                if ($entryMs > $seenMs) {
                    $nextMs = min($nextMs, $entryMs);
                }
            }

            $changes[] = [$seenMs, $carro, true, $lastLapWasSlow, false];
            $lateMs = $timeline->momentAfterRacing($seenMs, (int) round($settings->fatorAtrasado * $expectedMs));
            $trackChangedMeanwhile = $lateMs !== null && $timeline->trackChangesBy($lateMs) !== $timeline->trackChangesBy($seenMs);
            if ($lateMs !== null && $lateMs < $nextMs && !$trackChangedMeanwhile && $allSyncedThrough($lateMs)) {
                $changes[] = [$lateMs, $carro, true, true, true];
            }
            $goneMs = $timeline->momentAfterRacing($seenMs, (int) round(self::GONE_AFTER_LAPS * $expectedMs));
            if ($goneMs !== null && $goneMs < $nextMs) {
                $changes[] = [$goneMs, $carro, false, false, false];
            }
        }
        return $changes;
    }

    /**
     * Every time the car was seen: its passes, and its exits from the pit
     * lane and the fueling station.
     *
     * @param Lap[] $laps
     * @return array<int, array{0: int, 1: bool}> [moment, whether the lap completed then was a slow one], in time order
     */
    private static function sightings(int $carro, array $laps, RaceTimeline $timeline, PaceModel $pace, Settings $settings): array
    {
        $sightings = [];
        foreach ($laps as $lap) {
            if ($lap->isOfficialPass() && $timeline->isRunningAt($lap->tsMs)) {
                $sightings[] = [$lap->tsMs, self::wasSlow($lap, $timeline, $pace, $settings)];
            }
        }
        foreach ([$timeline->pitIntervals[$carro] ?? [], $timeline->fuelIntervals[$carro] ?? []] as $stays) {
            foreach ($stays as [, $exitMs]) {
                if ($exitMs !== null && $timeline->isRunningAt($exitMs)) {
                    $sightings[] = [$exitMs, false];
                }
            }
        }
        usort($sightings, fn(array $a, array $b): int => $a[0] <=> $b[0]);
        return $sightings;
    }

    private static function wasSlow(Lap $lap, RaceTimeline $timeline, PaceModel $pace, Settings $settings): bool
    {
        if (!$lap->isCounted() || $lap->interrompida || $lap->grupoAnterior === null || $lap->tempoVoltaMs === null) {
            return false;
        }
        $startMs = $lap->grupoAnterior->tsMs;
        if ($timeline->isHeldByTrackChangeAt($startMs) || $timeline->trackChangesBy($startMs) !== $timeline->trackChangesBy($lap->tsMs)) {
            return false;
        }
        $expectedMs = $pace->expectedLapMs($lap->carro, $startMs);
        return $expectedMs !== null && $lap->tempoVoltaMs > $settings->fatorAtrasado * $expectedMs;
    }

    /**
     * Goes through the race from change to change, keeping which cars are
     * running and which of them are slow, and notes the periods over the
     * limit.
     *
     * @param array<int, array{0: int, 1: int, 2: bool, 3: bool, 4: bool}> $changes in time order
     * @return array<int, array{inicio_ms: int, de_ms: int, ate_ms: ?int, carros: int[]}>
     */
    private static function periodsOver(array $changes, RaceTimeline $timeline): array
    {
        $periods = [];
        $slowByCar = []; // only the cars that are running: carro => is it slow?
        $lateSinceMs = []; // of those, the ones late now: carro => since when
        $onTimeAtTheBeginning = [];
        $openPeriod = null;
        $isCalm = true;
        $slowingSinceMs = (int) $timeline->largadaMs;

        foreach ($changes as $index => [$momentMs, $carro, $isRunning, $isSlow, $isLate]) {
            if ($openPeriod !== null && $openPeriod['ate_ms'] !== null && $openPeriod['ate_ms'] <= $momentMs) {
                $periods[] = $openPeriod;
                $openPeriod = null;
            }
            unset($slowByCar[$carro], $lateSinceMs[$carro]);
            if ($isRunning) {
                $slowByCar[$carro] = $isSlow;
            }
            if ($isLate) {
                $lateSinceMs[$carro] = $momentMs;
            }
            if (($changes[$index + 1][0] ?? null) === $momentMs) {
                continue; // More cars changed at this same moment.
            }

            $runningCount = count($slowByCar);
            $slowCount = count(array_filter($slowByCar));
            $wasCalm = $isCalm;
            $isCalm = $slowCount <= self::BEGINNING_SHARE * $runningCount;
            if ($wasCalm && !$isCalm) {
                $slowingSinceMs = $momentMs;
                // A car that became late at this very moment is one of those that slowed down together.
                $alreadyLate = array_filter($lateSinceMs, fn(int $sinceMs): bool => $sinceMs < $momentMs);
                $onTimeAtTheBeginning = array_keys(array_diff_key($slowByCar, $alreadyLate));
                sort($onTimeAtTheBeginning);
            }

            $isOver = $runningCount >= self::MIN_RUNNING && $slowCount > self::MIN_SLOW_SHARE * $runningCount;
            if ($isOver) {
                $openPeriod ??= ['inicio_ms' => $slowingSinceMs, 'de_ms' => $momentMs, 'ate_ms' => null, 'carros' => $onTimeAtTheBeginning];
                $openPeriod['ate_ms'] = null;
            } elseif ($openPeriod !== null) {
                // It will be over after a while like this (see RECOVERY_MS).
                $openPeriod['ate_ms'] ??= $timeline->momentAfterRacing($momentMs, self::RECOVERY_MS);
            }
        }
        if ($openPeriod !== null) {
            $periods[] = $openPeriod;
        }
        return $periods;
    }
}
