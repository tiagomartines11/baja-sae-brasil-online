<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Contagem\Review\TimelineWindow;
use Baja\Contagem\Service\Clock;

/**
 * What the review screen gets about each counter's sum, and about a third
 * entry typed a few seconds late.
 *
 * The rules are in the engine and tested there (CounterAccountsTest,
 * LateThirdEntryTest). Here: they reach the screen, through the database,
 * and the decisions about a late entry do what they should.
 *
 * Needs the dev database: run with BAJA_TEST_DB=1 (see DbTestCase).
 */
final class ReviewCounterAccountsTest extends ReviewDbTestCase
{
    /**
     * Car A at 1:00 and 2:40 with everybody; at 4:20 Contagem 1 and 2 type
     * it, and Contagem 3 six seconds later.
     *
     * @return array{0: int, 1: int, 2: int} the entries of 4:20, the late one last
     */
    private function lateThird(): array
    {
        $this->startRace(self::RACE_START_MS);
        $this->allCountersSee(self::CAR_A, 60);
        $this->allCountersSee(self::CAR_A, 160);
        $ids = [
            $this->addEntry($this->fontes[0], self::CAR_A, $this->at(260)),
            $this->addEntry($this->fontes[1], self::CAR_A, $this->at(260)),
            $this->addEntry($this->fontes[2], self::CAR_A, $this->at(266)),
        ];
        $this->syncAll($this->at(400));
        Clock::freezeAt($this->at(420));
        return $ids;
    }

    /** @return array<string, mixed> the chip of one entry on car A's timeline */
    private function chip(int $entryId): array
    {
        foreach (TimelineWindow::forCar($this->service, self::CAR_A)['raias'] as $lane) {
            foreach ($lane['entradas'] as $entry) {
                if ($entry['id'] === $entryId) {
                    return $entry;
                }
            }
        }
        $this->fail("entry $entryId is not on the timeline");
    }

    /**
     * EXPECTED: no flag; the counter saw all three passes; the chip says
     * "atrasado", in the pass of the other two, whose time is theirs.
     */
    public function testALateThirdEntryReachesTheScreenAsSeen(): void
    {
        [$first, $second, $late] = $this->lateThird();

        $state = $this->freshScreen();

        $this->assertSame([], $state['alertas_abertos']);
        $row = $this->carRow($state, self::CAR_A);
        $this->assertSame([2, 3], [$row['voltas'], $row['passagens']]);
        foreach ($this->fontes as $fonte) {
            $this->assertSame(['vistas' => 3], $row['conta_por_fonte'][$fonte->getFonteId()]);
        }
        $chip = $this->chip($late);
        $this->assertTrue($chip['atrasado']);
        $this->assertSame([$first, $second], $chip['grupo']['passagem_ids']);
        $this->assertSame([$late], $chip['grupo']['atrasados_ids']);
        $this->assertSame($this->at(260), $chip['grupo']['ts_ms']);
        $this->assertFalse($this->chip($first)['atrasado']);
    }

    /**
     * EXPECTED: the screen does not offer "Contar esta passagem" on it, and
     * a request that asks all the same is refused: it would be a second lap
     * for one crossing. Nothing is stored.
     */
    public function testALateEntryCannotBeConfirmedIntoALapOfItsOwn(): void
    {
        [, , $late] = $this->lateThird();
        $this->recompute();
        $before = $this->countDecisions();

        $confirm = $this->decideAboutEntry(['tipo' => 'confirmar', 'passagem_id' => $late], $late);
        $useTime = $this->decideAboutEntry(['tipo' => 'usar_tempo', 'passagem_id' => $late], $late);

        $this->assertSame(400, $confirm['status'], json_encode($confirm['body']));
        $this->assertStringContainsString('digitado com atraso', $confirm['body']['mensagem']);
        $this->assertSame(400, $useTime['status'], json_encode($useTime['body']));
        $this->assertSame($before, $this->countDecisions());
    }

    /**
     * EXPECTED: discarding the pass voids the three entries. The late one
     * left behind would ask about a pass that did not happen.
     */
    public function testDiscardingThePassDiscardsItsLateEntryToo(): void
    {
        [$first, $second, $late] = $this->lateThird();
        $this->recompute();

        $answer = $this->decide(['tipo' => 'descartar_passagem', 'passagem_id' => $first], [$first, $second], $this->currentSignatureOf([$first, $second]));

        $this->assertSame(200, $answer['status'], json_encode($answer['body']));
        $state = $this->freshScreen();
        $this->assertSame([], $state['alertas_abertos']);
        $this->assertSame(1, $this->carRow($state, self::CAR_A)['voltas']);
        $this->assertTrue($this->chip($late)['anulada']);
    }

    /**
     * SITUATION: Contagem 3 misses car A at 4:20, and a reviewer adds a pass
     * at 6:00 that nobody typed.
     *
     * EXPECTED: the miss and the added pass are in each counter's account
     * with their laps, and the row lists the pass no counter saw.
     */
    public function testAMissAndAnAddedPassReachTheScreenWithTheirLaps(): void
    {
        $this->startRace(self::RACE_START_MS);
        $this->allCountersSee(self::CAR_A, 60);
        $this->allCountersSee(self::CAR_A, 160);
        $this->addEntry($this->fontes[0], self::CAR_A, $this->at(260));
        $this->addEntry($this->fontes[1], self::CAR_A, $this->at(260));
        $this->syncAll($this->at(400));
        Clock::freezeAt($this->at(420));
        $this->recompute();
        $added = $this->decide(['tipo' => 'adicionar', 'equipe_numero' => self::CAR_A, 'ts_ms' => $this->at(360)]);
        $this->assertSame(200, $added['status'], json_encode($added['body']));

        $row = $this->carRow($this->freshScreen(), self::CAR_A);

        $onlyTheReviewer = [[3, 3, $this->at(360), $this->at(360)]];
        $this->assertSame(['vistas' => 3, 'so_revisor' => $onlyTheReviewer], $row['conta_por_fonte'][$this->fontes[0]->getFonteId()]);
        $third = $row['conta_por_fonte'][$this->fontes[2]->getFonteId()];
        $this->assertSame(2, $third['vistas']);
        $this->assertSame([[2, 2, $this->at(260), $this->at(260)]], $third['perdidas']);
        $this->assertSame($onlyTheReviewer, $third['so_revisor']);
        $this->assertSame([['numero_volta' => 3, 'ts_ms' => $this->at(360)]], $row['passagens_sem_contador']);
    }
}
