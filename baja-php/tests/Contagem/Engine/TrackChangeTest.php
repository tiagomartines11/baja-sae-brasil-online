<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Contagem\Engine\Data\CarState;
use Baja\Contagem\Engine\Data\EngineResult;
use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Engine\Settings;
use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\RaceScenario;

/**
 * "Mudança de pista": race control says the track changed, so the lap times
 * from before no longer say what a normal lap is.
 *
 * THE RACE IN THESE TESTS. Cars 1 to 5 lap in exactly 100 s, 7 s apart: car
 * 1 passes at 00:20, 02:00, 03:40 ... and for the last time on the old track
 * at 20:20 (car 5 at 20:48). Car 6 broke down: its last pass is at 10:41, so
 * it is "atrasado" since 13:11 (1.5 laps) and "parado" since 14:01 (2 laps).
 *
 * At 21:00 the track changes, and a lap takes 200 s. Car 1 passes at 23:40
 * (a lap partly on each track), 27:00, 30:20, 33:40; the others follow.
 * Whole laps on the new track end at 27:00, 27:07, 27:14, 27:21, 27:28,
 * 30:20, 30:27 and 30:34: with that eighth one the new pace is known.
 */
final class TrackChangeTest extends EngineTestCase
{
    private const BROKEN_DOWN = 6;

    private function raceUntilTheChange(): RaceScenario
    {
        $race = RaceScenario::withCounters(3);
        $race->start();
        $race->steadyField([1, 2, 3, 4, 5], 100, 13, '00:20');
        $race->pass(self::BROKEN_DOWN, '00:41');
        for ($seconds = 41 + 100; $seconds <= 641; $seconds += 100) {
            $race->pass(self::BROKEN_DOWN, RaceScenario::clock($seconds));
        }
        return $race;
    }

    /** The same race going on for $laps more laps of each car, at 200 s each. */
    private function raceOnTheSlowTrack(int $laps = 4): RaceScenario
    {
        $race = $this->raceUntilTheChange();
        $race->steadyField([1, 2, 3, 4, 5], 200, $laps, '23:40');
        return $race;
    }

    /** @return array{0: string, 1: ?int} */
    private function statusOf(EngineResult $result, int $car): array
    {
        return [$result->cars[$car]->status, $result->cars[$car]->statusDesdeMs];
    }

    /**
     * SITUATION: the track changed at 21:00. Nobody has passed since 20:48.
     *
     * EXPECTED: at 23:39 car 1 has been gone for almost two old laps and is
     * still "correndo": nobody knows yet how long a lap takes now. Without
     * the mark it would be "atrasado" since 22:50.
     */
    public function testNobodyBecomesLateWhileTheNewPaceIsBeingLearned(): void
    {
        $withoutMark = $this->raceUntilTheChange()->runLive('22:55');
        $this->assertSame([CarState::ATRASADO, RaceScenario::ms('22:50')], $this->statusOf($withoutMark, 1));

        $race = $this->raceUntilTheChange();
        $race->trackChange('21:00');
        foreach (['22:55', '23:39', '30:00'] as $now) {
            foreach ([1, 2, 3, 4, 5] as $car) {
                $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive($now), $car), "Car $car at $now.");
            }
        }
    }

    /**
     * SITUATION: car 6 broke down ten minutes before the track changed.
     *
     * EXPECTED: the change does not excuse it: "parado" since 14:01, by the
     * old pace, during the hold and after it. Once it passes again (31:00)
     * it is a car like the others.
     */
    public function testACarThatWasAlreadyLateStaysLateUntilItPasses(): void
    {
        $race = $this->raceOnTheSlowTrack();
        $race->trackChange('21:00');
        foreach (['21:01', '25:00', '30:40', '33:00'] as $now) {
            $this->assertSame([CarState::PARADO, RaceScenario::ms('14:01')], $this->statusOf($race->runLive($now), self::BROKEN_DOWN), "At $now.");
        }

        $race->pass(self::BROKEN_DOWN, '31:00');
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('33:00'), self::BROKEN_DOWN));
    }

    /**
     * SITUATION: car 5 passes at 24:08, during the hold, and then breaks
     * down. The new pace is known at 30:34: 200 s a lap.
     *
     * EXPECTED: held until 30:34. By the new pace it is late from 1.5 x 200 s
     * after its pass, 29:08. It was held then, so it is late since the
     * end of the hold, 30:34, and stopped since 2 x 200 s = 30:48.
     */
    public function testAfterTheHoldACarIsMeasuredByTheSlowerPace(): void
    {
        $race = $this->raceUntilTheChange();
        // The other four go on; car 5 passes once and is not seen again. A
        // seventh car takes its place among the laps the pace comes from.
        $race->steadyField([1, 2, 3, 4], 200, 4, '23:40');
        $race->pass(5, '24:08');
        $race->steadyField([7], 200, 4, '24:08');
        $race->trackChange('21:00');

        $this->assertSame([RaceScenario::ms('30:34')], $race->runLive('33:00')->timeline->newPaceKnownMs);
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('30:33'), 5));
        $this->assertSame([CarState::ATRASADO, RaceScenario::ms('30:34')], $this->statusOf($race->runLive('30:40'), 5));
        $this->assertSame([CarState::PARADO, RaceScenario::ms('30:48')], $this->statusOf($race->runLive('31:00'), 5));
    }

    /**
     * SITUATION: the track got FASTER at 21:00: 70 s a lap instead of 100.
     * The new pace is known at 24:06, with the eighth whole lap. Car 5
     * passed at 20:48, before the change, and does not come round.
     *
     * EXPECTED: part of its lap was on the old track, so it is measured by
     * the slower of the two paces, 100 s: late at the end of the hold, and
     * stopped from 20:48 + 200 s = 24:08. By the new pace alone it would be
     * stopped already when the hold ends.
     */
    public function testOnAFasterTrackTheLapUnderWayStillGetsTheOldPace(): void
    {
        $race = $this->raceUntilTheChange();
        $race->steadyField([1, 2, 3, 4], 70, 6, '21:25');
        $race->trackChange('21:00');

        $this->assertSame([RaceScenario::ms('24:06')], $race->runLive('24:30')->timeline->newPaceKnownMs);
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('24:05'), 5));
        $this->assertSame([CarState::ATRASADO, RaceScenario::ms('24:06')], $this->statusOf($race->runLive('24:07'), 5));
        $this->assertSame([CarState::PARADO, RaceScenario::ms('24:08')], $this->statusOf($race->runLive('24:09'), 5));
    }

    /**
     * SITUATION: the mark is made and then nobody completes a lap (the track
     * is blocked, say, with no red flag).
     *
     * EXPECTED: the hold lasts 15 minutes of racing, to 36:00, and then ends
     * although the new pace is unknown: the old one is back.
     */
    public function testTheHoldLastsFifteenMinutesOfRacingAtMost(): void
    {
        $race = $this->raceUntilTheChange();
        $race->trackChange('21:00');
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('35:59'), 1));
        $this->assertSame([CarState::PARADO, RaceScenario::ms('36:00')], $this->statusOf($race->runLive('36:01'), 1));
    }

    /**
     * SITUATION: the same, with a red flag from 25:00 to 55:00.
     *
     * EXPECTED: the 15 minutes do not run while the race is stopped: 4 of
     * them had passed at 25:00, so the hold ends 11 minutes after the
     * restart, at 66:00. While the flag is still open, nobody can say when.
     */
    public function testARedFlagStopsTheClockOfTheHold(): void
    {
        $race = $this->raceUntilTheChange();
        $race->trackChange('21:00');
        $race->redFlag('25:00');
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('50:00'), 1), 'Flag still open.');

        $race->restart('55:00');
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('65:59'), 1));
        $this->assertSame([CarState::PARADO, RaceScenario::ms('66:00')], $this->statusOf($race->runLive('66:01'), 1));
    }

    /**
     * SITUATION: the track changed while the race was stopped by a red flag
     * (somebody dug a new obstacle), at 25:00, between 21:00 and 40:00.
     *
     * EXPECTED: accepted like any other. The hold's 15 minutes begin with
     * the restart: it ends at 55:00.
     */
    public function testATrackChangeDuringARedFlag(): void
    {
        $race = $this->raceUntilTheChange();
        $race->redFlag('21:00');
        $race->trackChange('25:00');
        $race->restart('40:00');
        $this->assertSame([RaceScenario::ms('25:00')], $race->runLive('41:00')->timeline->trackChanges);
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive('54:59'), 1));
        $this->assertSame(CarState::PARADO, $this->statusOf($race->runLive('55:01'), 1)[0]);
    }

    /**
     * SITUATION: a mark is recorded, cancelled, restored, and corrected to
     * another time.
     *
     * EXPECTED: cancelled, it is as if it had never been: the statuses and
     * the pace are exactly those of the race without it. Restored, it is
     * back. Corrected, only the new time counts.
     */
    public function testAMarkCanBeCancelledRestoredAndCorrected(): void
    {
        $describe = fn(EngineResult $result): array => [
            array_map(fn(CarState $car): array => $car->toArray(), $result->cars), $result->ritmo, $result->timeline->trackChanges,
        ];
        $never = $describe($this->raceOnTheSlowTrack()->runLive('30:40'));

        $race = $this->raceOnTheSlowTrack();
        $mark = $race->trackChange('21:00');
        $marked = $describe($race->runLive('30:40'));
        $this->assertNotSame($never, $marked);

        $cancellation = $race->cancel($mark);
        $this->assertSame($never, $describe($race->runLive('30:40')));

        $race->cancel($cancellation);
        $this->assertSame($marked, $describe($race->runLive('30:40')));

        $race->correct($mark, '21:30');
        $this->assertSame([RaceScenario::ms('21:30')], $race->runLive('30:40')->timeline->trackChanges);
    }

    /**
     * SITUATION: marks outside the race: before the start (the start was
     * corrected to later) and after the finish.
     *
     * EXPECTED: they do nothing.
     */
    public function testAMarkOutsideTheRaceDoesNothing(): void
    {
        $race = $this->raceUntilTheChange();
        $race->trackChange('-01:00');
        $race->finish('22:00');
        $race->trackChange('22:00');
        $race->trackChange('23:00');
        $this->assertSame([], $race->runLive('30:00')->timeline->trackChanges);
    }

    /**
     * SITUATION: the track changes at 21:00 and again at 25:00, before the
     * pace of the first change was known.
     *
     * EXPECTED: the second change starts its own hold: car 1, last seen at
     * 23:40, is held through it. Car 6, late before the FIRST change, is
     * still late by the pace of that time.
     */
    public function testASecondChangeBeforeTheFirstPaceIsKnown(): void
    {
        $race = $this->raceUntilTheChange();
        $race->steadyField([1, 2, 3, 4, 5], 200, 1, '23:40');
        $race->trackChange('21:00');
        $race->trackChange('25:00');

        $result = $race->runLive('39:59');
        $this->assertSame([null, null], $result->timeline->newPaceKnownMs);
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($result, 1));
        $this->assertSame([CarState::PARADO, RaceScenario::ms('14:01')], $this->statusOf($result, self::BROKEN_DOWN));
        $this->assertSame([CarState::PARADO, RaceScenario::ms('40:00')], $this->statusOf($race->runLive('40:01'), 1));
    }

    /**
     * SITUATION: the race ends at 25:00, during the hold.
     *
     * EXPECTED: the cars keep the status they had at the finish, for ever:
     * held ones are "correndo", car 6 is "parado". When no pass is expected
     * after the finish, the ones that were running are done.
     */
    public function testTheRaceEndsDuringTheHold(): void
    {
        $race = $this->raceUntilTheChange();
        $race->trackChange('21:00');
        $race->finish('25:00');
        foreach (['25:00', '90:00'] as $now) {
            $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->runLive($now), 1), "At $now.");
            $this->assertSame([CarState::PARADO, RaceScenario::ms('14:01')], $this->statusOf($race->runLive($now), self::BROKEN_DOWN), "At $now.");
        }

        $race->settings->aposEncerramento = Settings::APOS_NENHUMA;
        $this->assertSame([CarState::FINALIZOU, RaceScenario::ms('25:00')], $this->statusOf($race->runLive('90:00'), 1));
    }

    /**
     * SITUATION: the same race with and without the mark.
     *
     * EXPECTED: the laps are the same, one by one.
     */
    public function testAMarkChangesNoLap(): void
    {
        $laps = fn(EngineResult $result): array => array_map(
            fn($lap): array => [$lap->carro, $lap->numeroVolta, $lap->tsMs, $lap->tempoVoltaMs, $lap->estado],
            $result->laps
        );
        $marked = $this->raceOnTheSlowTrack();
        $marked->trackChange('21:00');
        $this->assertSame($laps($this->raceOnTheSlowTrack()->runLive('35:00')), $laps($marked->runLive('35:00')));
    }

    /** Both types are race events like the others: stored rows know them. */
    public function testTheTypesFitTheColumn(): void
    {
        foreach ([Ocorrencia::MUDANCA_PISTA, Ocorrencia::PISTA_NAO_MUDOU] as $tipo) {
            $this->assertContains($tipo, Ocorrencia::TIPOS);
            $this->assertLessThanOrEqual(24, strlen($tipo), 'contagem_ocorrencia.tipo is a VARCHAR(24).');
        }
    }
}
