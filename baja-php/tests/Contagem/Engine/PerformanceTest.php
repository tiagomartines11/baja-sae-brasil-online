<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Contagem\Engine\Data\EngineInput;
use Baja\Contagem\Engine\Engine;
use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\SyntheticRace;
use Baja\Tests\Contagem\Engine\Support\SyntheticRaceConfig;
use Baja\Tests\Contagem\Engine\Support\SyntheticReviewer;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * How long the engine takes.
 *
 * Every upload from a counter's phone triggers a recount, and the results
 * page must show the new lap at once. So there are two speeds to keep:
 *
 * - recounting the ONE car an upload is about (`Engine::countCars`), which
 *   happens inside the upload request, several times a second;
 * - recomputing the WHOLE race with flags, pace and statuses
 *   (`Engine::run`), which happens every few seconds.
 *
 * THE TIMES THAT MATTER on a race day, on a normal machine, are still:
 *
 * - one car:                       10 milliseconds;
 * - a real-size race:             100 milliseconds;
 * - a race far bigger than any:   300 milliseconds.
 *
 * But a test cannot ask for milliseconds directly. The machines that run
 * the tests on GitHub are not all equally fast, and other work runs on them
 * at the same time, so the same code would pass one day and fail the next.
 *
 * So each run of the engine is measured beside a FIXED PIECE OF WORK in
 * plain PHP (`fixedWork`), on the same machine, one right after the other.
 * On a slow machine both take longer, and what we limit is how many TIMES
 * longer than the fixed work the engine takes. That number says something
 * about our code, and very little about the machine.
 *
 * Each limit sits between what the engine takes today and twice that: a
 * busy machine passes, and code twice as slow fails. That is also stricter
 * than the milliseconds above: today the engine needs less than half of them.
 *
 * Both are measured ten times, in turns, and the fastest of each is kept, so
 * that a hiccup of the machine does not fail the test. Only the engine call
 * is measured (not loading from the database). Entries are handed over
 * SHUFFLED, in the order phones happened to upload them, never conveniently
 * sorted by time.
 *
 * If one of these tests ever fails, the answer is NOT to raise the limit,
 * and not to make the fixed work bigger, which is the same thing.
 *
 * Two environment variables help to look closer:
 *
 * - CONTAGEM_PERF_LOG=1 writes one line per test with the measured times to
 *   the error output (they are not printed when the tests pass);
 * - CONTAGEM_PERF_SLOWER=2 calls the engine twice where the test calls it
 *   once, as if our code were twice as slow. All three tests must then FAIL.
 */
final class PerformanceTest extends EngineTestCase
{
    // How many times longer than the fixed work the engine may take.
    // Beside each: what it takes today, on GitHub's machines and on a normal
    // computer, idle and busy.
    private const LIMIT_ONE_CAR = 10;      // 6.1 to 8.0
    private const LIMIT_REAL_RACE = 6.5;   // 4.1 to 5.0
    private const LIMIT_STRESS_RACE = 4.5; // 2.7 to 3.6

    /** How many objects the fixed work handles: about as many as the engine is given entries. */
    private const FIXED_WORK_ONE_CAR = 220;
    private const FIXED_WORK_REAL_RACE = 14000;
    private const FIXED_WORK_STRESS_RACE = 39000;

    /** Recounting one car is too short to be measured alone, so it is done this many times in a row. */
    private const RECOUNTS_PER_RUN = 20;

    /** Each measurement is repeated this many times and the fastest one is kept. */
    private const RUNS = 10;

    /** A national endurance race: 64 cars, about 70 laps each, three counters. */
    private function realSizeRace(): SyntheticRace
    {
        return SyntheticRace::generate(SyntheticRaceConfig::forTiming(42, 64, 3, 225, 150));
    }

    /**
     * SITUATION: a real-size race near its end: 64 cars, about 70 laps
     * each, three counters, with the usual mistakes and some fifty reviewer
     * decisions. One more entry arrives for car 17. The server loads only
     * car 17's entries (plus all sources, decisions and race-control
     * events, as it does in reality) and recounts that car.
     *
     * EXPECTED: 6 to 8 times the fixed work, and never 10 times (10
     * milliseconds is the most we accept on a race day), and the same count
     * the full recompute gives for that car.
     */
    public function testRecountingOneCarAfterAnUploadIsFast(): void
    {
        $race = $this->realSizeRace();
        $input = $this->shuffled($race->input());
        $full = SyntheticReviewer::acceptEverySuggestion($input);
        $this->assertGreaterThan(20, count($input->decisions), 'The race must carry a realistic number of decisions.');
        $this->assertGreaterThan(100, count($input->ocorrencias), 'And a realistic pit log.');

        $car = 17;
        $onlyThatCar = clone $input;
        // "Car 17's entries" are the ones that count for car 17 after decisions.
        $carAfterDecisions = fn($entry) => isset($full->effectiveEntries[$entry->id]) ? $full->effectiveEntries[$entry->id]->carro : $entry->carro;
        $onlyThatCar->entries = array_values(array_filter($input->entries, fn($entry) => $carAfterDecisions($entry) === $car));
        $this->assertGreaterThan(190, count($onlyThatCar->entries));

        [$timesLonger, $count, $measured] = $this->measure(
            fn() => Engine::countCars($onlyThatCar, [$car]),
            self::FIXED_WORK_ONE_CAR,
            self::RECOUNTS_PER_RUN,
        );

        $this->assertSame($full->lapCount($car), $count->lapCount($car), 'And the answer is the one the full recompute gives.');
        $this->assertSame($full->cars[$car]->ultimaPassagemMs, $count->lastPassMs($car));
        $this->assertGreaterThan(60, $count->lapCount($car));
        $this->assertLessThan(self::LIMIT_ONE_CAR, $timesLonger, $measured);
    }

    /**
     * SITUATION: the same real-size race (about 14,000 typed entries),
     * recomputed from scratch: laps, lap times, pace, flags, statuses.
     *
     * EXPECTED: about 4 times the fixed work, and never 6.5 times (100
     * milliseconds is the most we accept on a race day).
     */
    public function testAFullRecomputeOfARealSizeRaceIsFast(): void
    {
        $race = $this->realSizeRace();
        $input = $this->shuffled($race->input());
        $this->assertGreaterThanOrEqual(13000, count($input->entries), 'The race must be as big as promised.');
        $this->assertGreaterThanOrEqual(68, array_sum($race->truthLapsByCar) / count($race->truthLapsByCar));

        [$timesLonger, $result, $measured] = $this->measure(fn() => Engine::run($input), self::FIXED_WORK_REAL_RACE);

        $this->assertRoughlyTheTruth($race, array_sum(array_map(fn($car) => $car->voltas, $result->cars)));
        $this->assertLessThan(self::LIMIT_REAL_RACE, $timesLonger, $measured);
    }

    /**
     * SITUATION: a race far bigger than any real one: 100 cars, about 100
     * laps each, four counters. Roughly 39,000 typed entries.
     *
     * EXPECTED: about 3 times the fixed work, and never 4.5 times (300
     * milliseconds is the most we accept).
     */
    public function testAFullRecomputeOfAHundredCarsTimesAHundredLapsIsFast(): void
    {
        $race = SyntheticRace::generate(SyntheticRaceConfig::forTiming(42, 100, 4, 310, 150));
        $input = $this->shuffled($race->input());
        $this->assertGreaterThanOrEqual(38000, count($input->entries), 'The race must be as big as promised.');
        $this->assertGreaterThanOrEqual(95, array_sum($race->truthLapsByCar) / count($race->truthLapsByCar));

        [$timesLonger, $result, $measured] = $this->measure(fn() => Engine::run($input), self::FIXED_WORK_STRESS_RACE);

        $this->assertRoughlyTheTruth($race, array_sum(array_map(fn($car) => $car->voltas, $result->cars)));
        $this->assertLessThan(self::LIMIT_STRESS_RACE, $timesLonger, $measured);
    }

    /** The same input with its entries in a random (but repeatable) order. */
    private function shuffled(EngineInput $input): EngineInput
    {
        $input->entries = (new Randomizer(new Mt19937(7)))->shuffleArray($input->entries);
        return $input;
    }

    /**
     * Measures the engine beside the fixed work, in turns.
     *
     * @template T
     * @param callable(): T $engineCall
     * @param int $objects how many objects the fixed work handles
     * @param int $callsPerRun how many engine calls (and pieces of fixed work) are measured together
     * @return array{0: float, 1: T, 2: string} how many times longer than the fixed work the engine
     *         took, its last result, and a sentence with both times
     */
    private function measure(callable $engineCall, int $objects, int $callsPerRun = 1): array
    {
        // Normally 1. With 2, the engine is twice as slow (see the top of this file).
        $slower = max(1, (int) getenv('CONTAGEM_PERF_SLOWER'));

        $fixedWorkMs = PHP_FLOAT_MAX;
        $engineMs = PHP_FLOAT_MAX;
        $result = null;
        for ($run = 0; $run < self::RUNS; $run++) {
            // The previous run's result is thrown away BEFORE the clock
            // starts, so that freeing it is not charged to the next run.
            $result = null;

            $startedAt = hrtime(true);
            for ($call = 0; $call < $callsPerRun; $call++) {
                $this->fixedWork($objects);
            }
            $fixedWorkMs = min($fixedWorkMs, (hrtime(true) - $startedAt) / 1e6);

            $startedAt = hrtime(true);
            for ($call = 0; $call < $callsPerRun * $slower; $call++) {
                $result = $engineCall();
            }
            $engineMs = min($engineMs, (hrtime(true) - $startedAt) / 1e6);
        }

        $timesLonger = $engineMs / $fixedWorkMs;
        $measured = sprintf(
            'The engine took %.2f ms (%d call(s)) and the fixed work %.2f ms: %.2f times longer.',
            $engineMs,
            $callsPerRun * $slower,
            $fixedWorkMs,
            $timesLonger,
        );
        if (getenv('CONTAGEM_PERF_LOG')) {
            fwrite(STDERR, sprintf("PERF %s: %s\n", $this->name(), $measured));
        }
        return [$timesLonger, $result, $measured];
    }

    /**
     * The fixed piece of work: always the same, and none of our code.
     *
     * It does what the engine does most, so that a slow machine slows both
     * alike: it creates many small objects, groups them by car, sorts each
     * group by time and walks through it building an array. (A plain loop of
     * sums was tried: a busy machine slows it much less than the engine,
     * because it hardly uses the memory.)
     *
     * It also handles about as many objects as the engine is given entries,
     * because a busy machine slows a big piece of work more than a small one.
     *
     * Don't change it: the limits at the top were chosen for exactly this.
     */
    private function fixedWork(int $objects): int
    {
        $byCar = [];
        $number = 7;
        for ($i = 0; $i < $objects; $i++) {
            // Numbers that look random but are the same every time.
            $number = ($number * 48271) % 2147483647;
            $mark = new \stdClass();
            $mark->id = $i;
            $mark->car = $number % 64;
            $mark->at = $number % 14400000;
            $byCar[$mark->car][] = $mark;
        }

        $total = 0;
        foreach ($byCar as $car => $marks) {
            usort($marks, static fn($a, $b) => [$a->at, $a->id] <=> [$b->at, $b->id]);
            $laps = [];
            $previous = null;
            foreach ($marks as $mark) {
                if ($previous !== null) {
                    $laps["$car:$mark->id"] = ['at' => $mark->at, 'took' => $mark->at - $previous->at];
                }
                $previous = $mark;
            }
            $total += array_sum(array_column($laps, 'took'));
        }
        return $total;
    }

    /**
     * A fast answer must still be the right one. Unreviewed, a handful of
     * cars are a lap off (see FullRaceTest), so the total is compared with
     * a small tolerance.
     */
    private function assertRoughlyTheTruth(SyntheticRace $race, int $officialLaps): void
    {
        $trueLaps = array_sum($race->truthLapsByCar);
        $this->assertEqualsWithDelta($trueLaps, $officialLaps, $trueLaps * 0.005, 'And the answer is still right (within half a percent before review).');
    }
}
