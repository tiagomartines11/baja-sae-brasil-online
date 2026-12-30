<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Contagem\Engine\Data\EngineInput;
use Baja\Contagem\Engine\Data\EngineResult;
use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Engine\Engine;
use Baja\Contagem\Service\LiveStatus;
use Baja\Contagem\Service\RaceContext;
use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\SyntheticRace;
use Baja\Tests\Contagem\Engine\Support\SyntheticRaceConfig;

/**
 * Track changes, mass slowdowns and long red flags in whole made-up races,
 * with all the counters' mistakes: what must hold in ANY race.
 */
final class TrackChangeSyntheticTest extends EngineTestCase
{
    /**
     * A race with an hour on the normal track, then another on a track where
     * everything takes $factor times as long. Every third race also has a
     * long red flag.
     */
    private function config(int $seed, float $factor, bool $isRecorded): SyntheticRaceConfig
    {
        $config = SyntheticRaceConfig::withSeed($seed)->withFinish();
        $config->cars = [8, 15, 25][$seed % 3];
        $config->trackChanges = [['atSeconds' => 3600, 'factor' => $factor]];
        $config->trackChangesAreRecorded = $isRecorded;
        $config->redFlags = $seed % 3 === 0 ? [['fromSeconds' => 1800, 'toSeconds' => 3300]] : [];
        return $config;
    }

    private function with(EngineInput $input, string $tipo, int $tsMs): EngineInput
    {
        $changed = clone $input;
        $changed->ocorrencias[] = new Ocorrencia(900000 + count($input->ocorrencias), $tipo, $tsMs);
        return $changed;
    }

    /** @return array<int, array<int, mixed>> everything about each lap except whether it may be a best lap */
    private function laps(EngineResult $result): array
    {
        return array_map(fn($lap): array => [$lap->carro, $lap->numeroVolta, $lap->tsMs, $lap->tempoVoltaMs, $lap->estado, $lap->interrompida], $result->laps);
    }

    /** @return array<int, ?int> */
    private function bestLaps(EngineResult $result): array
    {
        return array_map(fn($car): ?int => $car->melhorVoltaMs, $result->cars);
    }

    /**
     * SITUATION: thirty races, and in each a mark at the right moment, at a
     * wrong one, two marks, and an answer "não mudou".
     *
     * EXPECTED: not one lap differs from the race with none of them.
     */
    public function testNoMarkEverChangesALap(): void
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            $race = SyntheticRace::generate($this->config($seed, 1.0 + ($seed % 5) * 0.5, false));
            $input = $race->input();
            $laps = $this->laps(Engine::run($input));
            $right = $this->with($input, Ocorrencia::MUDANCA_PISTA, SyntheticRace::START_MS + 3600000);
            $variants = [
                'right' => $right,
                'wrong' => $this->with($input, Ocorrencia::MUDANCA_PISTA, SyntheticRace::START_MS + 900000),
                'two' => $this->with($right, Ocorrencia::MUDANCA_PISTA, SyntheticRace::START_MS + 4000000),
                'no' => $this->with($input, Ocorrencia::PISTA_NAO_MUDOU, SyntheticRace::START_MS + 3900000),
            ];
            foreach ($variants as $name => $variant) {
                $this->assertSame($laps, $this->laps(Engine::run($variant)), "Seed $seed, variant $name.");
            }
        }
    }

    /**
     * SITUATION: thirty races on a track that became 1.7 to 3 times slower,
     * with nobody telling the system, so the automatic hold comes in. Looked
     * at during the hold, and then with "não mudou" as the answer.
     *
     * EXPECTED: the question appears in every race. The best laps
     * are the same while cars are held, with the answer that ends the hold,
     * and at the end of the race. (Neither the hold nor the answer reaches
     * the pace model, which decides about best laps. This test is here to
     * keep it so.)
     */
    public function testTheAutomaticHoldAndItsNegativeAnswerNeverChangeABestLap(): void
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            $race = SyntheticRace::generate($this->config($seed, [1.8, 2.0, 2.5, 3.0][$seed % 4], false));
            $slowdowns = Engine::run($race->input())->timeline->massSlowdowns;
            $this->assertNotSame([], $slowdowns, "Seed $seed: the question never appeared.");

            $duringMs = $slowdowns[0]['de_ms'] + 60000;
            $input = $race->input($duringMs);
            $during = Engine::run($input);
            $answered = Engine::run($this->with($input, Ocorrencia::PISTA_NAO_MUDOU, $duringMs - 1000));
            $this->assertNotNull($during->timeline->openMassSlowdownAt($duringMs), "Seed $seed.");
            $this->assertNull($answered->timeline->openMassSlowdownAt($duringMs), "Seed $seed.");
            $this->assertSame($this->bestLaps($during), $this->bestLaps($answered), "Seed $seed.");

            $atTheEnd = Engine::run($race->input());
            $answeredAtTheEnd = Engine::run($this->with($race->input(), Ocorrencia::PISTA_NAO_MUDOU, $duringMs));
            $this->assertSame($this->bestLaps($atTheEnd), $this->bestLaps($answeredAtTheEnd), "Seed $seed, after the race.");
        }
    }

    /**
     * SITUATION: thirty races in which the track never changes, with
     * breakdowns, pit stops and every typing mistake; ten of them with a red
     * flag of 25 minutes.
     *
     * EXPECTED: the question never appears.
     */
    public function testANormalRaceNeverAsks(): void
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            $race = SyntheticRace::generate($this->config($seed, 1.0, false));
            $this->assertSame([], Engine::run($race->input())->timeline->massSlowdowns, "Seed $seed.");
        }
    }

    /**
     * SITUATION: races with a recorded change, and races with one nobody
     * recorded, looked at every three minutes from just before the change.
     * Each look stores what a snapshot stores, as JSON, and reads it back.
     *
     * EXPECTED: the live status worked out from the stored numbers is, for
     * every car, the status the engine gives at that moment.
     */
    public function testTheStoredSnapshotGivesTheSameStatusAsTheEngine(): void
    {
        $heldMoments = 0;
        foreach ([1, 2, 3, 4] as $seed) {
            $race = SyntheticRace::generate($this->config($seed, 2.0, $seed % 2 === 0));
            for ($minute = 57; $minute <= 123; $minute += 3) {
                $input = $race->input(SyntheticRace::START_MS + $minute * 60000);
                $result = Engine::run($input);
                $cars = [];
                foreach ($result->cars as $carro => $car) {
                    $cars[$carro] = [
                        'ultima_passagem_ms' => $car->ultimaPassagemMs,
                        'volta_esperada_ms' => $car->voltaEsperadaMs,
                        'voltas_esperadas_antes_ms' => $car->voltasEsperadasAntesMs,
                    ];
                }
                $stored = ['corrida' => RaceContext::describeTimeline($result->timeline), 'sinc_min_ms' => $input->nowMs, 'carros' => $cars];
                $readBack = json_decode((string) json_encode($stored), true);

                $expected = array_map(fn($car): array => ['status' => $car->status, 'status_desde_ms' => $car->statusDesdeMs], $result->cars);
                $live = LiveStatus::ofCars($readBack, $input->settings, $input->nowMs);
                ksort($expected);
                ksort($live);
                $this->assertSame($expected, $live, "Seed $seed, minute $minute.");

                $track = LiveStatus::ofRace($readBack, $input->nowMs)['pista'];
                $heldMoments += array_filter($track) === [] ? 0 : 1;
            }
        }
        $this->assertGreaterThan(5, $heldMoments, 'The looks should fall on some holds, or this proves nothing.');
    }

    /**
     * SITUATION: thirty races with a red flag of 20 to 70 minutes, looked at
     * just before the restart, right after it and a minute later.
     *
     * EXPECTED: the pace is known every time.
     */
    public function testAfterALongRedFlagThePaceIsStillKnown(): void
    {
        for ($seed = 1; $seed <= 30; $seed++) {
            $config = SyntheticRaceConfig::withSeed($seed);
            $config->cars = 15;
            $restartSeconds = 2700 + 60 * (20 + 50 * ($seed % 6) / 5);
            $config->redFlags = [['fromSeconds' => 2700, 'toSeconds' => (int) $restartSeconds]];
            $race = SyntheticRace::generate($config);
            foreach ([-60, 1, 60] as $afterRestart) {
                $result = Engine::run($race->input(SyntheticRace::START_MS + ((int) $restartSeconds + $afterRestart) * 1000));
                $this->assertNotNull($result->ritmo['volta_mediana_ms'], "Seed $seed, $afterRestart s after the restart.");
            }
        }
    }
}
