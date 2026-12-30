<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Contagem\Service\Clock;
use Propel\Runtime\Propel;

/**
 * A phone that calls after the event has ended (BAJAAPP-160).
 *
 * The results of an ended event are official, so the server stores nothing
 * of it: not a pass, not a pit stop, not even "this phone was seen now". It
 * says so in a way the phone understands, together with the time. The phone
 * keeps what it has and offers it again at every heartbeat
 * (tests/js/evento-terminado.test.js), so once the event is reopened the
 * same upload is stored and counted.
 */
final class EndedEventUploadsTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Clock::freezeAt($this->at(600));
        $this->startRace($this->at(0));
        $this->recordCountedPass(self::CAR_A, $this->at(60));
        $this->recompute();
    }

    private function setEnded(bool $ended): void
    {
        $this->executeSql('UPDATE evento SET finalizado = ? WHERE evento_id = ?', [(int) $ended, self::EVENTO_ID]);
    }

    /** @return array<string, string> every row of the event in the tables of the count and of the scores */
    private function everythingStored(): array
    {
        $bySource = 'fonte_id IN (SELECT fonte_id FROM contagem_fonte WHERE evento_id = :e)';
        $tables = [
            'contagem_fonte' => 'evento_id = :e', 'contagem_fonte_usuario' => $bySource, 'contagem_dispositivo' => $bySource,
            'contagem_passagem' => $bySource, 'contagem_total' => $bySource, 'contagem_ocorrencia' => 'evento_id = :e',
            'contagem_decisao' => 'evento_id = :e', 'contagem_volta' => 'evento_id = :e', 'input' => 'evento_id = :e',
            'prova' => 'evento_id = :e',
        ];
        $stored = [];
        foreach ($tables as $table => $where) {
            $statement = Propel::getWriteConnection('resultados')->prepare("SELECT * FROM $table WHERE $where ORDER BY 1, 2, 3");
            $statement->execute(['e' => self::EVENTO_ID]);
            $stored[$table] = (string) json_encode($statement->fetchAll(\PDO::FETCH_ASSOC), JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        return $stored;
    }

    /** @param array{status: int, body: array<string, mixed>} $answer */
    private function assertSaysTheEventHasEnded(array $answer): void
    {
        $this->assertSame(409, $answer['status']);
        $this->assertSame('evento_finalizado', $answer['body']['erro']);
        // The phone sets its clock by these, as by any other answer.
        foreach (['server_now_ms', 'server_received_ms', 'server_sent_ms'] as $time) {
            $this->assertSame(Clock::nowMs(), $answer['body'][$time], $time);
        }
        $this->assertArrayNotHasKey('stored_uuids', $answer['body']);
        $this->assertArrayNotHasKey('after', $answer, 'no recalculation is started');
    }

    /**
     * SITUATION: the event ended. A counter's phone sends a heartbeat, then a
     * pass and a void, then says goodbye; a pit-log phone sends a stop.
     *
     * EXPECTED: each is told the event has ended, and no row changes in any
     * table, "seen at" and "synced through" of the phones included.
     */
    public function testNothingAPhoneSendsIsStored(): void
    {
        $counter = $this->issueToken($this->fontes[0]);
        $pit = $this->issuePitLogToken();
        $this->setEnded(true);
        $before = $this->everythingStored();
        Clock::freezeAt($this->at(700));
        $pass = $this->entryPayload(self::newUuid(), self::CAR_A, $this->at(240));
        $stop = ['uuid' => self::newUuid(), 'car' => self::CAR_A, 'tipo' => 'box_entrada', 'ts_ms' => $this->at(300), 'time_quality' => 'exato', 'ts_device_ms' => $this->at(300)];

        $this->assertSaysTheEventHasEnded($this->upload($counter, [], ['queue_empty' => true]));
        $this->assertSaysTheEventHasEnded($this->upload($counter, [$pass], ['voids' => [['uuid' => self::newUuid()]]]));
        $this->assertSaysTheEventHasEnded($this->upload($counter, [], ['queue_empty' => true, 'encerrando' => true]));
        $this->assertSaysTheEventHasEnded($this->upload($pit, [], ['pit_events' => [$stop]]));

        $this->assertSame($before, $this->everythingStored());
    }

    /**
     * SITUATION: two counters' phones held car A's second pass when the event
     * ended. It is reopened, and both offer it again, one of them twice (its
     * first answer got lost).
     *
     * EXPECTED: stored once each and counted: car A has its lap.
     */
    public function testAfterReopeningTheSameUploadIsStoredOnceAndCounted(): void
    {
        $phones = [];
        foreach ([0, 1] as $source) {
            $phones[] = [$this->issueToken($this->fontes[$source]), $this->entryPayload(self::newUuid(), self::CAR_A, $this->at(240))];
        }
        $this->setEnded(true);
        foreach ($phones as [$token, $pass]) {
            $this->assertSaysTheEventHasEnded($this->upload($token, [$pass]));
        }

        $this->setEnded(false);
        foreach ([...$phones, $phones[0]] as [$token, $pass]) {
            $answer = $this->upload($token, [$pass]);
            $this->assertSame(200, $answer['status']);
            $this->assertSame([$pass['uuid']], $answer['body']['stored_uuids']);
        }

        foreach ($phones as [, $pass]) {
            $this->assertSame(1, $this->countRows('contagem_passagem', 'uuid_cliente = ?', [$pass['uuid']]));
        }
        $this->assertEquals(1, $this->publishedData(self::CAR_A)['VOLTAS']);
    }

    /**
     * SITUATION: a phone that was shut out calls in an ended event.
     *
     * EXPECTED: it is still told that its token is not valid, not that the
     * event ended: its records would not go by themselves.
     */
    public function testARevokedPhoneIsStillToldThatItIsShutOut(): void
    {
        $token = $this->issueToken($this->fontes[0]);
        $this->executeSql('UPDATE contagem_dispositivo SET revogado_em_ms = 1 WHERE token_hash = ?', [hash('sha256', $token)]);
        $this->setEnded(true);

        $answer = $this->upload($token);

        $this->assertSame([401, 'token_invalido'], [$answer['status'], $answer['body']['erro']]);
    }
}
