<?php
declare(strict_types=1);

namespace Baja\Tests\ResultsArchive\Db;

use Baja\Model\EventoQuery;
use Baja\ResultsArchive\Queue;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The event archive queue (BAJAAPP-67).
 *
 * BACKGROUND
 *
 * When an event is over, somebody ends it on the screen "Finalizar evento".
 * From then on its results are final, and they must be
 * frozen in the backups so that what was published can always be shown
 * later. Doing that takes minutes (every results page of the event is run
 * and the output encrypted and uploaded), far too long for a web request.
 *
 * So the screen only writes a note: one row in the table
 * evento_arquivamento saying "this event is waiting to be archived"
 * (estado = 'pendente'). Every night the backup job asks for those rows,
 * archives each event, and marks its row 'arquivado' with the folder the
 * archive went to. That job is baja-infra/scripts/backup-run.sh; it reaches
 * the table through scripts/results-archive.php, which calls the same
 * Baja\ResultsArchive\Queue methods these tests call.
 *
 * WHAT IS TESTED
 *
 * What Queue::finalizadoChanged() does. ResultadoOficial\Finishing calls it in
 * the transaction that ends the event, or opens it again: all of it is saved,
 * or nothing (ResultadoOficial\Db\FinishingTest).
 *
 *   - ending an event records exactly one pending archive;
 *   - an event that had already ended records nothing more;
 *   - opening it again before the night cancels the pending archive;
 *   - ending it once more records a new one (and keeps the old row);
 *   - the nightly job sees the pending one, and once it reports the
 *     archive done, the request is no longer pending (it was "consumed");
 *   - a failed attempt leaves the request pending, to be tried again;
 *   - a request whose event is no longer finished, or was deleted, is
 *     cancelled by the job instead of archived.
 *
 * All on a made-up event, 99AR, that the tests create and delete.
 *
 * HOW TO RUN
 *
 * These tests WRITE (the event and its queue rows), so like the other
 * database tests they only run when BAJA_TEST_DB=1, and are skipped
 * otherwise. Never set that against production. In the dev container,
 * from baja-infra/:
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite results-archive-db
 *
 * The table must exist: a fresh dev database has it (mysql/init/07), an
 * older one needs `./propel migration:migrate` (see docs/dev-workflow.md).
 * It connects as PHPBB_DB_USER, or as BAJA_TEST_DB_USER / BAJA_TEST_DB_PASS
 * when set (CI sets them, because its usual account may only read).
 */
final class QueueTest extends TestCase
{
    private const EVENT = '99AR';

    private static ?PDO $database = null;

    private static ?string $skipped = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('PHPBB_DB_HOST');
        if (getenv('BAJA_TEST_DB') !== '1' || $host === false || $host === '') {
            self::$skipped = 'Writes a test event: set BAJA_TEST_DB=1 and the database variables (see the class comment).';
            return;
        }
        if (getenv('BAJA_TEST_DB_USER')) {
            putenv('PHPBB_DB_USER=' . getenv('BAJA_TEST_DB_USER'));
            putenv('PHPBB_DB_PASS=' . getenv('BAJA_TEST_DB_PASS'));
        }
        try {
            self::$database = new PDO(
                'mysql:host=' . $host . ';dbname=baja_resultados;charset=utf8mb4',
                (string) getenv('PHPBB_DB_USER'),
                (string) getenv('PHPBB_DB_PASS'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            self::$skipped = 'No database: ' . $e->getMessage();
            return;
        }
        require_once dirname(__DIR__, 3) . '/src/config.php';
        // Propel keeps every object it has loaded and hands the same one
        // back. These tests change the event behind Propel's back (SQL in
        // setUp, the "deleted" and "opened again elsewhere" cases), so each
        // load must read the database, as the next page request would.
        \Propel\Runtime\Propel::disableInstancePooling();
    }

    protected function setUp(): void
    {
        if (self::$skipped !== null) {
            $this->markTestSkipped(self::$skipped);
        }
        // Every test starts from the same place: event 99AR exists, is not
        // finished, and has no archive requests.
        self::removeFixture();
        self::$database->prepare(
            "INSERT INTO evento (evento_id, titulo, nome, tipo, ano, ativo, finalizado, spoilers, programa_id)
             VALUES (?, 'Fixture BAJAAPP-67', 'Evento de teste (arquivamento)', 0, 2099, 0, 0, 0, 'AERO')"
        )->execute([self::EVENT]);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$database !== null) {
            self::removeFixture();
        }
    }

    // --- What ending an event and opening it again do ----------------------

    /** Ending it once: one row, pending, saying who asked and when. */
    public function testMarkingFinalizadoRecordsExactlyOnePendingArchive(): void
    {
        $this->saveFinalizado(true, 1_000);

        $rows = $this->requests();
        $this->assertCount(1, $rows);
        $this->assertSame(Queue::PENDENTE, $rows[0]['estado']);
        $this->assertSame('admin-de-teste', $rows[0]['pedido_por']);
        $this->assertSame(1_000, (int) $rows[0]['pedido_em_ms']);
        // And the event itself was saved as finished.
        $this->assertSame(1, (int) self::selectOne('SELECT finalizado FROM evento WHERE evento_id = ?', [self::EVENT]));
    }

    /**
     * The event had already ended. Nothing changed about "finished", so
     * nothing new is asked for.
     */
    public function testSavingAgainWhileFinalizadoRecordsNothingMore(): void
    {
        $this->saveFinalizado(true, 1_000);
        $this->saveFinalizado(true, 2_000);

        $this->assertCount(1, $this->requests());
    }

    /**
     * Saving a change unrelated to "finished", on an event that is not
     * finished, asks for nothing either.
     */
    public function testSavingAnUnfinishedEventRecordsNothing(): void
    {
        $this->saveFinalizado(false, 1_000);

        $this->assertCount(0, $this->requests());
    }

    /** Opened again before the night: the results are not final after all. */
    public function testUnmarkingBeforeTheNightCancelsThePendingArchive(): void
    {
        $this->saveFinalizado(true, 1_000);
        $this->saveFinalizado(false, 2_000);

        $rows = $this->requests();
        $this->assertCount(1, $rows);
        $this->assertSame(Queue::CANCELADO, $rows[0]['estado']);
        $this->assertSame([], $this->queue()->pending(3_000));
    }

    /**
     * Ended, archived, opened again (to correct a result), ended again: a
     * second archive is asked for, and the record of the first is kept.
     */
    public function testRemarkingAfterAnArchiveAsksForANewOneAndKeepsTheOld(): void
    {
        $this->saveFinalizado(true, 1_000);
        $first = $this->queue()->pending(1_500)[0]['arquivamento_id'];
        $this->queue()->markArchived($first, 'events/99AR/20990101T040000Z', 2_000);

        $this->saveFinalizado(false, 3_000);
        $this->saveFinalizado(true, 4_000);

        $rows = $this->requests();
        $this->assertCount(2, $rows);
        $this->assertSame([Queue::ARQUIVADO, Queue::PENDENTE], array_column($rows, 'estado'));
        $this->assertSame('events/99AR/20990101T040000Z', $rows[0]['pasta']);
    }

    // --- What the nightly job sees ----------------------------------------

    /**
     * The job asks for the pending requests, archives the event, and
     * reports it done. After that the request is no longer pending: the
     * job consumed it, and the next night has nothing to do.
     */
    public function testTheNightlyJobConsumesThePendingArchive(): void
    {
        $this->saveFinalizado(true, 1_000);

        $pending = $this->queue()->pending(2_000);
        $this->assertCount(1, $pending);
        $this->assertSame(self::EVENT, $pending[0]['evento_id']);

        $this->queue()->markArchived($pending[0]['arquivamento_id'], 'events/99AR/20990101T040000Z', 3_000);

        $this->assertSame([], $this->queue()->pending(4_000));
        $row = $this->requests()[0];
        $this->assertSame(Queue::ARQUIVADO, $row['estado']);
        $this->assertSame(3_000, (int) $row['concluido_em_ms']);
    }

    /** Reporting the same request done twice is a bug in the caller, and is refused. */
    public function testARequestCannotBeConsumedTwice(): void
    {
        $this->saveFinalizado(true, 1_000);
        $id = $this->queue()->pending(2_000)[0]['arquivamento_id'];
        $this->queue()->markArchived($id, 'events/99AR/20990101T040000Z', 3_000);

        $this->expectException(\RuntimeException::class);
        $this->queue()->markArchived($id, 'events/99AR/20990102T040000Z', 4_000);
    }

    /** A failed attempt (Drive down, say) leaves it pending, counted, with the reason. */
    public function testAFailedAttemptStaysPendingForTheNextNight(): void
    {
        $this->saveFinalizado(true, 1_000);
        $id = $this->queue()->pending(2_000)[0]['arquivamento_id'];

        $this->queue()->markFailed($id, 'archive-event.sh failed: cannot list gdrive:');

        $pending = $this->queue()->pending(3_000);
        $this->assertCount(1, $pending);
        $this->assertSame(1, $pending[0]['tentativas']);
        $this->assertSame('archive-event.sh failed: cannot list gdrive:', $this->requests()[0]['ultimo_erro']);
    }

    /**
     * Somebody opens the event again straight in the database after the
     * request was made. The job must not freeze results
     * that are not final: it cancels the request instead.
     */
    public function testTheJobCancelsARequestWhoseEventIsNoLongerFinished(): void
    {
        $this->saveFinalizado(true, 1_000);
        self::$database->prepare('UPDATE evento SET finalizado = 0 WHERE evento_id = ?')->execute([self::EVENT]);

        $this->assertSame([], $this->queue()->pending(2_000));
        $this->assertSame(Queue::CANCELADO, $this->requests()[0]['estado']);
    }

    /** The event was deleted before the night: nothing to archive, and the row stays as a record. */
    public function testTheJobCancelsARequestWhoseEventWasDeleted(): void
    {
        $this->saveFinalizado(true, 1_000);
        self::$database->prepare('DELETE FROM evento WHERE evento_id = ?')->execute([self::EVENT]);

        $this->assertSame([], $this->queue()->pending(2_000));
        $this->assertSame('evento apagado antes do arquivamento', $this->requests()[0]['ultimo_erro']);
    }

    /** Only an events/<EVT>/<timestamp> folder can be recorded, never an arbitrary path. */
    public function testOnlyAnEventArchiveFolderCanBeRecorded(): void
    {
        $this->saveFinalizado(true, 1_000);
        $id = $this->queue()->pending(2_000)[0]['arquivamento_id'];

        $this->expectException(\RuntimeException::class);
        $this->queue()->markArchived($id, 'daily/20990101T040000Z', 3_000);
    }

    /**
     * The folder is events/<event code>/<timestamp>. An event code is two
     * digits and two capitals or digits (Baja\Evento\EventCode), so the
     * events of every competition can be archived: H2, AR, EQ... not only
     * BR, SE, SU and NE (BAJAAPP-74). Before, such an event's archive was
     * uploaded every night and then refused here, so it never left the
     * queue and the backup alerted every night.
     */
    public function testAFolderOfAnyCompetitionsEventCanBeRecorded(): void
    {
        $this->saveFinalizado(true, 1_000);
        $id = $this->queue()->pending(2_000)[0]['arquivamento_id'];

        $this->queue()->markArchived($id, 'events/24H2/20990101T040000Z', 3_000);

        $this->assertSame('events/24H2/20990101T040000Z', $this->requests()[0]['pasta']);
    }

    /** Still never a folder whose event part is not an event code, nor a path. */
    public function testAFolderWithAMalformedEventCodeIsRefused(): void
    {
        $this->saveFinalizado(true, 1_000);
        $id = $this->queue()->pending(2_000)[0]['arquivamento_id'];

        foreach ([
            'events/24h2/20990101T040000Z',          // lowercase
            'events/224H2/20990101T040000Z',         // three digits
            'events//20990101T040000Z',              // no code at all
            'events/26BR/../x/20990101T040000Z',     // a path that climbs out
            "events/26BR/20990101T040000Z\n",        // a newline after
        ] as $folder) {
            try {
                $this->queue()->markArchived($id, $folder, 3_000);
                $this->fail('Recorded ' . json_encode($folder));
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('Not an event archive folder', $e->getMessage());
            }
        }
        $this->assertSame(Queue::PENDENTE, $this->requests()[0]['estado'], 'Nothing was recorded; the request is still pending.');
    }

    // --- Helpers --------------------------------------------------------------

    /** The two steps of ResultadoOficial\Finishing: the event, and what the change asks for. */
    private function saveFinalizado(bool $finalizado, int $nowMs): void
    {
        $evento = EventoQuery::create()->findOneByEventoId(self::EVENT);
        $eraFinalizado = (bool) $evento->getFinalizado();
        $evento->setFinalizado($finalizado)->save();
        $this->queue()->finalizadoChanged(self::EVENT, $eraFinalizado, $finalizado, 'admin-de-teste', $nowMs);
    }

    private function queue(): Queue
    {
        return Queue::forApp();
    }

    /** @return list<array<string, mixed>> the event's rows, oldest first */
    private function requests(): array
    {
        $statement = self::$database->prepare(
            'SELECT * FROM evento_arquivamento WHERE evento_id = ? ORDER BY arquivamento_id'
        );
        $statement->execute([self::EVENT]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function removeFixture(): void
    {
        self::$database->prepare('DELETE FROM evento_arquivamento WHERE evento_id = ?')->execute([self::EVENT]);
        self::$database->prepare('DELETE FROM evento WHERE evento_id = ?')->execute([self::EVENT]);
    }

    private static function selectOne(string $sql, array $params): string
    {
        $statement = self::$database->prepare($sql);
        $statement->execute($params);
        return (string) $statement->fetchColumn();
    }
}
