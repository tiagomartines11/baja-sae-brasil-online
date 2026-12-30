<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Model\ProvaQuery;
use Baja\Notas\Recalculations;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;
use Baja\Tests\Support\WritableTestDatabase;

/**
 * What happens when the points could not be worked out (BAJAAPP-136).
 *
 * A save is stored first, together with a mark that says "the points of this
 * prova are outdated" (table recalculo). The points are worked out after
 * that. If the server stops in between, the score is safe, the points are
 * old, and the mark is still there. Two things look for such marks:
 *
 *   - the next save in the event, whatever the prova;
 *   - scripts/notas-recalculo.php, which the server runs every minute, for
 *     when nobody saves anything else.
 *
 * Both write a line to the log. A mark counts as "interrupted" after 10
 * seconds; the tests make it older instead of waiting.
 */
final class InterruptedRecalculationTest extends JudgeWorldTestCase
{
    protected const EVENT = '07SE';

    /**
     * Two cars are scored. A third save, with a much better time, changes
     * the points of both, and its process is killed while it is writing them.
     *
     * To kill it at that moment, and not before or after, see startAndStopAtCar1().
     */
    private function killARecalculationHalfWay(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('20.25'));
        $this->saveEntry('NOR', 2, self::normalFields('40.5'));
        $this->assertEquals([1 => 100, 2 => 50], $this->world->points('NOR'));

        $process = $this->startAndStopAtCar1($this->entryRequest('NOR', 3, self::normalFields('10.12')));
        proc_terminate($process, 9);  // SIGKILL: no chance to clean up, as when the server stops
        proc_close($process);
        $this->world->database->rollBack();
        $this->waitUntil('MySQL let go of what the dead process held', fn() => (int)$this->world->one("SELECT IS_FREE_LOCK(?)", ['contagem_' . self::EVENT . '_NOR_pontos']) === 1);

        // The judge's score is stored. The points are not all right, and it is known.
        $this->assertEquals(10.12, $this->world->stored('NOR', 3)['T']);
        $this->assertTrue($this->world->isOutdated('NOR'));
        $this->assertEquals(100, $this->world->points('NOR')[1], 'car 1 still has the points of before');
    }

    /**
     * Sends a request that recalculates NOR, and comes back when it is in
     * the middle of it. The test holds car 1's row, as a slow request would:
     * the process stops there, waiting, until database->rollBack().
     *
     * @return resource the process
     */
    private function startAndStopAtCar1(array $request)
    {
        $this->world->database->beginTransaction();
        $this->world->execute("SELECT dados FROM input WHERE evento_id = ? AND prova_id = 'NOR' AND equipe_id = 1 FOR UPDATE", [self::EVENT]);
        $process = proc_open(self::pageCommand($request), [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->waitUntil('the recalculation is waiting for car 1', fn() => (int)WritableTestDatabase::separatePdo()->query(
            "SELECT COUNT(*) FROM performance_schema.data_lock_waits w
               JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
              WHERE l.OBJECT_NAME = 'input' AND l.LOCK_DATA LIKE '%" . self::EVENT . "%'"
        )->fetchColumn() > 0);
        return $process;
    }

    private function aMinutePasses(): void
    {
        $this->world->execute('UPDATE recalculo SET pendente_desde = NOW() - INTERVAL 60 SECOND WHERE evento_id = ? AND pedido > feito', [self::EVENT]);
    }

    private function waitUntil(string $what, callable $happened): void
    {
        for ($deadline = microtime(true) + 15; microtime(true) < $deadline; usleep(20000)) {
            if ($happened()) {
                return;
            }
        }
        $this->fail("Waited 15 seconds in vain until: $what");
    }

    /** @return array{int, string} exit status and everything it printed */
    private function runTheMinuteCheck(?string $formulaEngine = null): array
    {
        $environment = $formulaEngine === null ? null : ['FORMULA_ENGINE' => $formulaEngine] + getenv();
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/scripts/notas-recalculo.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
        $printed = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), $printed];
    }

    /** @return list<array> the log lines written by the system, not by a person */
    private function systemLines(string $prova): array
    {
        return array_values(array_column(array_filter($this->world->logLines($prova), fn(array $line) => $line['user'] === 'sistema'), 'data'));
    }

    /** Nobody saves anything else: within a minute the check finishes the work, once, and says so in the log. */
    public function testTheMinuteCheckFinishesIt(): void
    {
        $this->killARecalculationHalfWay();
        $this->aMinutePasses();

        [$status, $printed] = $this->runTheMinuteCheck();

        $this->assertSame(0, $status, $printed);
        $this->assertStringContainsString(self::EVENT . '/NOR: um recálculo não tinha terminado; foi feito agora', $printed);
        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertEquals([1 => 49.98, 2 => 24.99, 3 => 100], $this->roundedPoints());
        $this->assertCount(1, $this->systemLines('NOR'));
        $this->assertSame('verificação', $this->systemLines('NOR')[0]['terminado_por']);

        [$status, $printed] = $this->runTheMinuteCheck();
        $this->assertSame(0, $status);
        $this->assertStringNotContainsString(self::EVENT, $printed, 'the second time there is nothing to do');
        $this->assertCount(1, $this->systemLines('NOR'));
    }

    /** After the event ends nothing in it changes, by the check either. The mark stays, for the day it is opened again. */
    public function testAnEndedEventIsLeftAloneUntilItIsOpenedAgain(): void
    {
        $this->killARecalculationHalfWay();
        $this->aMinutePasses();
        $points = $this->world->points('NOR');
        $this->world->execute('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [self::EVENT]);

        [$status, $printed] = $this->runTheMinuteCheck();
        $this->assertSame(0, $status, $printed);
        $this->assertStringNotContainsString(self::EVENT, $printed);
        $this->assertSame($points, $this->world->points('NOR'));
        $this->assertTrue($this->world->isOutdated('NOR'));

        $this->world->execute('UPDATE evento SET finalizado = 0 WHERE evento_id = ?', [self::EVENT]);
        [$status, $printed] = $this->runTheMinuteCheck();
        $this->assertSame(0, $status, $printed);
        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertEquals([1 => 49.98, 2 => 24.99, 3 => 100], $this->roundedPoints());
    }

    /** A judge saves in ANOTHER prova of the event: that finishes it too. */
    public function testTheNextSaveFinishesIt(): void
    {
        $this->killARecalculationHalfWay();
        $this->aMinutePasses();

        $this->saveRolling('ROL', 5, ['PTS' => '5', 'MOT' => 'Excesso']);

        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertEquals([1 => 49.98, 2 => 24.99, 3 => 100], $this->roundedPoints());
        $this->assertSame('próxima nota', $this->systemLines('NOR')[0]['terminado_por']);
    }

    /** A save made a moment ago is still being worked on, not interrupted: the check leaves it alone. */
    public function testTheMinuteCheckLeavesRecentWorkAlone(): void
    {
        $this->killARecalculationHalfWay();

        [$status, $printed] = $this->runTheMinuteCheck();

        $this->assertSame(0, $status);
        $this->assertStringNotContainsString(self::EVENT, $printed);
        $this->assertTrue($this->world->isOutdated('NOR'));
        $this->assertSame([], $this->systemLines('NOR'));
    }

    /**
     * NOR has a formula that kills PHP itself: a "? :" inside another without
     * parentheses, which PHP 8 refuses to compile. Only eval() dies of it, so
     * the check runs with FORMULA_ENGINE=eval here. The check says so and
     * fails, every minute; the log people read gets one line, not one per
     * minute. LAP, also interrupted, is finished all the same. Once NOR's
     * formula is right again, the next check finishes it too.
     */
    public function testAProvaThatCannotBeWorkedOut(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('20.25'));
        $config = $this->world->one("SELECT params FROM prova WHERE evento_id = ? AND prova_id = 'NOR'", [self::EVENT]);
        $setConfig = fn(string $params) => $this->world->execute("UPDATE prova SET params = ? WHERE evento_id = ? AND prova_id = 'NOR'", [$params, self::EVENT]);
        $setConfig((string)json_encode(['pontos' => ['NORPTS' => '$T ? 1 : $PEN ? 2 : 3']] + json_decode((string)$config, true)));
        Recalculations::request(self::EVENT, 'NOR');
        Recalculations::request(self::EVENT, 'LAP');
        $this->aMinutePasses();

        foreach ([1, 2] as $minute) {
            [$status, $printed] = $this->runTheMinuteCheck('eval');
            $this->assertSame(1, $status, "minute $minute: $printed");
            $this->assertStringContainsString(self::EVENT . '/NOR: ERRO', $printed);
        }
        $this->assertFalse($this->world->isOutdated('LAP'), 'the broken prova does not hold up the others');
        $this->assertCount(1, $this->systemLines('NOR'));
        $this->assertArrayHasKey('erro', $this->systemLines('NOR')[0]);
        $this->assertTrue($this->world->isOutdated('NOR'));

        $setConfig((string)$config);
        $this->assertSame(0, $this->runTheMinuteCheck()[0]);
        $this->assertFalse($this->world->isOutdated('NOR'));
    }

    /**
     * WHAT WENT WRONG: an admin pressed "Refresh Pontos", and while the
     * points were being worked out a judge saved car 3. The save found the
     * prova busy and left its points to that request, which had read the
     * scores before it, finished what IT was asked, and never looked again.
     * Car 3 had no points until the next save, or the check a minute later.
     */
    public function testASaveDuringRefreshPontosGetsItsPointsFromIt(): void
    {
        $this->world->letJudgeManageTheEvent();
        $this->world->putScore('NOR', 1, ['T' => 20, 'PEN' => 0]);
        $refresh = $this->startAndStopAtCar1(['page' => 'prova.php', 'username' => $this->world->judge, 'event' => self::EVENT,
            'get' => ['id' => 'NOR'], 'post' => ['_csrf' => $this->token(), 'act' => 'Refresh Pontos']]);

        $this->assertSame(302, $this->saveEntry('NOR', 3, self::normalFields('10'))['status'], 'the judge does not wait');
        $this->assertTrue($this->world->isOutdated('NOR'));
        $this->world->database->rollBack();
        proc_close($refresh);

        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertEquals([1 => 50, 3 => 100], $this->world->points('NOR'));
    }

    /** The same while the lap counting is publishing, which works the points out by itself. */
    public function testASaveWhileTheLapCountPublishesGetsItsPointsFromIt(): void
    {
        $prova = ProvaQuery::create()->filterByEventoId(self::EVENT)->findOneByProvaId('NOR');

        JudgeWorld::asInARequest(fn() => Recalculations::whileHoldingIfFree($prova, function (bool $free): void {
            $this->assertTrue($free);
            $this->assertSame(302, $this->saveEntry('NOR', 3, self::normalFields('10'))['status']);
            $this->assertTrue($this->world->isOutdated('NOR'), 'left to whoever holds the lock');
        }));

        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertEquals([3 => 100], $this->world->points('NOR'));
    }

    /**
     * An admin presses "Refresh Pontos" while somebody else has been working
     * the prova out for a long time. The page waits 10 seconds, no more.
     * Coming back without a word would look as if the points were new, so it
     * says that the scores are saved and the points are still being worked
     * out. The log has a line too.
     *
     * "Atualizar" with "Refresh Pontos ao salvar" ticked is the same wait:
     * here both are pressed at once, so that the test waits only once.
     */
    public function testAPageThatGivesUpAfterTenSecondsSaysSo(): void
    {
        $this->world->letJudgeManageTheEvent();
        $this->saveEntry('NOR', 1, self::normalFields('20.25'));
        $press = fn(array $fields) => ['page' => 'prova.php', 'username' => $this->world->judge, 'event' => self::EVENT,
            'get' => ['id' => 'NOR'], 'post' => ['_csrf' => $this->token()] + $fields];
        $config = $this->world->one("SELECT params FROM prova WHERE evento_id = ? AND prova_id = 'NOR'", [self::EVENT]);
        $buttons = [
            $press(['act' => 'Refresh Pontos']),
            $press(['act' => 'Atualizar', 'nome' => 'Nome novo', 'params' => (string)$config, 'refresh' => '1']),
        ];
        $somebodyElse = WritableTestDatabase::separatePdo();
        $somebodyElse->query("SELECT GET_LOCK('contagem_" . self::EVENT . "_NOR_pontos', 0)")->fetchAll();

        $before = microtime(true);
        $answers = $this->runPagesTogether($buttons);
        $seconds = microtime(true) - $before;

        $this->assertGreaterThan(9, $seconds);
        $this->assertLessThan(14, $seconds);
        $this->assertCount(2, $this->systemLines('NOR'));
        $this->assertStringContainsString('espera esgotada depois de 10 s', $this->systemLines('NOR')[0]['RECALCULO']);
        $this->assertTrue($this->world->isOutdated('NOR'));
        foreach ($answers as $answer) {
            $this->assertSame('prova.php?id=NOR&pontos=calculando', $answer['location']);
        }
        $page = fn() => $this->openPage(self::EVENT, 'prova.php', $this->world->judge, ['id' => 'NOR', 'pontos' => 'calculando'])['body'];
        $this->assertStringContainsString('As notas e a configuração estão salvas. Os pontos ainda estão sendo calculados', $page());
        $this->assertStringContainsString('Nome novo', $page(), 'the configuration really was saved');

        // The other one lets go, and the points are worked out. The same page, loaded again, says so.
        $somebodyElse->query("SELECT RELEASE_LOCK('contagem_" . self::EVENT . "_NOR_pontos')")->fetchAll();
        $this->silently(fn() => Recalculations::run(self::EVENT, 'NOR'));
        $this->assertFalse($this->world->isOutdated('NOR'));
        $this->assertStringContainsString('O cálculo terminou: os pontos estão atualizados.', $page());
        $this->assertStringNotContainsString('ainda estão sendo calculados', $page());
    }

    /** Nobody is in the way: the points are ready when the page comes back, and it says nothing. */
    public function testRefreshPontosThatFinishesSaysNothing(): void
    {
        $this->world->letJudgeManageTheEvent();

        $answer = $this->runPage(['page' => 'prova.php', 'username' => $this->world->judge, 'event' => self::EVENT,
            'get' => ['id' => 'NOR'], 'post' => ['_csrf' => $this->token(), 'act' => 'Refresh Pontos']]);

        $this->assertSame('prova.php?id=NOR', $answer['location']);
        $this->assertStringNotContainsString('pontos estão atualizados', $this->openPage(self::EVENT, 'prova.php', $this->world->judge, ['id' => 'NOR'])['body']);
    }

    /** The class also writes to PHP's error log, which here is the terminal. */
    private function silently(callable $work): void
    {
        $log = ini_set('error_log', '/dev/null');
        try {
            JudgeWorld::asInARequest($work);
        } finally {
            ini_set('error_log', (string)$log);
        }
    }

    /** @return array<int, float> */
    private function roundedPoints(): array
    {
        return array_map(fn($points) => round((float)$points, 2), $this->world->points('NOR'));
    }
}
