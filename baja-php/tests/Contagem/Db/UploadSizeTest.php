<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use Baja\Contagem\Service\Clock;
use Baja\Contagem\Sync\SyncHandler;
use Baja\Contagem\Sync\UploadFields;

/**
 * How big an upload may be, and what is looked at before it is read.
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * A phone that lost its signal keeps every record, and sends them when it is
 * back. Nothing typed may be lost to a limit, so the limit has to be above
 * the biggest request there can be. That is worked out here, not guessed:
 *
 *   - THE PHONE sends at most 200 records of each of the four kinds in one
 *     request (DEFAULT_MAX_BATCH in default/js/contagem/sync-queue.js) and
 *     the rest in the next ones. So hours offline mean more requests, not a
 *     bigger one.
 *   - ANOTHER SYSTEM (a camera, a timing sensor) may send up to 500 of each
 *     (UploadFields::MAX_ITEMS_PER_REQUEST): what comes after is not looked
 *     at.
 */
final class UploadSizeTest extends DbTestCase
{
    /** DEFAULT_MAX_BATCH in default/js/contagem/sync-queue.js; the first test checks that it still is. */
    private const PHONE_BATCH = 200;

    protected function setUp(): void
    {
        parent::setUp();
        Clock::freezeAt($this->at(6 * 3600));
        $this->startRace($this->at(0));
    }

    /** So many records of each kind, every field at its longest. */
    private function biggestRequest(int $ofEach): array
    {
        $time = UploadFields::TIME_LIMIT_MS - 1;
        $of = fn(callable $record): array => array_map($record, range(1, $ofEach));
        $uuid = fn(int $kind, int $n): string => sprintf('%08x-0000-4000-8000-%012x', $kind, $n);
        return [
            'entries' => $of(fn(int $n) => [
                'uuid' => $uuid(1, $n), 'car' => UploadFields::INT_MAX, 'mode' => 'teclado', 'typing_ms' => UploadFields::INT_MAX,
                'ts_ms' => $time, 'time_quality' => 'desconhecido', 'ts_device_ms' => $time,
                'anchor' => ['server_ms' => $time, 'rtt_ms' => $time, 'age_ms' => $time],
                'imagem' => str_repeat('a', 64), 'confianca' => 0.123,
            ]),
            'voids' => $of(fn(int $n) => ['uuid' => $uuid(2, $n)]),
            'fixes' => $of(fn(int $n) => ['uuid' => $uuid(3, $n), 'car' => UploadFields::INT_MAX]),
            'pit_events' => $of(fn(int $n) => [
                'uuid' => $uuid(4, $n), 'car' => UploadFields::INT_MAX, 'tipo' => 'abastecimento_entrada', 'mode' => 'teclado',
                'ts_ms' => $time, 'time_quality' => 'desconhecido', 'ts_device_ms' => $time,
                'anchor' => ['server_ms' => $time, 'rtt_ms' => $time, 'age_ms' => $time],
            ]),
            'now_ms' => $time,
            'queue_empty' => false,
        ];
    }

    public function testTheBiggestRequestsAreBelowTheLimit(): void
    {
        $queue = (string) file_get_contents(dirname(__DIR__, 3) . '/default/js/contagem/sync-queue.js');
        $this->assertStringContainsString('const DEFAULT_MAX_BATCH = ' . self::PHONE_BATCH . ';', $queue);

        $phone = strlen((string) json_encode($this->biggestRequest(self::PHONE_BATCH)));
        $system = strlen((string) json_encode($this->biggestRequest(UploadFields::MAX_ITEMS_PER_REQUEST)));

        $this->assertLessThan(SyncHandler::MOST_BYTES / 3, $phone, 'a phone, with room to spare');
        $this->assertLessThan(SyncHandler::MOST_BYTES, $system, 'another system');
        // nginx refuses a body over 1 MB before PHP hears of it.
        $this->assertLessThan(1024 * 1024, SyncHandler::MOST_BYTES);
    }

    /**
     * SITUATION: a counter typed a car every ten seconds for the five hours
     * the phone was offline: 1800 entries. Back in the signal, the phone
     * sends them 200 at a time.
     * EXPECTED: every one is stored.
     */
    public function testAPhoneBackAfterHoursOfflineDeliversEverything(): void
    {
        $token = $this->issueToken($this->fontes[0]);
        $entries = [];
        for ($n = 0; $n < 1800; $n++) {
            $entries[] = $this->entryPayload(self::newUuid(), [self::CAR_A, self::CAR_B, self::CAR_C][$n % 3], $this->at(60 + $n * 10));
        }
        $sent = 0;
        foreach (array_chunk($entries, self::PHONE_BATCH) as $batch) {
            $answer = $this->upload($token, $batch);
            $this->assertSame(200, $answer['status']);
            $sent += count($answer['body']['stored_uuids']);
        }
        $this->assertSame(1800, $sent);
        $this->assertSame(1800, $this->countRows('contagem_passagem', 'fonte_id = ?', [$this->fontes[0]->getFonteId()]));
    }

    /** One character over the limit: refused as too big, and nothing is stored. At the limit: read. */
    public function testABiggerUploadIsNotRead(): void
    {
        $token = $this->issueToken($this->fontes[0]);
        $body = (string) json_encode(['entries' => [$this->entryPayload(self::newUuid(), self::CAR_A, $this->at(60))]]);
        $atTheLimit = str_pad($body, SyncHandler::MOST_BYTES);

        $answer = SyncHandler::handle('Bearer ' . $token, $atTheLimit . ' ');
        $this->assertSame([413, ['erro' => 'grande_demais']], [$answer['status'], $answer['body']]);
        $this->assertSame(0, $this->countRows('contagem_passagem', 'fonte_id = ?', [$this->fontes[0]->getFonteId()]));

        $this->assertSame(200, SyncHandler::handle('Bearer ' . $token, $atTheLimit)['status']);
    }

    /** Who is sending comes first: without a token that is ours, the size and the JSON are not even looked at. */
    public function testTheTokenComesBeforeTheBody(): void
    {
        $tooBig = str_repeat(' ', SyncHandler::MOST_BYTES + 1);
        foreach ([$tooBig, 'not JSON', ''] as $body) {
            $this->assertSame([401, 'token_invalido'], $this->refusal('Bearer an-invented-token', $body));
            $this->assertSame([401, 'token_ausente'], $this->refusal(null, $body));
            $this->assertSame([401, 'token_ausente'], $this->refusal('Bearer ', $body));
        }
        $this->assertSame([400, 'json_invalido'], $this->refusal('Bearer ' . $this->issueToken($this->fontes[0]), 'not JSON'));
    }

    /**
     * The goodbye of a page being closed has its token in the body, so it is
     * read before anything is known of who sent it. It carries no records:
     * the biggest is far below its own limit, and a bigger body with no token
     * in the header is not one.
     */
    public function testAGoodbyeIsSmall(): void
    {
        $token = $this->issueToken($this->fontes[0]);
        $goodbye = ['entries' => [], 'voids' => [], 'pit_events' => [], 'fixes' => [], 'now_ms' => UploadFields::TIME_LIMIT_MS - 1,
            'queue_empty' => true, 'encerrando' => true, 'token' => $token];
        $body = (string) json_encode($goodbye);
        $this->assertLessThan(SyncHandler::MOST_BYTES_OF_A_GOODBYE / 4, strlen($body));

        $this->assertSame([401, 'token_ausente'], $this->refusal(null, str_pad($body, SyncHandler::MOST_BYTES_OF_A_GOODBYE + 1)));
        $answer = SyncHandler::handle(null, $body);
        $this->assertSame(200, $answer['status']);
        $this->assertTrue($answer['body']['encerrado']);
    }

    /** @return array{int, string} */
    private function refusal(?string $authorization, string $body): array
    {
        $answer = SyncHandler::handle($authorization, $body);
        return [$answer['status'], $answer['body']['erro'] ?? ''];
    }
}
