<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\RaceScenario;

/**
 * Where each official pass went, counter by counter (CounterAccounts): the
 * numbers behind "52 + 2 perdidas + 1 fora do período = 55" on the screen.
 *
 * A stretch is [first number, last number, time of the first, time of the
 * last]; number 0 is the pass zero.
 */
final class CounterAccountsTest extends EngineTestCase
{
    /** @return array{0: int, 1: int, 2: int, 3: int} */
    private static function stretch(int $from, int $to, string $fromAt, string $toAt): array
    {
        return [$from, $to, RaceScenario::ms($fromAt), RaceScenario::ms($toAt)];
    }

    /**
     * SITUATION: car 7 crosses at 00:20 (pass zero), 03:00, 06:00 and 09:00.
     * Counter 2 misses 03:00 and 06:00.
     *
     * EXPECTED: counters 1 and 3 saw all four. Counter 2 saw two and missed
     * laps 1 and 2, one after the other, so they are one stretch.
     */
    public function testAMissIsListedWithItsLapAndTime(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->pass(7, '00:20');
        $race->pass(7, '03:00', [1, 3]);
        $race->pass(7, '06:00', [1, 3]);
        $race->pass(7, '09:00');

        $accounts = $race->run('10:00')->cars[7]->contaPorFonte;

        $this->assertSame(['vistas' => 4], $accounts[1]);
        $this->assertSame(['vistas' => 4], $accounts[3]);
        $this->assertSame(['vistas' => 2, 'perdidas' => [self::stretch(1, 2, '03:00', '06:00')]], $accounts[2]);
    }

    /**
     * SITUATION: counter 3 is switched off at 05:00, and an exclusion covers
     * counter 2 from 02:00 to 04:00.
     *
     * EXPECTED: what they have nothing for in those periods is "fora do
     * período", never a miss.
     */
    public function testAPassWhileTheCounterWasNotCountingIsNotAMiss(): void
    {
        $race = RaceScenario::withCounters(4);
        $race->start('00:00');
        $race->pass(7, '00:20');
        $race->pass(7, '03:00', [1, 3, 4]);
        $race->pass(7, '06:00', [1, 2, 4]);
        $race->excludeSource(2, '02:00', '04:00');
        $race->deactivateSource(3, '05:00');

        $accounts = $race->run('07:00')->cars[7]->contaPorFonte;

        $this->assertSame(['vistas' => 2, 'fora_do_periodo' => [self::stretch(1, 1, '03:00', '03:00')]], $accounts[2]);
        $this->assertSame(['vistas' => 2, 'fora_do_periodo' => [self::stretch(2, 2, '06:00', '06:00')]], $accounts[3]);
    }

    /**
     * SITUATION: counter 3's phone last uploaded at 02:00.
     *
     * EXPECTED: the pass at 03:00 is "aguardando": it may still arrive. Once
     * the phone uploads, with nothing for it, it is a miss.
     */
    public function testAPassThePhoneHasNotUploadedYetIsWaiting(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->pass(7, '00:20');
        $race->pass(7, '03:00', [1, 2]);
        $race->syncedThrough(3, '02:00');

        $expected = [self::stretch(1, 1, '03:00', '03:00')];
        $this->assertSame(['vistas' => 1, 'aguardando' => $expected], $race->run('03:10')->cars[7]->contaPorFonte[3]);

        $race->syncedThrough(3, '03:30');
        $this->assertSame(['vistas' => 1, 'perdidas' => $expected], $race->run('04:00')->cars[7]->contaPorFonte[3]);
    }

    /**
     * SITUATION: nobody recorded car 7 at 03:00 and a reviewer, with the
     * video, adds the pass.
     *
     * EXPECTED: it is "só do revisor" for every counter, a miss of none, and
     * the car lists it as a pass no counter saw. A pass a reviewer added
     * that one counter does have is not in that list.
     */
    public function testAPassOnlyAReviewerHasIsNobodysMiss(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->pass(7, '00:20');
        $race->addPass(7, '03:00');
        $race->entry(1, 7, '06:00');
        $race->addPass(7, '06:00');

        $car = $race->run('07:00')->cars[7];

        $onlyTheReviewer = [self::stretch(1, 1, '03:00', '03:00')];
        $this->assertSame(['vistas' => 2, 'so_revisor' => $onlyTheReviewer], $car->contaPorFonte[1]);
        $this->assertSame($onlyTheReviewer, $car->contaPorFonte[2]['so_revisor']);
        $this->assertSame([self::stretch(2, 2, '06:00', '06:00')], $car->contaPorFonte[2]['perdidas']);
        $this->assertSame([['numero_volta' => 1, 'ts_ms' => RaceScenario::ms('03:00')]], $car->passagensSemContador);
    }

    /**
     * SITUATION: car 41 passes at 03:00 and counter 2 types 14 instead. Then
     * a reviewer moves the entry to 41.
     *
     * EXPECTED: until it is moved, counter 2 missed 41 and has one "não
     * oficial" entry for 14. Moved, it saw 41, and 14 has nothing.
     */
    public function testAWrongNumberIsNotOfficialThereAndAMissHereUntilItIsMoved(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->firstCrossing([14, 41]);
        $race->pass(41, '03:00', [1, 3]);
        $typo = $race->entry(2, 14, '03:00');

        $before = $race->run('04:00');
        $this->assertSame([self::stretch(1, 1, '03:00', '03:00')], $before->cars[41]->contaPorFonte[2]['perdidas']);
        $this->assertSame(['vistas' => 1, 'nao_oficiais' => [RaceScenario::ms('03:00')]], $before->cars[14]->contaPorFonte[2]);

        $race->reassign($typo, 41);
        $after = $race->run('04:00');
        $this->assertSame(['vistas' => 2], $after->cars[41]->contaPorFonte[2]);
        $this->assertSame(['vistas' => 1], $after->cars[14]->contaPorFonte[2]);
    }

    /**
     * SITUATION: counter 3 types car 7 six seconds after the other two.
     *
     * EXPECTED: seen. That is the whole point of a late entry.
     */
    public function testALateThirdEntryIsSeen(): void
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->pass(7, '00:20');
        $race->pass(7, '03:00', [1, 2]);
        $race->entry(3, 7, '03:06');

        $this->assertSame(['vistas' => 2], $race->run('04:00')->cars[7]->contaPorFonte[3]);
    }
}
