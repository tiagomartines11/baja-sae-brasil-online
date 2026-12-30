<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\FilaEndpoint;
use Baja\Api\Resultados\FilasEndpoint;
use Baja\Fila\Status;

/**
 * What everybody may read without logging in: api/resultados/fila.php, one
 * queue, which every phone and the big screen ask for every few seconds, and
 * api/resultados/filas.php, the list.
 *
 * The answers may be kept by Cloudflare and given to anybody, so nothing in
 * them may depend on who asks, and no person's name may be there.
 */
final class PublicApiTest extends FilaDbTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['SITE_PROGRAMA']);
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} status, cache header, text */
    private static function get(string $endpoint, string $query, string $site = 'BAJA'): array
    {
        $_SERVER['SITE_PROGRAMA'] = $site;
        return Endpoint::respond($endpoint::PARAMS, $query, '', [$endpoint, 'handle'], static fn(\Throwable $e) => throw $e);
    }

    /**
     * SITUATION: cars 10, 20 and 30 have numbers 1, 2 and 3. Ana calls the
     * first to the door.
     * EXPECTED: number 1 was called and is awaited; 2 and 3 are in line. Ana's
     * name, and who took each number, are nowhere in the answer. It may be
     * kept for two seconds.
     */
    public function testAQueueSaysNumbersCarsAndTeamsOnly(): void
    {
        foreach ([10, 20, 30] as $car) {
            $this->take($car);
        }
        $this->set(1, Status::AT_DOOR);

        [$status, $cache, $json] = self::get(FilaEndpoint::class, 'evt=96BR&id=1');
        $this->assertSame([200, 'Cache-Control: public, max-age=2, s-maxage=2'], [$status, $cache]);
        $queue = json_decode($json, true);
        $this->assertSame(['number' => 1, 'car' => 10, 'team' => 'Equipe 10'], array_intersect_key($queue['called'], ['number' => 0, 'car' => 0, 'team' => 0]));
        $this->assertSame([1], array_column($queue['at_door'], 'number'));
        $this->assertSame([
            ['number' => 2, 'car' => 20, 'team' => 'Equipe 20'],
            ['number' => 3, 'car' => 30, 'team' => 'Equipe 30'],
        ], $queue['waiting']);
        $this->assertStringNotContainsString('zzrbac_', $json, 'the name of a manager');
        $this->assertStringNotContainsString('equipe10', $json, 'the name of the account that took the number');
    }

    /**
     * SITUATION: 8,000 numbers were already called and attended.
     * EXPECTED: the answer is as quick as with three, and right.
     */
    public function testAQueueWithManyNumbersIsAsQuick(): void
    {
        $called = 1_790_000_000_000;
        foreach (array_chunk(range(1, 8000), 1000) as $numbers) {
            $this->con->exec('INSERT INTO senha (evento_id, fila_id, senha, equipe_id, status, ts_requisicao, ts_status, chamada_em) VALUES '
                . implode(',', array_map(static fn(int $n): string => "('96BR', 1, $n, " . ($n % 60 + 1) . ", 1, 1, 1, $called + $n)", $numbers)));
        }
        $this->take(10);
        $start = microtime(true);
        $queue = json_decode(self::get(FilaEndpoint::class, 'evt=96BR&id=1')[2], true);
        $this->assertLessThan(1, microtime(true) - $start);
        $this->assertSame([8000, [8001]], [$queue['called']['number'], array_column($queue['waiting'], 'number')]);
        $plan = $this->rows("EXPLAIN SELECT MAX(chamada_em) FROM senha WHERE evento_id = '96BR' AND fila_id = 1");
        $this->assertSame('Select tables optimized away', $plan[0]['Extra'], 'the index gives the last call without reading the numbers');
    }

    /** A queue, an event, or an address that does not exist is an error, and nobody keeps an error. */
    public function testWhatDoesNotExist(): void
    {
        foreach ([[FilaEndpoint::class, 'evt=96BR&id=9', 404], [FilaEndpoint::class, 'evt=97ZZ&id=1', 404], [FilasEndpoint::class, 'evt=97ZZ', 404],
            [FilaEndpoint::class, 'evt=96BR', 400], [FilaEndpoint::class, 'evt=96BR&id=abc', 400], [FilaEndpoint::class, 'evt=96BR&id=1&t=5', 400]] as [$endpoint, $query, $expected]) {
            [$status, $cache] = self::get($endpoint, $query);
            $this->assertSame([$expected, 'Cache-Control: no-store'], [$status, $cache], $query);
        }
    }

    /** At the address of another program (Fórmula's), this event's queues do not exist. */
    public function testAnotherProgramsSiteDoesNotShowThem(): void
    {
        $this->assertSame(200, self::get(FilaEndpoint::class, 'evt=96BR&id=1')[0]);
        $this->assertSame(404, self::get(FilaEndpoint::class, 'evt=96BR&id=1', 'FORMULA')[0]);
        $this->assertSame(404, self::get(FilasEndpoint::class, 'evt=96BR', 'FORMULA')[0]);
        $this->assertStringNotContainsString('96BR', self::get(FilasEndpoint::class, '', 'FORMULA')[2]);
    }

    /**
     * SITUATION: queue 1 of 96BR is open, queue 2 is closed with no opening time.
     * EXPECTED: the front list has queue 1 only; the event's own list has both.
     */
    public function testTheListShowsWhatIsOpen(): void
    {
        $this->con->exec("UPDATE fila SET status = 0 WHERE evento_id = '96BR' AND fila_id = 2");
        $of96BR = static fn(string $query): array => array_column(array_filter(
            json_decode(self::get(FilasEndpoint::class, $query)[2], true)['queues'],
            static fn(array $queue): bool => $queue['event']['id'] === '96BR'
        ), 'id');
        $this->assertSame([1], $of96BR(''));
        $this->assertSame([1, 2], $of96BR('evt=96BR'));
    }

    /**
     * SITUATION: queue 1 of 96BR has cars 10, 20 and 30. Ana calls the first to
     * the door and says the second went in.
     * EXPECTED: the event's list says one car in line and one at the door. Who
     * already went in is not counted, and queue 2 has nobody.
     */
    public function testAnEventsListCountsWhoIsStillInAQueue(): void
    {
        foreach ([10, 20, 30] as $car) {
            $this->take($car);
        }
        $this->set(1, Status::AT_DOOR);
        $this->set(2, Status::ATTENDED);
        $queues = json_decode(self::get(FilasEndpoint::class, 'evt=96BR')[2], true)['queues'];
        $this->assertSame(
            [1 => [1, 1], 2 => [0, 0]],
            array_map(static fn(array $queue): array => [$queue['waiting_count'], $queue['at_door_count']], array_column($queues, null, 'id'))
        );
    }
}
