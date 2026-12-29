<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Api\Resultados\Endpoint;
use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\PublicFeed;
use Baja\Contagem\Service\RedisClient;

/**
 * A real race, as the public results API shows it (api/resultados/corrida.php).
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * corrida.php does not count anything. It asks the lap counting's public
 * feed (PublicFeed, the same answer resultados/contagem_feed.php gives) and
 * renames its fields into the API's English ones (docs/results-api.md). The
 * unit test tests/Unit/Api/Resultados/CorridaShapeTest checks the renaming
 * on a feed written by hand; this one checks it on a feed the lap counting
 * really produced: a race with passes, run through the engine.
 *
 * It is here, in the lap counting's database suite, because only this
 * suite builds a race (the made-up event 00NE; see DbTestCase). The dev
 * seed has none.
 */
final class PublicResultsApiRaceTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Clock::freezeAt($this->at(600));
        $this->startRace($this->at(0));
    }

    /** The feed keeps its answer for 2 s in Redis; a test wants this moment's. */
    private function forgetFeedCache(): void
    {
        RedisClient::get()?->del('contagem:' . self::EVENTO_ID . ':' . self::PROVA_ID . ':feed');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} [the API's answer, the feed it came from] */
    private function apiAndFeed(): array
    {
        $this->forgetFeedCache();
        $api = json_decode(Endpoint::encode(CorridaEndpoint::handle(['evt' => self::EVENTO_ID, 'p' => self::PROVA_ID])->body), true);
        $feed = json_decode((string)PublicFeed::jsonFor(self::EVENTO_ID, self::PROVA_ID), true);
        return [$api, $feed];
    }

    /**
     * SITUATION: ten minutes into a race. Car A has crossed the line four
     * times (three laps), car B three times (two laps), car C once (its
     * pass zero: no lap yet).
     *
     * EXPECTED: the API lists the cars in the feed's order, with the feed's
     * positions, laps and last passes; A leads. The clock says the race is
     * running, started at 0:00:00, and has run ten minutes.
     */
    public function testTheApiShowsTheRaceTheFeedShows(): void
    {
        foreach ([0, 1, 2, 3] as $crossing) {
            $this->recordCountedPass(self::CAR_A, $this->at(30 + $crossing * 120));
        }
        foreach ([0, 1, 2] as $crossing) {
            $this->recordCountedPass(self::CAR_B, $this->at(40 + $crossing * 130));
        }
        $this->recordCountedPass(self::CAR_C, $this->at(50));
        $this->recompute();

        [$api, $feed] = $this->apiAndFeed();

        $this->assertSame(array_column($feed['carros'], 'numero'), array_column($api['cars'], 'number'));
        $this->assertSame(array_column($feed['carros'], 'posicao'), array_column($api['cars'], 'position'));
        $this->assertSame(array_column($feed['carros'], 'voltas'), array_column($api['cars'], 'laps'));
        $this->assertSame(array_column($feed['carros'], 'ultima_passagem_ms'), array_column($api['cars'], 'last_pass_ms'));
        $this->assertSame(array_column($feed['carros'], 'melhor_volta_ms'), array_column($api['cars'], 'best_lap_ms'));

        $this->assertSame(self::CAR_A, $api['cars'][0]['number']);
        $this->assertSame([1, 3], [$api['cars'][0]['position'], $api['cars'][0]['laps']]);
        $this->assertSame($this->at(390), $api['cars'][0]['last_pass_ms']);

        $this->assertSame('running', $api['clock']['state']);
        $this->assertSame($this->at(0), $api['clock']['start_ms']);
        $this->assertSame(600000, $api['clock']['elapsed_ms']);
        $this->assertSame($this->at(600), $api['clock']['server_time_ms']);
        $this->assertSame($feed['calculado_em_ms'], $api['calculated_at_ms']);
    }

    /**
     * SITUATION: the same race, before anybody recalculated it.
     *
     * EXPECTED: no cars yet, the clock already running: the clock is worked
     * out when the feed is served, the laps only when the race is
     * recalculated.
     */
    public function testBeforeTheFirstRecalculationTheClockAlreadyRuns(): void
    {
        [$api] = $this->apiAndFeed();

        $this->assertSame('running', $api['clock']['state']);
        $this->assertSame(600000, $api['clock']['elapsed_ms']);
    }

    /** Race control ends the race, or with $cancels undoes an earlier event. */
    private function raceControl(string $tipo, int $tsMs, ?int $cancels = null): int
    {
        $this->newRequest();
        $this->service->withLock(fn() => $this->service->recordOcorrencia($tipo, $tsMs, null, self::USER_PREFIX . 'controle', $cancels));
        return (int) $this->fetchValue('SELECT MAX(ocorrencia_id) FROM contagem_ocorrencia WHERE evento_id = ? AND prova_id = ?', [self::EVENTO_ID, self::PROVA_ID]);
    }

    /** @return array<int, array{0: string, 1: ?int, 2: ?int}> car => [status, status_since_ms, expected_lap_ms], as the API says now */
    private function statusesInTheApi(): array
    {
        $statuses = [];
        foreach ($this->apiAndFeed()[0]['cars'] as $car) {
            $statuses[$car['number']] = [$car['status'], $car['status_since_ms'], $car['expected_lap_ms']];
        }
        return $statuses;
    }

    /**
     * SITUATION: a whole race, phase by phase. The three cars lap in 100 s.
     * Car C enters the pit lane at 0:08:40 and stays there. Race control
     * ends the race at 0:09:00; car A crosses the line at 0:10:10; car B
     * never does. At the end race control cancels the finish.
     *
     * WHAT WENT WRONG in a real race: at the finish every car became "out",
     * and the live stream, which hides those, showed no team at all.
     *
     * EXPECTED: "out" only before the start. After the finish A and B are
     * still "running" and C "in_pit"; A becomes "finished" when it crosses,
     * and no lap is expected of it any more. An hour later nobody has
     * become late. With the finish undone the API again says what it would
     * have said without it.
     */
    public function testTheStatusesThroughTheFinishAndItsUndoing(): void
    {
        foreach ([self::CAR_A, self::CAR_B, self::CAR_C] as $position => $car) {
            for ($crossing = 0; $crossing < 5; $crossing++) {
                $this->recordCountedPass($car, $this->at(100 + $position * 10 + $crossing * 100));
            }
        }
        $this->syncAll($this->at(20000));
        $this->newRequest();
        $this->service->withLock(fn() => $this->service->recordOcorrencia(Ocorrencia::BOX_ENTRADA, $this->at(520 + 10), self::CAR_C, self::USER_PREFIX . 'box'));

        Clock::freezeAt($this->at(-60));
        $this->recompute();
        $out = ['out', null, null];
        $this->assertEquals([self::CAR_A => $out, self::CAR_B => $out, self::CAR_C => $out], $this->statusesInTheApi(), 'Before the start.');

        Clock::freezeAt($this->at(540));
        $finish = $this->raceControl(Ocorrencia::ENCERRAMENTO, $this->at(540));
        $onTrack = ['running', null, 100000];
        $inPit = ['in_pit', $this->at(530), 100000];
        $this->assertEquals([self::CAR_A => $onTrack, self::CAR_B => $onTrack, self::CAR_C => $inPit], $this->statusesInTheApi(), 'At the finish.');
        $this->assertSame('finished', $this->apiAndFeed()[0]['clock']['state']);

        $this->recordCountedPass(self::CAR_A, $this->at(610));
        $this->recompute();
        Clock::freezeAt($this->at(4200));
        $finished = ['finished', $this->at(610), null];
        $this->assertEquals([self::CAR_A => $finished, self::CAR_B => $onTrack, self::CAR_C => $inPit], $this->statusesInTheApi(), 'An hour later.');

        Clock::freezeAt($this->at(700));
        $this->raceControl(Ocorrencia::CANCELAMENTO, $this->at(700), $finish);
        $undone = $this->statusesInTheApi();
        $this->assertSame('running', $this->apiAndFeed()[0]['clock']['state']);
        $this->assertSame('running', $undone[self::CAR_A][0]);
        // Last seen at 510 s and expected to take 100 s: late since 660 s.
        $this->assertSame(['late', $this->at(660)], array_slice($undone[self::CAR_B], 0, 2));
        $this->assertSame('in_pit', $undone[self::CAR_C][0]);
    }
}
