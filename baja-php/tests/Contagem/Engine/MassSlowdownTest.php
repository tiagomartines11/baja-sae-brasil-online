<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Contagem\Engine\Data\CarState;
use Baja\Contagem\Engine\Data\EngineResult;
use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\RaceScenario;

/**
 * "Quase todos os carros atrasaram juntos. A pista mudou?": the engine
 * notices that nearly all the cars became late together, and holds them as
 * "correndo" for up to ten minutes while somebody answers.
 *
 * THE RACE IN THESE TESTS. Eight cars lap in exactly 100 s, 7 s apart, until
 * 20:20 (car 1) to 21:09 (car 8). A car is late after 150 s without a pass.
 * Then something happens, which each test says.
 */
final class MassSlowdownTest extends EngineTestCase
{
    private const CARS = [1, 2, 3, 4, 5, 6, 7, 8];

    private function steadyRace(): RaceScenario
    {
        $race = RaceScenario::withCounters(3);
        $race->start();
        $race->steadyField(self::CARS, 100, 13, '00:20');
        return $race;
    }

    /** From 21:00 on everybody takes 250 s a lap: car 1 passes at 24:30, 28:40 ... */
    private function raceOnASlowTrack(int $laps = 6): RaceScenario
    {
        $race = $this->steadyRace();
        $race->steadyField(self::CARS, 250, $laps, '24:30');
        return $race;
    }

    /** @return string[] the status of each car, by number */
    private function statuses(EngineResult $result): array
    {
        return array_map(fn(CarState $car): string => $car->status, $result->cars);
    }

    /** Whether the question is on the screen at that moment. */
    private function isAsking(RaceScenario $race, string $now): bool
    {
        return $race->runLive($now)->timeline->openMassSlowdownAt(RaceScenario::ms($now)) !== null;
    }

    /**
     * SITUATION: the whole field slows down and nobody told the system.
     *
     * EXPECTED: car 1 becomes late at 22:50, car 2 at 22:57, car 3 at 23:04:
     * more than a quarter, so that is when the slowdown began. With car 7,
     * at 23:32, more than three quarters are late: the question appears, and
     * the cars that became late with the others are "correndo" again. Cars 1
     * and 2 were late before it began; they stay as they are until they pass.
     */
    public function testWhenNearlyAllTheCarsBecomeLateTogetherTheyAreHeld(): void
    {
        $race = $this->raceOnASlowTrack();
        $this->assertFalse($this->isAsking($race, '23:31'));
        $this->assertSame(CarState::ATRASADO, $race->runLive('23:31')->cars[6]->status);

        $result = $race->runLive('23:33');
        $this->assertSame(
            [['inicio_ms' => RaceScenario::ms('23:04'), 'de_ms' => RaceScenario::ms('23:32'), 'ate_ms' => null, 'carros' => [3, 4, 5, 6, 7, 8]]],
            $result->timeline->massSlowdowns
        );
        $this->assertTrue($this->isAsking($race, '23:33'));
        $statuses = $this->statuses($result);
        $this->assertSame(CarState::ATRASADO, $statuses[1]);
        $this->assertSame(CarState::ATRASADO, $statuses[2]);
        foreach ([3, 4, 5, 6, 7, 8] as $car) {
            $this->assertSame(CarState::CORRENDO, $statuses[$car], "Car $car.");
        }
    }

    /**
     * SITUATION: the cars run one second apart, eight laps of 110 s and then
     * two of 100 s; the pace looks back 560 s. At their last pass, from 19:50
     * on, three of the five laps it sees are still of 110 s, so a car is late
     * 165 s later: car 1 at 22:35, car 3 at 22:37, when the slowdown begins.
     * A minute later it sees two of each and says 105 s: by that pace a car
     * is late after 157.5 s, and even car 8 has been late since 22:34.
     *
     * EXPECTED: cars 3 to 8 are held all the same: they were not late when
     * it began. The answer "Mudança de pista", at the moment the page
     * proposes, does not make them late either.
     */
    public function testAPaceThatMovedMeanwhileDoesNotMakeEverybodyLateBeforeTheBeginning(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start();
        $race->settings->janelaRitmoS = 560;
        $race->steadyField(self::CARS, 110, 9, '01:50', 1);
        $race->steadyField(self::CARS, 100, 2, '18:10', 1);

        $held = $race->runLive('23:10');
        $this->assertSame(RaceScenario::ms('22:37'), $held->timeline->massSlowdowns[0]['inicio_ms']);
        $this->assertSame(105000, $held->cars[8]->voltaEsperadaMs);
        $race->trackChange('22:37');
        $answered = $race->runLive('23:10');
        foreach ([3, 4, 5, 6, 7, 8] as $car) {
            $this->assertSame(CarState::CORRENDO, $held->cars[$car]->status, "Car $car, before the answer.");
            $this->assertSame(CarState::CORRENDO, $answered->cars[$car]->status, "Car $car, after the answer.");
        }
        $this->assertSame(CarState::ATRASADO, $held->cars[1]->status);
    }

    /**
     * SITUATION: two of the eight cars break down at the same moment. Or
     * six do (more than two thirds).
     *
     * EXPECTED: no question: the others are going round normally. The cars
     * that broke down are late, and then stopped.
     */
    public function testCarsBreakingDownTogetherAreNotASlowTrack(): void
    {
        foreach ([2, 6] as $brokenDown) {
            $race = $this->steadyRace();
            $race->steadyField(array_slice(self::CARS, $brokenDown), 100, 8, RaceScenario::clock(1320 + 7 * $brokenDown));
            foreach (['23:40', '24:30', '27:00', '30:00'] as $now) {
                $result = $race->runLive($now);
                $this->assertSame([], $result->timeline->massSlowdowns, "$brokenDown cars, at $now.");
                $this->assertContains($result->cars[1]->status, [CarState::ATRASADO, CarState::PARADO]);
                $this->assertSame(CarState::CORRENDO, $result->cars[8]->status);
            }
        }
    }

    /**
     * SITUATION: only three cars are left running and all become late.
     *
     * EXPECTED: no question: three cars may well break down by chance.
     */
    public function testFewerThanFourRunningCarsAskNothing(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start();
        $race->steadyField([1, 2, 3], 100, 13, '00:20');
        $this->assertSame([], $race->runLive('24:00')->timeline->massSlowdowns);
        $this->assertSame(CarState::PARADO, $race->runLive('24:30')->cars[1]->status);
    }

    /**
     * SITUATION: nobody answers. (The pace here looks back a whole hour, so
     * that it does not get used to the slow laps first; see the next test.)
     *
     * EXPECTED: ten minutes after the question appeared, at 33:32, it goes
     * away and the cars are judged normally. It does not come back for the
     * same slowdown, however long the cars stay slow.
     */
    public function testWithNoAnswerTheHoldEndsAfterTenMinutesAndDoesNotStartAgain(): void
    {
        $race = $this->raceOnASlowTrack(12);
        $race->settings->janelaRitmoS = 3600;
        $this->assertTrue($this->isAsking($race, '33:31'));
        foreach (['33:32', '34:00', '36:00', '40:00', '50:00', '60:00'] as $now) {
            $this->assertFalse($this->isAsking($race, $now), "At $now.");
        }
        $this->assertCount(1, $race->runLive('60:00')->timeline->massSlowdowns);
    }

    /**
     * SITUATION: nobody answers, and the pace looks back only six minutes.
     *
     * EXPECTED: before the ten minutes are over most laps in the window are
     * slow ones: 250 s is the normal lap now, nobody is late by it, and the
     * question goes away by itself.
     */
    public function testTheQuestionGoesAwayWhenThePaceHasCaughtUp(): void
    {
        $race = $this->raceOnASlowTrack(12);
        $race->settings->janelaRitmoS = 360;
        $this->assertTrue($this->isAsking($race, '26:00'));
        $this->assertFalse($this->isAsking($race, '33:30'));
        $this->assertSame([CarState::CORRENDO], array_values(array_unique($this->statuses($race->runLive('33:30')))));
    }

    /**
     * SITUATION: the cars go back to 100 s a lap, and an hour later the
     * whole field slows down again.
     *
     * EXPECTED: that is another slowdown, with a question of its own.
     */
    public function testAfterTheCarsRecoverANewSlowdownAsksAgain(): void
    {
        $race = $this->steadyRace();
        $race->steadyField(self::CARS, 250, 2, '24:30');
        $race->steadyField(self::CARS, 100, 24, '30:20');
        $race->steadyField(self::CARS, 250, 3, '72:50');
        $slowdowns = $race->runLive('75:00')->timeline->massSlowdowns;
        $this->assertCount(2, $slowdowns);
        $this->assertNotNull($slowdowns[0]['ate_ms']);
        $this->assertTrue($this->isAsking($race, '72:00'));
    }

    /**
     * SITUATION: at 25:00 somebody answers "Não mudou". Later the answer is
     * cancelled, as a button pressed by mistake.
     *
     * EXPECTED: the hold ends with the answer: the cars show as late. It
     * does not ask again. With the answer cancelled, the question is back.
     */
    public function testTheAnswerThatNothingChangedEndsTheHoldAndCanBeUndone(): void
    {
        $race = $this->steadyRace();
        $answer = $race->trackDidNotChange('25:00');
        $this->assertTrue($this->isAsking($race, '24:59'));
        foreach (['25:01', '27:00', '32:00'] as $now) {
            $this->assertFalse($this->isAsking($race, $now), "At $now.");
            $this->assertSame(CarState::PARADO, $race->runLive($now)->cars[7]->status, "At $now.");
        }

        $race->cancel($answer);
        $this->assertTrue($this->isAsking($race, '27:00'));
        $this->assertSame(CarState::CORRENDO, $race->runLive('27:00')->cars[7]->status);
    }

    /**
     * SITUATION: the answer is "Mudança de pista", at the moment the page
     * proposes: the beginning of the slowdown (23:04).
     *
     * EXPECTED: the question goes away, and the track change holds the same
     * cars in its place.
     */
    public function testTheAnswerThatTheTrackChangedTakesOver(): void
    {
        $race = $this->raceOnASlowTrack();
        $race->trackChange('23:04');
        foreach (['23:33', '25:00', '28:00'] as $now) {
            $result = $race->runLive($now);
            $this->assertFalse($this->isAsking($race, $now), "At $now.");
            $this->assertTrue($result->timeline->isHeldByTrackChangeAt(RaceScenario::ms($now)), "At $now.");
            foreach ([3, 4, 5, 6, 7, 8] as $car) {
                $this->assertSame(CarState::CORRENDO, $result->cars[$car]->status, "Car $car at $now.");
            }
        }
    }

    /**
     * SITUATION: the phone of counter 2 has had no connection since 21:30.
     *
     * EXPECTED: no question. The passes that would prove the cars are fine
     * may be in that phone; and for the same reason nobody is late either.
     */
    public function testAPhoneWithNoConnectionDoesNotLookLikeASlowTrack(): void
    {
        $race = $this->steadyRace();
        $race->syncedThrough(2, '21:30');
        $result = $race->runLive('25:00');
        $this->assertSame([], $result->timeline->massSlowdowns);
        $this->assertSame([CarState::CORRENDO], array_values(array_unique($this->statuses($result))));
    }

    /**
     * SITUATION: a red flag from 21:20 to 40:00. After the restart the cars
     * finish the lap they were on.
     *
     * EXPECTED: no question: the time the race was stopped is not time a
     * car was late, and a lap with a red flag in it says nothing.
     */
    public function testARedFlagIsNotASlowdown(): void
    {
        $race = $this->steadyRace();
        $race->redFlag('21:20');
        $race->restart('40:00');
        $race->steadyField(self::CARS, 100, 6, '40:40');
        foreach (['30:00', '40:30', '42:00', '48:00'] as $now) {
            $this->assertSame([], $race->runLive($now)->timeline->massSlowdowns, "At $now.");
        }
    }

    /**
     * SITUATION: seven of the eight cars go into the pit lane, one after
     * the other, and stay (a rain shower).
     *
     * EXPECTED: no question: a car in the pits is not late.
     */
    public function testCarsInThePitLaneDoNotCount(): void
    {
        $race = $this->steadyRace();
        foreach (array_slice(self::CARS, 0, 7) as $position => $car) {
            $race->pitIn($car, RaceScenario::clock(1290 + 7 * $position));
        }
        $race->steadyField([8], 100, 5, '22:49');
        $this->assertSame([], $race->runLive('29:00')->timeline->massSlowdowns);
    }
}
