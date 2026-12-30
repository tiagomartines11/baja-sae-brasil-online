<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Contagem\Engine\Data\Decision;
use Baja\Contagem\Review\StateSnapshot;
use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\RaceSnapshot;
use Baja\Contagem\Service\RedisClient;
use Baja\Contagem\Service\SnapshotStore;
use Baja\Evento\EventLocked;

/**
 * A new version never changes a past result.
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * While a race is on, every whole-race recalculation compares the published
 * scores (VOLTAS, LAST, BEST) with what it counted and corrects them (see
 * SlowPathChecksTest). Once the event is over ("finalizado") its results are
 * official: the trophies were handed out. But a recalculation can still
 * happen there, only because somebody opened the review page: after a new
 * version was installed, or after Redis was restarted and forgot that
 * nothing had changed.
 *
 * So in an ended event a recalculation writes nothing to the scores. It
 * shows what differs. Nor does anything a person does: a decision is refused
 * (BAJAAPP-160, Baja\Evento\EventLock).
 */
final class EndedEventScoresTest extends DbTestCase
{
    /** The best lap somebody published for car A: not the one the count finds. */
    private const PUBLISHED_BEST = 99;

    /** Car A did two laps, of 170 s and 180 s; car B one of 200 s. A's published BEST was then set by hand. */
    protected function setUp(): void
    {
        parent::setUp();
        Clock::freezeAt($this->at(600));
        $this->startRace($this->at(0));
        foreach ([60, 230, 410] as $second) {
            $this->recordCountedPass(self::CAR_A, $this->at($second));
        }
        foreach ([70, 270] as $second) {
            $this->recordCountedPass(self::CAR_B, $this->at($second));
        }
        $this->recompute();
        $this->assertEquals(170, $this->publishedData(self::CAR_A)['BEST']);
        $this->setManualField(self::CAR_A, 'BEST', self::PUBLISHED_BEST);
    }

    private function endTheEvent(): void
    {
        $this->executeSql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [self::EVENTO_ID]);
    }

    /** Leaves the snapshot as an older version of the code would have: without its format number. */
    private function storeAnOldSnapshot(): void
    {
        $this->newRequest();
        $store = new SnapshotStore($this->prova);
        $current = $store->get();
        $old = $current->dados;
        unset($old['formato'], $old['publicaveis']);
        $store->put(new RaceSnapshot('made-by-old-code', $current->geradoEmMs, $current->mudancas, $old), 5000);
    }

    /** Redis comes back empty: the change count is gone, the copy of the snapshot on disk is not. */
    private function restartRedis(): void
    {
        $redis = RedisClient::get();
        $this->assertNotNull($redis);
        $keys = $redis->keys('contagem:' . self::EVENTO_ID . ':*');
        $this->assertNotEmpty($keys);
        $redis->del($keys);
    }

    /** @return array<string, mixed> what the review page gets when somebody opens it at this second */
    private function openTheReviewPage(int $second): array
    {
        Clock::freezeAt($this->at($second));
        $this->newRequest();
        $snapshot = $this->service->snapshot();
        $this->assertSame($this->at($second), $snapshot->geradoEmMs, 'Opening the page recalculated the race.');
        return StateSnapshot::live($this->service, $snapshot, null);
    }

    /** @return array<int, array<string, mixed>|null> every car's published values and points */
    private function allScores(): array
    {
        $scores = [];
        foreach ([self::CAR_A, self::CAR_B, self::CAR_C] as $car) {
            $scores[$car] = ['dados' => $this->publishedData($car), 'pontos' => $this->publishedPoints($car)];
        }
        return $scores;
    }

    /** @return array<string, array{0: string}> what makes the page recalculate: the name of a method above */
    public static function reasonsToRecalculate(): array
    {
        return ['a snapshot of an older version' => ['storeAnOldSnapshot'], 'a Redis restart' => ['restartRedis']];
    }

    /**
     * SITUATION: the event has ended. Car A's published BEST is 99 s and the
     * count says 170. Somebody opens the review page, and that recalculates
     * the race.
     *
     * EXPECTED: every score stays exactly as it was. The page is told the
     * difference, and is told again on the next poll: it does not expire.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reasonsToRecalculate')]
    public function testInAnEndedEventARecalculationKeepsEveryScoreAndShowsTheDifference(string $reason): void
    {
        $this->endTheEvent();
        $before = $this->allScores();
        $this->$reason();

        $state = $this->openTheReviewPage(700);

        $this->assertSame($before, $this->allScores());
        $difference = [['carro' => self::CAR_A, 'campo' => 'BEST', 'publicado' => self::PUBLISHED_BEST, 'calculado' => 170]];
        $this->assertSame($difference, $state['diferencas_nao_corrigidas']);
        $this->assertSame([], $state['correcoes_da_reconciliacao'], 'Nothing was corrected.');

        $this->newRequest();
        $poll = StateSnapshot::unchanged($this->service, $this->service->storedSnapshot(), null);
        $this->assertSame($difference, $poll['diferencas_nao_corrigidas']);
        $this->assertSame($before, $this->allScores());
    }

    /**
     * SITUATION: the same, and the event is still on.
     *
     * EXPECTED: as always: the recalculation publishes the count's best lap,
     * and there is nothing left to show.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reasonsToRecalculate')]
    public function testInAnEventThatIsOnItIsCorrectedAsAlways(string $reason): void
    {
        $this->$reason();

        $state = $this->openTheReviewPage(700);

        $this->assertEquals(170, $this->publishedData(self::CAR_A)['BEST']);
        $this->assertSame([], $state['diferencas_nao_corrigidas']);
    }

    /**
     * SITUATION: the event has ended, and VOLTAS and LAST of car A were
     * changed too. The race also moved on while a recalculation computed (a
     * phone uploaded late), the case in which only BEST is published.
     *
     * EXPECTED: neither path writes. All three fields are listed.
     */
    public function testNoFieldIsWrittenWhicheverWayTheRecalculationEnds(): void
    {
        $this->setManualField(self::CAR_A, 'VOLTAS', 5);
        $this->setManualField(self::CAR_A, 'LAST', 1);
        $this->endTheEvent();
        $before = $this->allScores();

        $this->newRequest();
        $result = $this->service->compute();
        $this->service->settleFullRun($result, null);
        $this->assertSame($before, $this->allScores());

        $this->storeAnOldSnapshot();
        $state = $this->openTheReviewPage(700);
        $this->assertSame($before, $this->allScores());
        $this->assertSame(['VOLTAS', 'LAST', 'BEST'], array_column($state['diferencas_nao_corrigidas'], 'campo'));
    }

    /**
     * SITUATION: the event has ended and a reviewer cancels an entry of car
     * B on purpose. Then somebody reopens the event and the reviewer does it
     * again.
     *
     * EXPECTED: refused, with no decision stored and no score changed. In the
     * reopened event it publishes as during the race, EVERY car: car B loses
     * its lap and car A's BEST becomes the count's too.
     */
    public function testADecisionInAnEndedEventIsRefusedUntilItIsReopened(): void
    {
        $entry = (int) $this->fetchValue(
            'SELECT MIN(p.passagem_id) FROM contagem_passagem p JOIN contagem_fonte f USING (fonte_id)
              WHERE f.evento_id = ? AND p.equipe_numero = ? AND p.ts_ms = ?',
            [self::EVENTO_ID, self::CAR_B, $this->at(270)]
        );
        $decide = function () use ($entry): void {
            $this->newRequest();
            $this->service->withLock(function () use ($entry): void {
                $this->service->storeDecision(Decision::anular(0, $entry), self::USER_PREFIX . 'revisor', null);
                $this->service->recomputeAndPublish();
            });
        };
        $this->endTheEvent();
        $before = $this->allScores();

        $refusal = null;
        try {
            $decide();
        } catch (\Throwable $error) {
            $refusal = EventLocked::in($error);
        }

        $this->assertNotNull($refusal);
        $this->assertSame($before, $this->allScores());
        $this->assertSame(0, $this->countRows('contagem_decisao', 'evento_id = ?', [self::EVENTO_ID]));

        $this->executeSql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?', [self::EVENTO_ID]);
        $decide();
        $this->assertEquals(0, $this->publishedData(self::CAR_B)['VOLTAS']);
        $this->assertEquals(170, $this->publishedData(self::CAR_A)['BEST']);
        $this->newRequest();
        $this->assertSame([], $this->service->differencesLeftAlone($this->service->storedSnapshot()));
    }
}
