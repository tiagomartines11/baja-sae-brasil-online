<?php
declare(strict_types=1);

namespace Baja\Contagem\Engine;

/**
 * Which lap time a car is measured against when we ask "is it late?".
 *
 * Normally it is simply the lap expected of the car now. A change of the
 * track ("mudança de pista") makes it harder: the laps get longer (or
 * shorter) at once, and nobody knows by how much until some cars have gone
 * round. So, after each change:
 *
 *  1. A car that was ALREADY late when the track changed stays judged by
 *     the old pace until it passes again. The change does not excuse a car
 *     that was standing still before it.
 *  2. Nobody else becomes late while the change's hold lasts (see
 *     RaceTimeline::trackChangeHoldEnd()).
 *  3. After the hold, a car last seen before its end is measured against
 *     the slower of the two paces: part of its lap may be on each track.
 *  4. From its first pass after the hold on, everything is normal again.
 *
 * With several changes the rule is applied to one after the other: "already
 * late" at the second change is itself answered with these four points.
 */
final class LatenessRule
{
    /** The lap to measure the car against, in ms. Null when unknown. */
    public ?int $expectedMs;

    /** The car cannot have become late before this moment (the end of a hold). Null: no such limit. */
    public ?int $notBeforeMs;

    private function __construct(?int $expectedMs, ?int $notBeforeMs)
    {
        $this->expectedMs = $expectedMs;
        $this->notBeforeMs = $notBeforeMs;
    }

    /**
     * @param int $lastSeenMs the car's last pass, or its last exit from the pit lane or the fueling station
     * @param int|null $expectedMs the lap expected of the car at $nowMs
     * @param array<int, ?int> $expectedBeforeChangesMs the lap expected of it just before each track change, in order
     * @param float $lateFactor how many expected laps without a pass make a car late (Settings::$fatorAtrasado)
     * @return self|null null: the car is held, it cannot be late now
     */
    public static function at(int $nowMs, int $lastSeenMs, ?int $expectedMs, array $expectedBeforeChangesMs, float $lateFactor, RaceTimeline $timeline): ?self
    {
        return self::afterChanges($timeline->trackChangesBy($nowMs), $nowMs, $lastSeenMs, $expectedMs, $expectedBeforeChangesMs, $lateFactor, $timeline);
    }

    /**
     * The moment the car had gone $factor times the expected lap without
     * being seen, in racing time. Null when the lap is unknown, or when an
     * open red flag means that moment cannot be told yet.
     */
    public function momentPast(float $factor, int $lastSeenMs, RaceTimeline $timeline): ?int
    {
        if ($this->expectedMs === null) {
            return null;
        }
        $momentMs = $timeline->momentAfterRacing($lastSeenMs, (int) round($factor * $this->expectedMs));
        return $momentMs === null ? null : max($momentMs, $this->notBeforeMs ?? $momentMs);
    }

    /**
     * @param int $changes how many track changes to take into account: the first so many
     * @param array<int, ?int> $expectedBeforeChangesMs
     */
    private static function afterChanges(
        int $changes,
        int $nowMs,
        int $lastSeenMs,
        ?int $expectedMs,
        array $expectedBeforeChangesMs,
        float $lateFactor,
        RaceTimeline $timeline
    ): ?self {
        if ($changes === 0) {
            return new self($expectedMs, null);
        }
        $index = $changes - 1;
        $changeMs = $timeline->trackChanges[$index];
        $expectedBeforeMs = $expectedBeforeChangesMs[$index] ?? null;

        // Point 1: how did the car stand when the track changed?
        if ($lastSeenMs < $changeMs) {
            $before = self::afterChanges($index, $changeMs, $lastSeenMs, $expectedBeforeMs, $expectedBeforeChangesMs, $lateFactor, $timeline);
            $lateSinceMs = $before === null ? null : $before->momentPast($lateFactor, $lastSeenMs, $timeline);
            if ($lateSinceMs !== null && $lateSinceMs < $changeMs) {
                return $before;
            }
        }

        $holdEndMs = $timeline->trackChangeHoldEnd($index);
        if ($holdEndMs === null || $nowMs < $holdEndMs) {
            return null; // Point 2.
        }
        if ($lastSeenMs >= $holdEndMs) {
            return new self($expectedMs, null); // Point 4.
        }
        // Point 3. An unknown pace stays unknown.
        return new self($expectedMs === null ? null : max($expectedMs, $expectedBeforeMs ?? 0), $holdEndMs);
    }
}
