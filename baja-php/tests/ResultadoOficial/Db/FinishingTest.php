<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Contagem\Service\RedisClient;
use Baja\Evento\EventEnding;
use Baja\Model\Map\ProvaTableMap;
use Baja\Notas\JudgePhones;
use Baja\ResultadoOficial\EventCheck;
use Baja\ResultadoOficial\Finishing\Check;
use Baja\ResultadoOficial\Finishing\Finishing;
use Baja\ResultadoOficial\Finishing\Notice;
use Baja\ResultadoOficial\Finishing\Outcome;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Version;
use Baja\ResultadoOficial\VersionKind;
use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ending an event on the screen "Finalizar evento" (docs/evento.md, "Depois do
 * fim"): what stops it, what only warns, and that it is all or nothing.
 *
 * The event is ConfigWorldTestCase's. In NOR, cars 1 to 4 have 100, 50, 33.33
 * and 25 points; GER adds a bonus of 10 for the first two. Here everything is
 * in order: the provas are final, the pages are in the menu, and the server
 * knows the version of its code. Each test spoils one thing.
 */
final class FinishingTest extends ConfigWorldTestCase
{
    protected const EVENT = '14FI';

    private const COMMIT = '0123456789abcdef0123456789abcdef01234567';

    private string $codeFolder;

    protected function setUp(): void
    {
        $this->cleanUp();
        parent::setUp();
        $this->world->execute('DELETE FROM resultado WHERE resultado_id = ?', [self::EVENT . '_LAP']); // no lap was counted: FinishingRaceTest
        $this->world->execute("DELETE FROM prova WHERE evento_id = ? AND prova_id IN ('LAP', 'ROL')", [self::EVENT]);
        $final = array_search('Final', ProvaTableMap::getValueSet(ProvaTableMap::COL_STATUS), true);
        $this->world->execute('UPDATE prova SET status = ? WHERE evento_id = ?', [$final, self::EVENT]);
        $this->world->execute('UPDATE evento SET menu = ? WHERE evento_id = ?', [json_encode([self::EVENT . '_NOR', self::EVENT . '_GER']), self::EVENT]);
        $this->codeFolder = sys_get_temp_dir() . '/finishing-' . bin2hex(random_bytes(4));
        mkdir($this->codeFolder);
        file_put_contents($this->codeFolder . '/HEAD', str_repeat('0', 40) . ' ' . self::COMMIT . " Test <test@example.invalid> 1 +0000\tpull\n");
        putenv('CODE_LOG_DIR=' . $this->codeFolder);
    }

    protected function tearDown(): void
    {
        putenv('CODE_LOG_DIR');
        if (isset($this->codeFolder)) {
            unlink($this->codeFolder . '/HEAD');
            rmdir($this->codeFolder);
        }
        $this->cleanUp();
        parent::tearDown();
    }

    /** What does not go away with the event. */
    private function cleanUp(): void
    {
        if (WritableTestDatabase::whyUnavailable() !== null) {
            return;
        }
        $db = WritableTestDatabase::separatePdo();
        foreach (['resultado_oficial', 'evento_arquivamento', 'config_historico'] as $table) {
            $db->prepare("DELETE FROM $table WHERE evento_id = ?")->execute([self::EVENT]);
        }
        foreach (['NOR', 'BON'] as $prova) {
            RedisClient::get()?->del('notas:aparelhos:' . self::EVENT . ':' . $prova);
        }
    }

    private function check(): Check
    {
        return JudgeWorld::asInARequest(static fn(): Check => (new Finishing())->check(self::EVENT));
    }

    private function finish(?Check $read = null, bool $keep = false, string $reason = '', ?\Closure $beforeTaking = null): Outcome
    {
        $read ??= $this->check();
        return JudgeWorld::asInARequest(fn(): Outcome => (new Finishing($beforeTaking))->finish(self::EVENT, $this->admin, $read->fingerprint(), $keep, $reason));
    }

    private function saved(): ?Version
    {
        return OfficialResults::forApp()->latest(self::EVENT);
    }

    private function sql(string $sql, array $params = []): void
    {
        $this->world->execute($sql, $params);
    }

    /** @param list<Notice> $notices @return list<string> */
    private static function codes(array $notices): array
    {
        return array_column($notices, 'code');
    }

    private function assertStillOpen(): void
    {
        $this->assertSame(0, (int) $this->world->one('SELECT finalizado FROM evento WHERE evento_id = ?', [self::EVENT]));
        $this->assertNull($this->saved());
        $this->assertNull(EventEnding::lastEnd(self::EVENT));
        $this->assertSame(0, (int) $this->world->one('SELECT COUNT(*) FROM evento_arquivamento WHERE evento_id = ?', [self::EVENT]));
    }

    /** The published points of car 2 are no longer what the formula gives: 80, and 50 today. */
    private function publishOtherPoints(): void
    {
        $this->sql("UPDATE input SET pontos = '{\"NORPTS\": 80}' WHERE evento_id = ? AND prova_id = 'NOR' AND equipe_id = 2", [self::EVENT]);
    }

    // --- Everything in order ----------------------------------------------------------

    public function testAnEventInOrderEndsWithItsResultAndItsArchive(): void
    {
        $check = $this->check();
        $this->assertSame([[], [], false], [self::codes($check->problems), self::codes($check->warnings), $check->needsAChoice()]);
        $this->assertSame(['tables' => 2, 'brackets' => 0, 'awards' => 0, 'races' => 0], $check->contents());

        $this->assertSame(Outcome::DONE, $this->finish($check)->result);

        $this->assertSame(1, (int) $this->world->one('SELECT finalizado FROM evento WHERE evento_id = ?', [self::EVENT]));
        $version = $this->saved();
        $this->assertSame([1, VersionKind::Finished, $this->admin, null, 'calculado', self::COMMIT, []],
            [$version->number, $version->kind, $version->user, $version->reason, $version->origin, $version->codeVersion, $version->warnings]);
        $this->assertSame($this->admin, EventEnding::lastEnd(self::EVENT)['username']);
        $this->assertSame('pendente', $this->world->one('SELECT estado FROM evento_arquivamento WHERE evento_id = ?', [self::EVENT]));
        $this->assertNightlyCheckIsQuiet();
    }

    public function testAnEventWithoutResultsEndsAndSavesNothing(): void
    {
        $this->sql('DELETE FROM resultado WHERE evento_id = ?', [self::EVENT]);
        $check = $this->check();
        $this->assertSame(['no_results'], self::codes($check->warnings));
        $this->assertSame(Outcome::DONE, $this->finish($check)->result);
        $this->assertSame(1, (int) $this->world->one('SELECT finalizado FROM evento WHERE evento_id = ?', [self::EVENT]));
        $this->assertNull($this->saved());
        $this->assertSame(0, (int) $this->world->one('SELECT COUNT(*) FROM evento_arquivamento WHERE evento_id = ?', [self::EVENT]));
    }

    private function assertNightlyCheckIsQuiet(): void
    {
        $check = new EventCheck(self::EVENT);
        $check->run();
        $this->assertSame([null, false], [$check->error, $check->failed()]);
    }

    // --- What stops it ----------------------------------------------------------------

    /** @return array<string, array{string, string, string}> SQL, code, words */
    public static function problems(): array
    {
        return [
            'formulas that need each other' => ["UPDATE prova SET params = '{\"pontos\": {\"BONPTS\": \"\$OUTRA + 1\", \"OUTRA\": \"\$BONPTS\"}}' WHERE evento_id = ? AND prova_id = 'BON'", 'config', 'da prova Bônus não podem ser calculadas'],
            'a formula that cannot be read' => ["UPDATE prova SET params = '{\"pontos\": {\"BONPTS\": \"1 +\"}}' WHERE evento_id = ? AND prova_id = 'BON'", 'config', 'A fórmula BONPTS da prova Bônus não pode ser lida'],
            'a resultado that cannot be read' => ["UPDATE resultado SET colunas = REPLACE(colunas, '\$NORPTS + \$BONPTS', '\$NORPTS +') WHERE evento_id = ? AND nome = 'Geral'", 'config', 'do resultado Geral não pode ser lida'],
        ];
    }

    #[DataProvider('problems')]
    public function testAProblemStopsIt(string $sql, string $code, string $words): void
    {
        $this->sql($sql, [self::EVENT]);
        $check = $this->check();
        $this->assertContains($code, self::codes($check->problems));
        $this->assertStringContainsString($words, implode("\n", array_column($check->problems, 'text')));
        $outcome = $this->finish($check, true, 'mesmo assim');
        $this->assertSame(Outcome::REFUSED, $outcome->result);
        $this->assertStillOpen();
    }

    /** Points that wait are worked out by the check itself. */
    public function testPendingPointsAreWorkedOutFirst(): void
    {
        $this->sql("UPDATE input SET dados = JSON_SET(dados, '$.T', 5) WHERE evento_id = ? AND prova_id = 'NOR' AND equipe_id = 4", [self::EVENT]);
        $this->sql("INSERT INTO recalculo (evento_id, prova_id, pedido, feito) VALUES (?, 'NOR', 1, 0) ON DUPLICATE KEY UPDATE pedido = feito + 1", [self::EVENT]);
        $check = $this->check();
        $this->assertSame([], self::codes($check->problems));
        $this->assertEquals(100, $this->world->points('NOR')[4]);
        $this->assertFalse($check->needsAChoice());
    }

    // --- The published points or those of now -----------------------------------------

    public function testOtherPointsAskWhichCount(): void
    {
        $this->publishOtherPoints();
        $check = $this->check();
        $this->assertTrue($check->needsAChoice());
        $this->assertSame([], $check->problems);
        $this->assertSame(['NOR'], $check->points->provas);
        $this->assertContains(['car' => 2, 'what' => 'pontos', 'published' => '80', 'calculated' => '50'], $check->points->groups[0]['rows']);

        $this->assertSame([Outcome::REFUSED, 'Escolha qual resultado vale.'], [$this->finish($check)->result, $this->finish($check)->message]);
        $this->assertSame('Escreva por que os pontos publicados ficam.', $this->finish($check, true)->message);
        $this->assertStillOpen();
    }

    public function testThePublishedPointsStayWithAReasonAndTheListOfWhatItCovers(): void
    {
        $this->publishOtherPoints();
        $this->assertSame(Outcome::DONE, $this->finish(null, true, 'Decisão dos juízes')->result);
        $version = $this->saved();
        $this->assertSame('Decisão dos juízes', $version->reason);
        $this->assertStringContainsString('Ficaram os pontos publicados. Prova normal: carro 2 pontos 80 (o cálculo dá 50).', implode("\n", $version->warnings));
        $this->assertEquals(80, $this->world->points('NOR')[2]);
        $this->assertNightlyCheckIsQuiet();
    }

    /** Every car of every prova is listed, also when there are many. */
    public function testEveryCarIsListed(): void
    {
        for ($car = 5; $car <= JudgeWorld::CARS; $car++) {
            $this->world->putScore('NOR', $car, ['PRES' => 'SIM', 'T' => 10 * $car, 'PEN' => 0]);
        }
        $this->world->pointsAfterAFullRecalculation('NOR');
        $this->sql("UPDATE input SET pontos = '{\"NORPTS\": 1}' WHERE evento_id = ? AND prova_id = 'NOR'", [self::EVENT]);
        $check = $this->check();
        $this->assertSame(range(1, JudgeWorld::CARS), array_column($check->points->groups[0]['rows'], 'car'));
        $this->assertSame(Outcome::DONE, $this->finish($check, true, 'Todos')->result);
        $lines = implode("\n", $this->saved()->warnings);
        foreach (range(1, JudgeWorld::CARS) as $car) {
            $this->assertStringContainsString("carro $car pontos 1 (", $lines);
        }
    }

    public function testTheCalculationOfNowTakesThePlaceOfThePublishedPoints(): void
    {
        $this->publishOtherPoints();
        $provas = $this->check()->points->provas;
        $done = JudgeWorld::asInARequest(static fn(): Outcome => (new Finishing())->recalculate(self::EVENT, $provas, []));
        $this->assertSame(Outcome::DONE, $done->result);
        $this->assertEquals(50, $this->world->points('NOR')[2]);
        $this->assertFalse($this->check()->needsAChoice());
    }

    // --- What only warns --------------------------------------------------------------

    /** Whose phone, how many, and how long ago it was last heard from. */
    public function testScoresOnAPhoneAreAWarningThatSaysWhose(): void
    {
        $redis = RedisClient::get();
        if ($redis === null) {
            $this->markTestSkipped('Needs Redis.');
        }
        JudgePhones::called(self::EVENT, 'NOR', '0123456789abcdef', 'ana', 2, 0);
        JudgePhones::called(self::EVENT, 'NOR', 'fedcba9876543210', 'beto', 0, 0);
        $redis->hSet('notas:aparelhos:' . self::EVENT . ':NOR', '0123456789abcdef:ana', (string) json_encode([2, 0, time() - 20 * 60]));

        $check = $this->check();
        $this->assertSame(['judges_phones'], self::codes($check->warnings));
        $this->assertStringStartsWith('2 notas de Prova normal ainda estão nos celulares', $check->warnings[0]->text);
        $this->assertSame(["ana: 2 notas\nÚltimo sinal há 20 minutos."], $check->warnings[0]->details);

        // A minute later it is still what the person read. One more score is not.
        $redis->hSet('notas:aparelhos:' . self::EVENT . ':NOR', '0123456789abcdef:ana', (string) json_encode([2, 0, time() - 21 * 60]));
        $this->assertSame($check->fingerprint(), $this->check()->fingerprint());
        JudgePhones::called(self::EVENT, 'NOR', '0123456789abcdef', 'ana', 3, 0);
        $this->assertSame(Outcome::CHANGED, $this->finish($check)->result);
        $this->assertStillOpen();

        $this->assertSame(Outcome::DONE, $this->finish()->result);
        $this->assertStringContainsString('ana: 3 notas. Último sinal há menos de 1 minuto.', $this->saved()->warnings[0]);
    }

    /** @return array<string, array{string, string, string}> SQL, code, words */
    public static function warnings(): array
    {
        return [
            'a prova that is not final' => ["UPDATE prova SET status = 0 WHERE evento_id = ? AND prova_id = 'NOR'", 'not_final', 'Prova normal'],
            'a page that is not in the menu' => ["UPDATE evento SET menu = '[\"14FI_NOR\"]' WHERE evento_id = ?", 'unlisted', 'Geral'],
            'a page without a ranking' => ["UPDATE resultado SET colunas = JSON_REMOVE(colunas, '$.pos') WHERE evento_id = ? AND nome = 'Geral'", 'no_ranking', 'Geral'],
            'awards with an error' => [
                "INSERT INTO premiacao (premiacao_id, evento_id, nome, categorias, status) VALUES ('14FI_P', ?, 'Prêmios', '{\"categorias\": [{\"titulo\": \"Campeã\", \"modo\": \"result_top\", \"resultado_id\": \"14FI_NAO\", \"top_n\": 1}]}', 1)",
                'award_error', '"Campeã"',
            ],
            'hidden results' => ["UPDATE evento e JOIN resultado r USING (evento_id) SET e.spoilers = 1, r.colunas = JSON_SET(r.colunas, '$.colunas[2].val_spoilers', '\"?\"') WHERE e.evento_id = ? AND r.nome = 'Geral'", 'hidden', 'Geral'],
        ];
    }

    #[DataProvider('warnings')]
    public function testAWarningIsReadAndKeptWithTheResult(string $sql, string $code, string $words): void
    {
        $this->sql($sql, [self::EVENT]);
        $check = $this->check();
        $this->assertSame([[], [$code]], [self::codes($check->problems), self::codes($check->warnings)]);
        $this->assertStringContainsString($words, $check->warnings[0]->text);
        $this->assertSame($code === 'not_final' ? 'provas' : ($code === 'no_ranking' ? 'resultado' : null), $check->warnings[0]->fix['kind'] ?? null);
        $this->assertSame(Outcome::DONE, $this->finish($check)->result);
        $this->assertSame([$check->warnings[0]->line()], $this->saved()->warnings);
    }

    /** As the development server, which does not have the folder. */
    public function testAServerThatDoesNotKnowItsVersionOnlyWarns(): void
    {
        putenv('CODE_LOG_DIR');
        $check = $this->check();
        $this->assertSame(['no_code_version'], self::codes($check->warnings));
        $this->assertSame(Outcome::DONE, $this->finish($check)->result);
        $this->assertNull($this->saved()->codeVersion);
    }

    // --- At the same moment -----------------------------------------------------------

    public function testAnEventThatChangedAfterItWasReadIsReadAgain(): void
    {
        $read = $this->check();
        $this->saveEntry('NOR', 1, self::normalFields('8'));
        $outcome = $this->finish($read);
        $this->assertSame(Outcome::CHANGED, $outcome->result);
        $this->assertNotSame($read->fingerprint(), $outcome->check->fingerprint());
        $this->assertStillOpen();
        $this->assertSame(Outcome::DONE, $this->finish($outcome->check)->result);
    }

    /** The result was ready when a judge saved: it is not the one that is kept. */
    public function testAScoreSavedWhileItEndsIsNeverLeftOut(): void
    {
        $saves = 0;
        $outcome = $this->finish(beforeTaking: function () use (&$saves): void {
            if ($saves++ === 0) {
                $this->saveEntry('NOR', 1, self::normalFields('8'));
            }
        });
        $this->assertSame(1, $saves, 'the second time, what was read is not the same');
        $this->assertSame(Outcome::CHANGED, $outcome->result);
        $this->assertStillOpen();
    }

    /** A save that changes nothing the person read: it starts again and ends. */
    public function testASaveThatChangesNoResultOnlyMakesItStartAgain(): void
    {
        $tries = 0;
        $outcome = $this->finish(beforeTaking: function () use (&$tries): void {
            if ($tries++ === 0) {
                $this->sql('UPDATE evento SET carga_horaria = 12 WHERE evento_id = ?', [self::EVENT]);
            }
        });
        $this->assertSame([Outcome::DONE, 2], [$outcome->result, $tries]);
        $this->assertSame(1, $this->saved()->number);
    }

    public function testScoresThatKeepComingLeaveItOpen(): void
    {
        $tries = 0;
        $outcome = $this->finish(beforeTaking: function () use (&$tries): void {
            $this->sql('UPDATE evento SET carga_horaria = ? WHERE evento_id = ?', [++$tries, self::EVENT]);
        });
        $this->assertSame(Outcome::BUSY, $outcome->result);
        $this->assertGreaterThan(1, $tries);
        $this->assertStillOpen();
    }

    public function testTwoPeopleEndItOnlyOnce(): void
    {
        $read = $this->check();
        $first = null;
        // The second person presses while the first one's result is ready.
        $second = $this->finish($read, beforeTaking: function () use ($read, &$first): void {
            $first ??= $this->inAnotherProcess($read);
        });
        $this->assertSame([Outcome::DONE, Outcome::ALREADY], [$first, $second->result]);
        $this->assertStringContainsString('por ' . $this->world->otherJudge, $second->message);
        $this->assertSame([1, $this->world->otherJudge], [$this->saved()->number, $this->saved()->user]);
        $this->assertSame(1, (int) $this->world->one('SELECT COUNT(*) FROM evento_arquivamento WHERE evento_id = ?', [self::EVENT]));
        $this->assertSame(Outcome::ALREADY, $this->finish($read)->result);
    }

    /** Another request needs another connection to the database. */
    private function inAnotherProcess(Check $read): string
    {
        $code = 'require $argv[1] . "/vendor/autoload.php"; require $argv[1] . "/src/config.php";'
            . 'foreach (["Pos", "EquipeNum", "Equipe"] as $c) { defined($c) || define($c, $c); }'
            . 'echo (new Baja\ResultadoOficial\Finishing\Finishing())->finish($argv[2], $argv[3], $argv[4], false, "")->result;';
        $process = proc_open([PHP_BINARY, '-d', 'date.timezone=' . date_default_timezone_get(), '-r', $code, '--', dirname(__DIR__, 3), self::EVENT, $this->world->otherJudge, $read->fingerprint()], [1 => ['pipe', 'w']], $pipes);
        $said = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        return $said;
    }

    /** All or nothing: the last thing it writes fails. */
    public function testWhenSomethingFailsNothingIsSaved(): void
    {
        $read = $this->check();
        $this->sql('DROP TRIGGER IF EXISTS zz_finishing_fails');
        $this->sql("CREATE TRIGGER zz_finishing_fails BEFORE INSERT ON evento_arquivamento FOR EACH ROW
            BEGIN IF NEW.evento_id = '14FI' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'made to fail'; END IF; END");
        try {
            $outcome = $this->finish($read);
        } finally {
            $this->sql('DROP TRIGGER zz_finishing_fails');
        }
        $this->assertSame(Outcome::FAILED, $outcome->result);
        $this->assertStillOpen();
        $this->assertSame(Outcome::DONE, $this->finish($read)->result, 'trying again is enough');
    }

    // --- Opening it again, and the screen's addresses ---------------------------------

    public function testReopeningNeedsAReasonAndTheNextEndIsAnotherVersion(): void
    {
        $this->assertSame(Outcome::DONE, $this->finish()->result);
        $reopen = fn(string $reason) => $this->call('POST', '/api/app/event/reopen?evt=' . self::EVENT, ['reason' => $reason], $this->admin);
        $this->assertSame(422, $reopen('  ')->status);
        $this->assertSame(422, $reopen(str_repeat('é', 501))->status);

        $answer = self::json($reopen('Nota <b>errada</b> do #7'));
        $this->assertSame(['done', null, 1], [$answer['result'], $answer['page']['ended'], $answer['page']['saved_version']]);
        $this->assertSame([$this->admin, 'Nota <b>errada</b> do #7'], [$answer['page']['reopened']['by'], $answer['page']['reopened']['reason']]);
        $this->assertSame('cancelado', $this->world->one('SELECT estado FROM evento_arquivamento WHERE evento_id = ?', [self::EVENT]));
        $this->assertSame('already', self::json($reopen('De novo'))['result']);

        $this->saveEntry('NOR', 1, self::normalFields('8'));
        $this->assertSame(Outcome::DONE, $this->finish()->result);
        $this->assertSame(2, $this->saved()->number);
        $this->assertSame([], OfficialResults::forApp()->alterations(self::EVENT));
    }

    public function testTheScreenEndsTheEvent(): void
    {
        $address = '/api/app/event/finish?evt=' . self::EVENT;
        $this->assertSame(403, $this->call('GET', $address)->status, 'a judge does not manage the event');
        $page = self::json($this->call('GET', $address, judge: $this->admin));
        $this->assertSame([null, null, []], [$page['ended'], $page['reopened'], $page['check']['problems']]);
        $body = ['fingerprint' => $page['check']['fingerprint'], 'keep' => false, 'reason' => ''];
        $this->assertSame(422, $this->call('POST', $address, ['fingerprint' => 'x'] + $body, $this->admin)->status);
        $this->assertSame(422, $this->call('POST', '/api/app/event/finish/recalculate?evt=' . self::EVENT, ['provas' => ['NAO'], 'counts' => []], $this->admin)->status);

        $answer = self::json($this->call('POST', $address, $body, $this->admin));
        $this->assertSame(['done', $this->admin, 1, substr(self::COMMIT, 0, 8)],
            [$answer['result'], $answer['page']['ended']['by'], $answer['page']['ended']['version']['number'], $answer['page']['ended']['version']['code']]);
        $this->assertSame('already', self::json($this->call('POST', $address, $body, $this->admin))['result']);
        $recalculated = self::json($this->call('POST', '/api/app/event/finish/recalculate?evt=' . self::EVENT, ['provas' => ['NOR'], 'counts' => []], $this->admin));
        $this->assertSame('already', $recalculated['result']);
    }
}
