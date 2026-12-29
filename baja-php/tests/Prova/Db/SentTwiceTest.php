<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Model\ProvaQuery;
use Baja\Notas\RollingEntries;
use Baja\Notas\SaveOutcome;
use Baja\Notas\ScoreRows;
use Baja\Notas\ScoreSaver;
use Baja\Notas\SentSaves;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;

/**
 * The same save arriving twice counts once (BAJAAPP-136).
 *
 * THE SITUATION: a judge at the track presses "Salvar". The score reaches the
 * server and is stored, but the signal drops before the answer comes back.
 * The phone cannot know that it was stored, so it sends it again. In a
 * rolling prova that would add the same penalty a second time.
 *
 * So the phone gives every save an id. The server keeps the ids it accepted
 * and answers a repeated one with the answer of the first.
 */
final class SentTwiceTest extends JudgeWorldTestCase
{
    protected const EVENT = '11SE';
    private const ID = '3b1f0c52-7d4e-4a91-9c39-5e0c7a1b2d3f';
    private const OTHER_ID = '3b1f0c52-7d4e-4a91-9c39-5e0c7a1b2d40';
    private const PENALTY = ['PTS' => '10', 'MOT' => 'Excesso'];

    private function saver(string $prova, string $id = self::ID, ?string $fields = null, ?string $judge = null): ScoreSaver
    {
        return new ScoreSaver(ProvaQuery::create()->filterByEventoId(self::EVENT)->findOneByProvaId($prova), $judge ?? $this->world->judge, $id, $fields);
    }

    /** One penalty, one line in the log, and the same answer twice. */
    public function testAPenaltySentTwiceIsOnePenalty(): void
    {
        $first = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', self::PENALTY));
        $second = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', self::PENALTY));

        $this->assertSame(SaveOutcome::SAVED, $first->status);
        $this->assertEquals($first, $second);
        $this->assertCount(1, $this->world->stored('ROL', 7)['entries']);
        $this->assertCount(1, $this->world->logLines('ROL'));
    }

    /** The same penalty typed again on purpose has another id, and is a second penalty. */
    public function testTheSamePenaltyTypedAgainIsAnotherOne(): void
    {
        JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', self::PENALTY));
        JudgeWorld::asInARequest(fn() => $this->saver('ROL', self::OTHER_ID)->addEntry('7', self::PENALTY));

        $this->assertCount(2, $this->world->stored('ROL', 7)['entries']);
    }

    /**
     * Ana's save was stored and its answer lost. Bruno then changed the car.
     * Ana's phone sends hers again: it is told that it had been saved, and
     * Bruno's value stays. Without the id it would be a conflict with a
     * save that had in fact worked.
     */
    public function testSentAgainAfterSomebodyElseSaved(): void
    {
        $ana = JudgeWorld::asInARequest(fn() => $this->saver('NOR')->save(3, self::normalFields('10.5'), 0));
        JudgeWorld::asInARequest(fn() => $this->saver('NOR', self::OTHER_ID, judge: $this->world->otherJudge)->save(3, self::normalFields('11.5'), 1));

        $again = JudgeWorld::asInARequest(fn() => $this->saver('NOR')->save(3, self::normalFields('10.5'), 0));

        $this->assertEquals($ana, $again);
        $this->assertSame(1, $again->version, 'the version of that save, not of the one after it');
        $this->assertEquals(11.5, $this->world->stored('NOR', 3)['T']);
        $this->assertSame(2, $this->world->version('NOR', 3));
    }

    /** Removing an entry twice, the second time with the answer lost: one entry goes. */
    public function testARemovalSentTwice(): void
    {
        foreach ([1, 2] as $n) {
            $this->saveRolling('ROL', 7, self::PENALTY);
        }
        $row = ScoreRows::read(self::EVENT, 'ROL', 7);
        $id = array_key_first(RollingEntries::of($row->values));

        $first = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->removeEntry(7, $id, $row->version));
        $second = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->removeEntry(7, $id, $row->version));

        $this->assertSame(SaveOutcome::SAVED, $first->status);
        $this->assertEquals($first, $second);
        $this->assertCount(1, $this->world->stored('ROL', 7)['entries']);
    }

    /** A refused save is not remembered: corrected or repeated, it is judged again. */
    public function testARefusedSaveIsNotRemembered(): void
    {
        $refused = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', ['PTS' => '-1', 'MOT' => 'Excesso']));
        $accepted = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', self::PENALTY));

        $this->assertSame(SaveOutcome::INVALID, $refused->status);
        $this->assertSame(SaveOutcome::SAVED, $accepted->status);
    }

    /** An id already used for car 7 arrives for car 8: "saved" would be a lie, so it is refused. */
    public function testAnIdUsedForAnotherCarIsRefused(): void
    {
        JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', self::PENALTY));

        $outcome = JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('8', self::PENALTY));

        $this->assertSame(SaveOutcome::INVALID, $outcome->status);
        $this->assertNull($this->world->stored('ROL', 8));
    }

    /**
     * Both copies arrive in the same instant, in eight processes at once.
     * One stores the penalty; the others find its id and answer the same.
     */
    public function testEightCopiesAtTheSameInstant(): void
    {
        for ($round = 1; $round <= 3; $round++) {
            $id = sprintf('00000000-0000-4000-8000-%012d', $round);
            $running = [];
            for ($copy = 0; $copy < 8; $copy++) {
                $running[] = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/Support/send-penalty.php', self::EVENT, $this->world->judge, $id, '12'],
                    [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                    $pipes[$copy]
                );
            }
            $answers = [];
            foreach ($running as $copy => $process) {
                $answers[] = stream_get_contents($pipes[$copy][1]);
                proc_close($process);
            }

            $this->assertSame(["saved $round"], array_values(array_unique($answers)), "round $round");
            $this->assertCount($round, $this->world->stored('ROL', 12)['entries']);
        }
    }

    /**
     * The save waited on the phone while an admin changed the prova's fields.
     * It is not stored in a form it was not typed in, and not dropped: the
     * judge is told and decides.
     */
    public function testASaveTypedInAnOlderFormIsRefused(): void
    {
        $prova = fn() => ProvaQuery::create()->filterByEventoId(self::EVENT)->findOneByProvaId('ROL');
        $mark = JudgeWorld::asInARequest(fn() => ScoreSaver::fieldsMark($prova()->getParamsInputs()));
        $this->assertSame($mark, JudgeWorld::asInARequest(fn() => ScoreSaver::fieldsMark($prova()->getParamsInputs())), 'the same form, the same mark');
        $this->world->execute("UPDATE prova SET params = JSON_SET(params, '$.inputs[0].precision', 1) WHERE evento_id = ? AND prova_id = 'ROL'", [self::EVENT]);

        $outcome = JudgeWorld::asInARequest(fn() => $this->saver('ROL', self::ID, $mark)->addEntry('7', self::PENALTY));

        $this->assertSame(SaveOutcome::FORM_CHANGED, $outcome->status);
        $this->assertNull($this->world->stored('ROL', 7));
    }

    /** The ids are kept for 30 days and then deleted by the check of every minute. */
    public function testOldIdsAreDeleted(): void
    {
        JudgeWorld::asInARequest(fn() => $this->saver('ROL')->addEntry('7', self::PENALTY));
        JudgeWorld::asInARequest(fn() => $this->saver('ROL', self::OTHER_ID)->addEntry('7', self::PENALTY));
        $this->world->execute('UPDATE nota_envio SET criado_em = NOW() - INTERVAL ? DAY WHERE envio_id = ?', [SentSaves::KEEP_DAYS + 1, self::ID]);
        $this->world->execute('UPDATE nota_envio SET criado_em = NOW() - INTERVAL ? DAY WHERE envio_id = ?', [SentSaves::KEEP_DAYS - 1, self::OTHER_ID]);

        exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/notas-recalculo.php') . ' 2>&1', $printed, $status);

        $this->assertSame([0, []], [$status, $printed]);
        $left = $this->world->database->query("SELECT envio_id FROM nota_envio WHERE evento_id = '" . self::EVENT . "'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([self::OTHER_ID], $left);
        $this->assertCount(2, $this->world->stored('ROL', 7)['entries'], 'the scores stay, of course');
    }
}
