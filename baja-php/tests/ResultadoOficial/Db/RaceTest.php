<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Api\Resultados\Endpoint;
use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Service\Clock;
use Baja\Contagem\Service\PublicFeed;
use Baja\Contagem\Service\RedisClient;
use Baja\Contagem\Service\SnapshotStore;
use Baja\ResultadoOficial\EventCheck;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultadoOficial\Loading\EventLoad;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\PublicCheck;
use Baja\ResultadoOficial\Reader;
use Baja\ResultadoOficial\SavedResult;
use Baja\ResultadoOficial\VersionKind;
use Baja\Tests\Contagem\Db\DbTestCase;
use Baja\Tests\Support\MadeUpRecord;

/** A lap-counted race, which is not in the database but in Redis: saved when it is over, on the made-up event 00NE. */
final class RaceTest extends DbTestCase
{
    private const KEY = 'corrida/' . self::PROVA_ID;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startRace($this->at(0));
        foreach ([30, 150, 270, 390] as $second) {
            $this->recordCountedPass(self::CAR_A, $this->at($second));
        }
        foreach ([40, 170, 300] as $second) {
            $this->recordCountedPass(self::CAR_B, $this->at($second));
        }
        $this->newRequest();
        $this->service->withLock(fn() => $this->service->recordOcorrencia(Ocorrencia::ENCERRAMENTO, $this->at(600), null, self::USER_PREFIX . 'controle'));
        $this->executeSql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [self::EVENTO_ID]);
        $this->newRequest();
    }

    protected function tearDown(): void
    {
        if (getenv('BAJA_TEST_DB') === '1') {
            $this->executeSql('DELETE FROM resultado_oficial WHERE evento_id = ?', [self::EVENTO_ID]);
        }
        parent::tearDown();
    }

    private function save(): Picture
    {
        return FrozenView::of(static function (): Picture {
            $picture = Picture::of(self::EVENTO_ID);
            OfficialResults::forApp()->add(self::EVENTO_ID, VersionKind::Finished, 'zz_test', 'calculado', $picture->items, Clock::nowMs());
            return $picture;
        });
    }

    public function testTheSavedRaceIsWhatBothAnswersShow(): void
    {
        $item = $this->save()->items[self::KEY];
        // An hour later: only the server's time moves.
        Clock::freezeAt($this->at(7200));
        foreach (['feed', 'feed_ritmo'] as $cache) {
            RedisClient::get()?->del('contagem:' . self::EVENTO_ID . ':' . self::PROVA_ID . ':' . $cache);
        }
        $now = Clock::nowMs();
        $race = Reader::race($item, $now);
        $this->assertSame([self::CAR_A, 3], [$race['cars'][0]['number'], $race['cars'][0]['laps']]);
        $this->assertSame('finished', $race['clock']['state']);
        $this->assertSame(Endpoint::encode(CorridaEndpoint::handle(['evt' => self::EVENTO_ID, 'p' => self::PROVA_ID], false)->body), Endpoint::encode($race + ['official' => null]));
        $this->assertSame(json_decode((string) PublicFeed::jsonFor(self::EVENTO_ID, self::PROVA_ID), true), Reader::raceFeed($item, $now));
        $this->assertSame(json_decode((string) PublicFeed::paceHistoryJsonFor(self::EVENTO_ID, self::PROVA_ID), true), Reader::racePaceHistory($item, $now));
    }

    public function testThePublicStillReadsTheRaceWhenItsCountIsLost(): void
    {
        $this->save();
        $read = function (?bool $saved): array {
            foreach (['feed', 'feed_ritmo'] as $cache) {
                RedisClient::get()?->del('contagem:' . self::EVENTO_ID . ':' . self::PROVA_ID . ':' . $cache);
            }
            $answers = [CorridaEndpoint::handle(['evt' => self::EVENTO_ID, 'p' => self::PROVA_ID], $saved)->body];
            unset($answers[0]['official']);
            foreach ([false, true] as $paceHistory) {
                $answers[] = json_decode((string) SavedResult::raceFeedJson(self::EVENTO_ID, strtolower(self::PROVA_ID), $paceHistory, $saved), true);
            }
            return $answers;
        };
        Clock::freezeAt($this->at(7200));
        $before = $read(true);
        $this->assertSame(Clock::nowMs(), $before[0]['clock']['server_time_ms']);
        $this->assertSame(json_encode($read(false)), json_encode($before));

        (new SnapshotStore($this->prova))->clear();
        $this->assertSame([], $read(false)[0]['cars']);
        $this->assertSame($before, $read(true));
        $check = new PublicCheck(self::EVENTO_ID);
        $check->run();
        $this->assertSame([null, [self::PROVA_ID], []], [$check->error, $check->lostRaces, $check->differences]);
    }

    public function testARaceIsCorrectedByALapAndNotByTheClock(): void
    {
        $official = static fn(): array => CorridaEndpoint::handle(['evt' => self::EVENTO_ID, 'p' => self::PROVA_ID], true)->body['official'];
        $end = fn(int $open): mixed => $this->executeSql('UPDATE evento SET finalizado = ? WHERE evento_id = ?', [1 - $open, self::EVENTO_ID]);
        $this->save();
        $end(1);
        Clock::freezeAt($this->at(7200));
        $this->recompute();
        $end(0);
        $this->save();
        $this->assertSame([2, null], [$official()['version'], $official()['corrected_at_ms']]);

        $end(1);
        $this->recordCountedPass(self::CAR_B, $this->at(420));
        $this->recompute();
        $end(0);
        Clock::freezeAt($this->at(9000));
        $this->save();
        $this->assertSame([3, $this->at(9000)], [$official()['version'], $official()['corrected_at_ms']]);
    }

    public function testACountThatIsLostIsToldAndIsNotADifference(): void
    {
        $this->save();
        $check = new EventCheck(self::EVENTO_ID);
        $check->run();
        $this->assertSame([null, []], [$check->error, $check->lostRaces]);
        $this->assertSame([], $check->stored);

        (new SnapshotStore($this->prova))->clear();
        $check = new EventCheck(self::EVENTO_ID);
        $check->run();
        $this->assertSame([self::PROVA_ID], $check->lostRaces);
        $this->assertSame([], $check->stored);
    }

    public function testAnotherLapIsADifference(): void
    {
        $this->save();
        $this->executeSql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?', [self::EVENTO_ID]);
        $this->recordCountedPass(self::CAR_B, $this->at(420));
        $this->recompute();
        $this->executeSql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [self::EVENTO_ID]);
        $check = new EventCheck(self::EVENTO_ID);
        $check->run();
        $this->assertContains('car ' . self::CAR_B . ', laps: 2 -> 3', array_column($check->stored, 'what'));
        $this->assertTrue($check->failed());
    }

    /** The record has the answer of corrida.php. What is saved is the feed, when it says the same. */
    public function testARaceIsLoadedFromTheAppWhenItIsTheRecords(): void
    {
        $record = MadeUpRecord::of([self::EVENTO_ID]);
        try {
            $load = static function () use ($record): EventLoad {
                $work = new EventLoad(self::EVENTO_ID, $record->folder, true, false);
                $work->run();
                return $work;
            };
            $file = 'api/' . self::EVENTO_ID . '.corrida.' . self::PROVA_ID . '.json';
            $answer = $record->read($file);
            $record->write($file, str_replace('"laps":3', '"laps":4', $answer));
            $this->assertSame('The app shows something else than the record.', $load()->held);
            $record->write($file, $answer);

            $snapshot = (new SnapshotStore($this->prova))->get();
            (new SnapshotStore($this->prova))->clear();
            $this->assertStringContainsString('is not in Redis now', (string) $load()->error);
            (new SnapshotStore($this->prova))->put($snapshot, 1000);

            $this->assertTrue($load()->isGood());
            $saved = OfficialResults::forApp()->latest(self::EVENTO_ID)->items[self::KEY];
            $this->assertSame(json_decode($answer, true)['cars'], Reader::race($saved, Clock::nowMs())['cars']);
        } finally {
            $record->remove();
        }
    }
}
