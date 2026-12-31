<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Contagem\Engine\Data\Ocorrencia;
use Baja\Contagem\Service\ChangeCounter;
use Baja\Contagem\Service\SnapshotStore;
use Baja\ResultadoOficial\Finishing\Check;
use Baja\ResultadoOficial\Finishing\Finishing;
use Baja\ResultadoOficial\Finishing\Outcome;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Reader;
use Baja\Tests\Contagem\Db\DbTestCase;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ending an event with a lap-counted race, on the made-up event 00NE: car 11
 * has 3 laps and car 22 has 2, in the count and in the scores.
 */
final class FinishingRaceTest extends DbTestCase
{
    protected function setUp(): void
    {
        // First of all, or DbTestCase connects with an account that may only read.
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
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
        $this->executeSql('UPDATE contagem_dispositivo d JOIN contagem_fonte f USING (fonte_id) SET d.fechado_em_ms = ? WHERE f.evento_id = ?', [$this->at(700), self::EVENTO_ID]);
        $this->newRequest();
    }

    protected function tearDown(): void
    {
        if (getenv('BAJA_TEST_DB') === '1') {
            foreach (['resultado_oficial', 'evento_arquivamento'] as $table) {
                $this->executeSql("DELETE FROM $table WHERE evento_id = ?", [self::EVENTO_ID]);
            }
        }
        parent::tearDown();
    }

    private function check(): Check
    {
        $this->newRequest();
        return (new Finishing())->check(self::EVENTO_ID);
    }

    private function finish(Check $read, bool $keep = false, string $reason = '', ?\Closure $beforeTaking = null): Outcome
    {
        $this->newRequest();
        return (new Finishing($beforeTaking))->finish(self::EVENTO_ID, 'zz_test', $read->fingerprint(), $keep, $reason);
    }

    /** @return array<int, int> car => laps, in the saved race */
    private function savedLaps(): array
    {
        return array_column(Reader::race(OfficialResults::forApp()->latest(self::EVENTO_ID)->items['corrida/' . self::PROVA_ID], 0)['cars'], 'laps', 'number');
    }

    public function testTheRaceIsPartOfTheResult(): void
    {
        $check = $this->check();
        $this->assertSame([[], [], 1], [$check->problems, $check->laps, $check->contents()['races']]);
        $this->assertSame(Outcome::DONE, $this->finish($check)->result);
        $this->assertSame([3, 2], [$this->savedLaps()[self::CAR_A], $this->savedLaps()[self::CAR_B]]);
    }

    /** The server's memory was emptied: nobody has to do anything about it. */
    public function testALostCountIsWorkedOutAgain(): void
    {
        $before = $this->check();
        (new SnapshotStore($this->prova))->clear();
        $check = $this->check();
        $this->assertSame([[], $before->fingerprint()], [$check->problems, $check->fingerprint()]);
        (new SnapshotStore($this->prova))->clear();
        $this->assertSame(Outcome::DONE, $this->finish($check)->result);
        $this->assertSame(3, $this->savedLaps()[self::CAR_A]);
    }

    /** Passes stored that nobody counted yet, as when a phone sent them and the count did not run. */
    public function testAPassThatWasNotCountedYetIsInTheResult(): void
    {
        $this->recordCountedPass(self::CAR_B, $this->at(420));
        (new SnapshotStore($this->prova))->clear();
        $check = $this->check();
        $this->assertSame([], $check->laps);
        $this->assertSame(Outcome::DONE, $this->finish($check)->result);
        $this->assertSame(3, $this->savedLaps()[self::CAR_B]);
        $this->assertSame(3, $this->publishedData(self::CAR_B)['VOLTAS']);
    }

    public function testAChangeOfTheRaceInTheMiddleMakesItStartAgain(): void
    {
        $times = 0;
        $outcome = $this->finish($this->check(), beforeTaking: function () use (&$times): void {
            if ($times++ === 0) {
                (new ChangeCounter(self::EVENTO_ID, self::PROVA_ID))->markChanged();
            }
        });
        $this->assertSame([Outcome::DONE, 2], [$outcome->result, $times], 'nothing that was read changed, so it starts again and ends');
    }

    /** @return array<string, array{bool}> */
    public static function choices(): array
    {
        return ['the scores stay' => [true], 'the count is used' => [false]];
    }

    #[DataProvider('choices')]
    public function testScoresThatAreNotTheCountAskWhichCounts(bool $keep): void
    {
        $this->setManualField(self::CAR_B, 'VOLTAS', 5);
        $check = $this->check();
        $this->assertTrue($check->needsAChoice());
        $this->assertSame([self::CAR_B], $check->laps[0]['cars']);
        $this->assertSame(['Carro 22: 2 voltas na contagem, 5 na nota.'], $check->laps[0]['lines']);
        $this->assertSame(Outcome::REFUSED, $this->finish($check)->result);

        if ($keep) {
            $this->assertSame(Outcome::DONE, $this->finish($check, true, 'O juiz viu 5')->result);
            $version = OfficialResults::forApp()->latest(self::EVENTO_ID);
            $this->assertSame('O juiz viu 5', $version->reason);
            $this->assertStringContainsString('Carro 22: 2 voltas na contagem, 5 na nota.', implode("\n", $version->warnings));
            $this->assertSame(5, $this->publishedData(self::CAR_B)['VOLTAS']);
            return;
        }
        $this->newRequest();
        $this->assertSame(Outcome::DONE, (new Finishing())->recalculate(self::EVENTO_ID, $check->points->provas, [self::PROVA_ID])->result);
        $this->assertSame(2, $this->publishedData(self::CAR_B)['VOLTAS']);
        $this->assertFalse($this->check()->needsAChoice());
    }

    /** Whose phone, and how long ago it was last heard from. */
    public function testAPhoneWithItsShiftOpenIsAWarning(): void
    {
        $token = $this->issueToken($this->fontes[2], self::USER_PREFIX . 'carla');
        $this->assertNotSame('', $token);
        $this->executeSql('UPDATE contagem_dispositivo SET visto_em_ms = ? WHERE usuario = ?', [$this->at(3600 - 2 * 3600), self::USER_PREFIX . 'carla']);
        $phones = array_values(array_filter($this->check()->warnings, static fn($warning): bool => $warning->code === 'counting_phones'));
        $this->assertCount(1, $phones);
        $this->assertStringStartsWith('1 celular da contagem de Enduro de teste ainda está com o turno aberto.', $phones[0]->text);
        $this->assertSame(["zzt_carla\nÚltimo sinal há 2 horas."], $phones[0]->details);
    }

    public function testACountThatIsBeingSavedIsWaitedFor(): void
    {
        $read = $this->check();
        $other = $this->holdLockFromAnotherRequest();
        $outcome = $this->finish($read);
        $this->assertSame(Outcome::BUSY, $outcome->result);
        $this->assertStringContainsString('A contagem de voltas de Enduro de teste ainda está gravando', $outcome->message);
        $other = null;
        $this->assertSame(Outcome::DONE, $this->finish($read)->result);
    }
}
