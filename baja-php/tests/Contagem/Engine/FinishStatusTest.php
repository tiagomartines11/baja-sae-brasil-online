<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Contagem\Engine\Data\CarState;
use Baja\Contagem\Engine\Data\EngineResult;
use Baja\Contagem\Engine\Engine;
use Baja\Contagem\Engine\Settings;
use Baja\Contagem\Service\LiveStatus;
use Baja\Contagem\Service\RaceContext;
use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\RaceScenario;
use Baja\Tests\Contagem\Engine\Support\SyntheticRace;
use Baja\Tests\Contagem\Engine\Support\SyntheticRaceConfig;

/**
 * What each car's status says once race control ends the race.
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * When race control presses "Encerrar corrida" the cars are all over the
 * track. Each one still has to come round and cross the line once more, and
 * that pass counts. The live stream shows the cars' statuses while that
 * happens. In November 2026 every car became "fora" (out) the instant the
 * race ended, and all the teams vanished from the picture.
 *
 * So now:
 * - a car that has not crossed yet keeps the status it had at the finish;
 * - nobody becomes late or stopped after the finish;
 * - a car whose pass after the finish has counted is "finalizou";
 * - undoing the finish puts everything back.
 */
final class FinishStatusTest extends EngineTestCase
{
    /** Ten cars that lap in 180 s and never miss: they define the pace. */
    private const FIELD = [11, 12, 13, 14, 15, 16, 17, 18, 19, 20];

    private const IN_THE_PITS = 1;
    private const BROKE_DOWN_LONG_AGO = 2;
    private const LATE = 3;
    private const FUELING = 4;
    private const ON_TRACK = 5;

    private const FINISH = '31:30';

    /**
     * The race most tests here look at, up to (not including) the finish at
     * 31:30. Everybody laps in 180 s, so a car is late 270 s after it was
     * last seen and stopped after 360 s.
     *
     *   cars 11 to 20   last crossed between 30:00 and 31:03
     *   car 1           in the pit lane since 28:00
     *   car 2           last crossed at 12:00: stopped since 18:00
     *   car 3           last crossed at 26:30: late since 31:00, and it
     *                   would be stopped at 32:30, after the finish
     *   car 4           in the fueling station since 29:00
     *   car 5           last crossed at 29:00: fine, and it would be late
     *                   at 33:30, after the finish
     */
    private function raceUntilTheFinish(): RaceScenario
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->steadyField(self::FIELD, 180, 10);
        $race->steadyField([self::IN_THE_PITS, self::FUELING], 180, 9, '03:00');
        $race->steadyField([self::BROKE_DOWN_LONG_AGO], 180, 4, '03:00');
        $race->steadyField([self::LATE], 180, 9, '02:30');
        $race->steadyField([self::ON_TRACK], 180, 10, '02:00');
        $race->pitIn(self::IN_THE_PITS, '28:00');
        $race->fuelIn(self::FUELING, '29:00');
        return $race;
    }

    /** @return array{0: string, 1: ?int} [status, since when] */
    private function statusOf(EngineResult $result, int $car): array
    {
        return [$result->cars[$car]->status, $result->cars[$car]->statusDesdeMs];
    }

    /**
     * The five special cars as they stand at the finish.
     *
     * @return array<int, array{0: string, 1: ?int}>
     */
    private function statusesAtTheFinish(): array
    {
        return [
            self::IN_THE_PITS => [CarState::NO_BOX, RaceScenario::ms('28:00')],
            self::BROKE_DOWN_LONG_AGO => [CarState::PARADO, RaceScenario::ms('18:00')],
            self::LATE => [CarState::ATRASADO, RaceScenario::ms('31:00')],
            self::FUELING => [CarState::ABASTECENDO, RaceScenario::ms('29:00')],
            self::ON_TRACK => [CarState::CORRENDO, null],
        ];
    }

    /** @param array<int, array{0: string, 1: ?int}> $expected */
    private function assertStatuses(array $expected, EngineResult $result, string $message): void
    {
        foreach ($expected as $car => $status) {
            $this->assertSame($status, $this->statusOf($result, $car), "$message Car $car.");
        }
    }

    /**
     * SITUATION: the race ends at 31:30 and nobody has crossed yet. We look
     * a moment before the finish, at the finish, and then up to two hours
     * later.
     *
     * EXPECTED: the same statuses every time. Car 3 does not go from late to
     * stopped, car 5 does not become late, car 1 is still in the pits.
     */
    public function testEveryCarKeepsTheStatusItHadAtTheFinish(): void
    {
        $race = $this->raceUntilTheFinish();
        $this->assertStatuses($this->statusesAtTheFinish(), $race->run('31:29'), 'Before the finish.');

        $race->finish(self::FINISH);
        foreach ([self::FINISH, '31:31', '32:31', '33:31', '60:00', '150:00'] as $now) {
            $result = $race->run($now);
            $this->assertStatuses($this->statusesAtTheFinish(), $result, "At $now.");
            $this->assertSame([CarState::CORRENDO, null], $this->statusOf($result, 11), "At $now: a car of the field.");
        }
    }

    /**
     * SITUATION: after the finish car 11 crosses at 33:00, car 3 (late)
     * makes it at 34:00, and car 1 leaves the pits and crosses at 36:00.
     * Car 11 then comes round again at 37:00.
     *
     * EXPECTED: each of them is "finalizou" since the pass that counted, and
     * not before it. Car 11's second pass changes nothing. The cars that did
     * not come keep their status.
     */
    public function testACarHasFinishedOnceItsPassAfterTheFinishCounts(): void
    {
        $race = $this->raceUntilTheFinish();
        $race->finish(self::FINISH);
        $race->pass(11, '33:00');
        $race->pass(self::LATE, '34:00');
        $race->pitOut(self::IN_THE_PITS, '35:00');
        $race->pass(self::IN_THE_PITS, '36:00');
        $race->pass(11, '37:00');

        $result = $race->run('40:00');

        $this->assertSame([CarState::FINALIZOU, RaceScenario::ms('33:00')], $this->statusOf($result, 11));
        $this->assertSame([CarState::FINALIZOU, RaceScenario::ms('34:00')], $this->statusOf($result, self::LATE));
        $this->assertSame([CarState::FINALIZOU, RaceScenario::ms('36:00')], $this->statusOf($result, self::IN_THE_PITS));
        $atTheFinish = $this->statusesAtTheFinish();
        unset($atTheFinish[self::LATE], $atTheFinish[self::IN_THE_PITS]);
        $this->assertStatuses($atTheFinish, $result, 'Did not cross.');
    }

    /**
     * SITUATION: after the finish only counter 1 records car 5, at 32:00.
     * One counter alone is not a pass until a reviewer confirms it.
     *
     * EXPECTED: car 5 is still "correndo"; once confirmed, "finalizou".
     */
    public function testAPassThatDoesNotCountYetDoesNotFinishTheCar(): void
    {
        $race = $this->raceUntilTheFinish();
        $race->finish(self::FINISH);
        $lone = $race->entry(1, self::ON_TRACK, '32:00');
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->run('40:00'), self::ON_TRACK));

        $race->confirm($lone);
        $this->assertSame([CarState::FINALIZOU, RaceScenario::ms('32:00')], $this->statusOf($race->run('40:00'), self::ON_TRACK));
    }

    /**
     * SITUATION: car 5 is on the line at the very moment of the finish.
     *
     * EXPECTED: that pass belongs to the race (see AfterFinishTest), so the
     * car still has one to come: "correndo", not "finalizou".
     */
    public function testAPassAtTheMomentOfTheFinishDoesNotFinishTheCar(): void
    {
        $race = $this->raceUntilTheFinish();
        $race->finish(self::FINISH);
        $race->pass(self::ON_TRACK, self::FINISH);

        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->run('32:00'), self::ON_TRACK));
    }

    /**
     * SITUATION: race control ends the race by mistake at 31:30, car 11
     * crosses at 33:00, and at 34:00 race control cancels the finish.
     *
     * EXPECTED: every car's status, "since when" and expected lap are
     * exactly those of the same race with no finish at all. If the
     * cancellation is itself undone, the finish is back.
     */
    public function testUndoingTheFinishBringsEverythingBack(): void
    {
        $never = $this->raceUntilTheFinish();
        $never->pass(11, '33:00');

        $undone = $this->raceUntilTheFinish();
        $finish = $undone->finish(self::FINISH);
        $undone->pass(11, '33:00');
        $this->assertSame(CarState::FINALIZOU, $undone->run('34:00')->cars[11]->status);

        $cancellation = $undone->cancel($finish);
        foreach (['34:00', '45:00'] as $now) {
            $this->assertEquals($never->run($now)->cars, $undone->run($now)->cars, "At $now.");
        }

        $undone->cancel($cancellation);
        $this->assertSame(CarState::FINALIZOU, $undone->run('45:00')->cars[11]->status);
    }

    /**
     * SITUATION: race control corrects the finish from 31:30 to 33:40. Car
     * 11 crossed at 33:00 and car 5 has not been seen since 29:00.
     *
     * EXPECTED: car 11's pass is now part of the race, so it is "correndo"
     * again. Car 5 still has the status of the finish, now the later one.
     */
    public function testCorrectingTheFinishMovesTheMomentTheStatusesAreTakenFrom(): void
    {
        $race = $this->raceUntilTheFinish();
        $finish = $race->finish(self::FINISH);
        $race->pass(11, '33:00');
        $race->correct($finish, '33:40');

        $result = $race->run('50:00');

        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($result, 11));
        $this->assertSame([CarState::ATRASADO, RaceScenario::ms('33:30')], $this->statusOf($result, self::ON_TRACK));
    }

    /** A race stopped by a red flag at 29:30 that never restarts, ended by race control at $finish. */
    private function raceEndedDuringARedFlag(string $finish): RaceScenario
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->steadyField(self::FIELD, 180, 9);
        $race->steadyField([self::BROKE_DOWN_LONG_AGO], 180, 4, '03:00');
        $race->steadyField([self::ON_TRACK], 180, 10, '02:00');
        $race->redFlag('29:30');
        $race->finish($finish);
        return $race;
    }

    /**
     * SITUATION: a red flag at 29:30, and race control ends the race at
     * 40:00 without a restart. Car 11 crosses the line at 41:00.
     *
     * EXPECTED: the clock behind "late" had stood still since 29:30, so car
     * 5 (last seen at 29:00) is "correndo", at the finish and after it. Car
     * 2 is still stopped, and car 11 has finished.
     */
    public function testAFinishDuringARedFlag(): void
    {
        $race = $this->raceEndedDuringARedFlag('40:00');
        $race->pass(11, '41:00');

        foreach (['40:00', '90:00'] as $now) {
            $result = $race->run($now);
            $this->assertSame([CarState::CORRENDO, null], $this->statusOf($result, self::ON_TRACK), "At $now.");
            $this->assertSame([CarState::PARADO, RaceScenario::ms('18:00')], $this->statusOf($result, self::BROKE_DOWN_LONG_AGO), "At $now.");
        }
        $this->assertSame([CarState::FINALIZOU, RaceScenario::ms('41:00')], $this->statusOf($race->run('90:00'), 11));
    }

    /**
     * SITUATION: the same, but the red flag lasts half an hour before race
     * control ends the race. The pace looks at the last 15 minutes of
     * race, and the time the race was stopped is not part of them: the laps
     * done before the red flag still say what a lap takes.
     *
     * EXPECTED: car 2, which broke down long before the red flag, is still
     * "parado", during the red flag, at the finish and after it. (When the
     * window was measured in plain time it had emptied by then: the pace was
     * unknown and car 2 went back to "correndo".)
     */
    public function testAVeryLongRedFlagDoesNotMakeTheEngineForgetThePace(): void
    {
        $race = $this->raceEndedDuringARedFlag('60:00');

        foreach (['59:59', '60:00', '90:00'] as $now) {
            $this->assertSame([CarState::PARADO, RaceScenario::ms('18:00')], $this->statusOf($race->run($now), self::BROKE_DOWN_LONG_AGO), "At $now.");
            $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->run($now), self::ON_TRACK), "At $now.");
        }
    }

    /**
     * SITUATION: the race is set to `apos_encerramento` = "nenhuma": no pass
     * after the finish counts. Car 11 crosses at 33:00 all the same.
     *
     * EXPECTED: nothing more is expected of anybody, so a car that was
     * "correndo" is done at the finish itself: "finalizou" since 31:30, car
     * 11 included. The late, stopped, pit and fueling cars keep their status.
     */
    public function testWithNenhumaACarOnTrackIsDoneAtTheFinishItself(): void
    {
        $race = $this->raceUntilTheFinish();
        $race->settings->aposEncerramento = Settings::APOS_NENHUMA;
        $this->assertSame(CarState::CORRENDO, $race->run('31:29')->cars[self::ON_TRACK]->status);

        $race->finish(self::FINISH);
        $race->pass(11, '33:00');

        $expected = $this->statusesAtTheFinish();
        $expected[self::ON_TRACK] = [CarState::FINALIZOU, RaceScenario::ms(self::FINISH)];
        $expected[11] = [CarState::FINALIZOU, RaceScenario::ms(self::FINISH)];
        foreach ([self::FINISH, '40:00'] as $now) {
            $this->assertStatuses($expected, $race->run($now), "At $now.");
        }
    }

    /**
     * SITUATION: counter 3's phone was offline at the finish: it has
     * uploaded only up to 30:30. By the others' word car 3 has been late
     * since 31:00.
     *
     * EXPECTED: until that phone uploads, car 3 is not called late, after
     * the finish as before it. When it uploads with no pass of car 3, the
     * car is "atrasado" since 31:00. If instead the counters turn out to
     * have seen it at 31:10, it was fine at the finish: "correndo".
     */
    public function testAPhoneThatUploadsAfterTheFinishCanStillSettleAStatus(): void
    {
        $race = $this->raceUntilTheFinish();
        $race->finish(self::FINISH);
        $race->syncedThrough(3, '30:30');
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->run('35:00'), self::LATE));

        $race->syncedThrough(3, '35:00');
        $this->assertSame([CarState::ATRASADO, RaceScenario::ms('31:00')], $this->statusOf($race->run('35:00'), self::LATE));

        $race->pass(self::LATE, '31:10', [2, 3]);
        $this->assertSame([CarState::CORRENDO, null], $this->statusOf($race->run('35:00'), self::LATE));
    }

    /**
     * SITUATION: by the finish at 07:30 the field has done eight laps of
     * 180 s. Ten seconds later ten slow cars complete a lap of 400 s each,
     * which would move the median lap from 180 s to 400 s.
     *
     * EXPECTED: the expected lap stays what it was at the finish. Otherwise
     * the last crossings would change who was late when the race ended.
     */
    public function testTheExpectedLapStaysAsItWasAtTheFinish(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->steadyField([1, 2, 3, 4], 180, 3, '01:00', 1);
        $race->firstCrossing(range(21, 30), '01:00');
        $this->assertSame(180000, $race->run('07:29')->cars[1]->voltaEsperadaMs);

        $race->finish('07:30');
        foreach (range(21, 30) as $slowCar) {
            $race->pass($slowCar, '07:40');
        }

        foreach (['07:30', '07:45', '30:00'] as $now) {
            $this->assertSame(180000, $race->run($now)->cars[1]->voltaEsperadaMs, "At $now.");
        }
    }

    /**
     * SITUATION: whole generated races with pit stops, fueling stops and
     * breakdowns. We take each car's status in the last millisecond of the
     * race, and again at several moments after the finish, from the engine
     * and from what a stored snapshot holds (written to JSON and read back,
     * as Redis does).
     *
     * EXPECTED: a car that has crossed since is "finalizou" since its last
     * official pass; any other has the very status it had. The snapshot's
     * answer is always the engine's. No car is ever "fora".
     */
    public function testInWholeRacesNoStatusMovesAfterTheFinishExceptToFinished(): void
    {
        $keptByStatus = [];
        $finished = 0;
        foreach (range(1, 8) as $seed) {
            $config = SyntheticRaceConfig::withSeed($seed)->withoutHumanErrors()->withFinish();
            $race = SyntheticRace::generate($config);
            $finishMs = Engine::run($race->input())->timeline->encerramentoMs;
            $atTheFinish = Engine::run($race->input($finishMs - 1))->cars;

            foreach ([0, 20, 90, 240, 3600] as $secondsLater) {
                $input = $race->input($finishMs + $secondsLater * 1000);
                $result = Engine::run($input);
                $fromSnapshot = $this->statusesFromAStoredSnapshot($result, $input->settings, $input->nowMs);

                foreach ($result->cars as $carro => $car) {
                    $where = "Seed $seed, $secondsLater s after the finish, car $carro.";
                    if ($car->ultimaPassagemMs !== null && $car->ultimaPassagemMs > $finishMs) {
                        $this->assertSame([CarState::FINALIZOU, $car->ultimaPassagemMs], [$car->status, $car->statusDesdeMs], $where);
                        $finished++;
                    } else {
                        $before = $atTheFinish[$carro];
                        $this->assertSame([$before->status, $before->statusDesdeMs], [$car->status, $car->statusDesdeMs], $where);
                        $keptByStatus[$car->status] = true;
                    }
                    $this->assertSame(['status' => $car->status, 'status_desde_ms' => $car->statusDesdeMs], $fromSnapshot[$carro], $where);
                }
            }
        }

        $this->assertGreaterThan(0, $finished);
        // The races must be varied enough for the comparison to mean something.
        foreach ([CarState::CORRENDO, CarState::PARADO, CarState::NO_BOX] as $status) {
            $this->assertArrayHasKey($status, $keptByStatus);
        }
        $this->assertArrayNotHasKey(CarState::FORA, $keptByStatus);
    }

    /** @return array<int, array{status: string, status_desde_ms: ?int}> */
    private function statusesFromAStoredSnapshot(EngineResult $result, Settings $settings, int $nowMs): array
    {
        $cars = [];
        foreach ($result->cars as $carro => $car) {
            $cars[$carro] = ['ultima_passagem_ms' => $car->ultimaPassagemMs, 'volta_esperada_ms' => $car->voltaEsperadaMs];
        }
        $stored = json_encode([
            'corrida' => RaceContext::describeTimeline($result->timeline),
            'sinc_min_ms' => PHP_INT_MAX,
            'carros' => $cars,
        ]);
        return LiveStatus::ofCars(json_decode((string) $stored, true), $settings, $nowMs);
    }
}
