<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Api\Resultados\CachePolicy;
use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Api\Resultados\TorneioEndpoint;
use Baja\Model\EventoQuery;
use Baja\Model\PremiacaoQuery;
use Baja\Premiacao\Resolver;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultadoOficial\KnownDifferences;
use Baja\ResultadoOficial\EventComparison;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\SavedResult;
use Baja\ResultadoOficial\VersionKind;
use Baja\Tests\Support\OtherCompetitionEvent;
use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Propel;

/**
 * What the public reads of an event that has ended: the saved result, when
 * RESULTADO_OFICIAL is "oficial" (docs/resultado-oficial.md).
 *
 * The event is OneEventTest's, 97AR: cars 1, 2 and 3 have 56, 63 and 49 points
 * in the table 97AR_REL, and an awards list has the first two. Here there are
 * also a second table of the same prova, 97AR_SEG, and a bracket, 97AR_CHV.
 */
final class PublicReadingTest extends TestCase
{
    private const EVENT = OtherCompetitionEvent::EVENT;
    private const FIRST = 1_800_000_000_000;
    private const DAY = 86_400_000;

    private PDO $db;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant);
        }
        Propel::disableInstancePooling();
        $this->db = WritableTestDatabase::separatePdo();
        $this->removeEvent();
        $this->assertInstanceOf(PDO::class, OtherCompetitionEvent::load());
        $this->sql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?');
        $this->sql("INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas) SELECT '97AR_SEG', evento_id, 'Segunda', inputs, colunas FROM resultado WHERE evento_id = ?");
        $this->sql(
            "INSERT INTO premiacao (premiacao_id, evento_id, nome, categorias, status) VALUES ('97AR_P', ?, 'Premiação', ?, 1)",
            [json_encode(['categorias' => [['titulo' => 'Relatório', 'modo' => 'result_top', 'resultado_id' => '97AR_REL', 'top_n' => 2]]])]
        );
        $this->sql("INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES (?, 'CHV', 'Chave', 1, ?, '{}')",
            [json_encode(['type' => 'tournament', 'inputs' => [], 'status' => ['frozen' => true, 'classification' => [2, 1, 3]]])]);
        $this->sql("INSERT INTO resultado (evento_id, resultado_id, nome, inputs, colunas) VALUES (?, '97AR_CHV', 'Chave', '| CHV |', '{\"type\": \"tournament\"}')");
        $this->sql("INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, equipe2_id, winner) VALUES (?, 'CHV', 1, 0, '1', '2', 2)");
        putenv(SavedResult::SETTING . '=oficial');
    }

    protected function tearDown(): void
    {
        putenv(SavedResult::SETTING);
        if (isset($this->db)) {
            $this->removeEvent();
        }
    }

    private function removeEvent(): void
    {
        $this->sql('DELETE FROM resultado_oficial WHERE evento_id = ?');
        OtherCompetitionEvent::remove($this->db);
    }

    /** The first "?" is the event. */
    private function sql(string $sql, array $more = []): void
    {
        $this->db->prepare($sql)->execute([self::EVENT, ...$more]);
    }

    /** Ends the event as it is now. @param int $day after the first version */
    private function save(int $day = 0, array $warnings = []): int
    {
        return FrozenView::of(static fn(): int => OfficialResults::forApp()
            ->add(self::EVENT, VersionKind::Finished, 'zz_test', 'calculado', Picture::of(self::EVENT)->items, self::FIRST + $day * self::DAY, warnings: $warnings));
    }

    /** @return array<string, mixed> as a client gets it */
    private static function answer(string $id = '97AR_REL'): array
    {
        $endpoint = $id === '97AR_CHV' ? TorneioEndpoint::class : ResultadoEndpoint::class;
        [$status, , $json] = Endpoint::respond($endpoint::PARAMS, 'evt=' . self::EVENT . '&id=' . $id, '', $endpoint::handle(...));
        self::assertSame(200, $status, $json);
        return json_decode($json, true);
    }

    /** @return array<int, mixed> car => what the table's last column says */
    private static function points(string $id = '97AR_REL'): array
    {
        return array_map(static fn(array $row): mixed => end($row['cells'])['raw'], array_column(array_map(static fn(array $row): array => $row + ['car' => $row['team']['number']], self::answer($id)['rows']), null, 'car'));
    }

    /** @return ?int days after the first version; null when nothing says that it was corrected */
    private static function correctedOn(string $id): ?int
    {
        $at = self::answer($id)['official']['corrected_at_ms'];
        return $at === null ? null : intdiv($at - self::FIRST, self::DAY);
    }

    private function double(string $id, string $by = '2'): void
    {
        $this->sql("UPDATE resultado SET colunas = REGEXP_REPLACE(colunas, 'ROUND\\\\(\\\\\$RELPTS[^,]*,2\\\\)', 'ROUND(\\\\\$RELPTS * $by,2)') WHERE evento_id = ? AND resultado_id = '$id'");
    }

    // --- Saved, or calculated ------------------------------------------------

    public function testThePublicReadsWhatWasSavedWhateverChangesBehindTheLock(): void
    {
        $this->save();
        $before = [self::answer(), self::answer('97AR_CHV'), SavedResult::awards(PremiacaoQuery::create()->findPk('97AR_P'))];
        $this->assertSame(['version' => 1, 'saved_at_ms' => self::FIRST, 'corrected_at_ms' => null], $before[0]['official']);
        $this->assertSame([2 => 63, 1 => 56, 3 => 49], self::points());

        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        $this->sql("UPDATE equipe SET equipe = 'OUTRO NOME', equipe_curto = 'OUTRO' WHERE evento_id = ? AND equipe_id = 2");
        $this->double('97AR_REL');
        $this->sql('UPDATE tournament SET winner = 1 WHERE evento_id = ?');
        Resolver::forget();
        $this->assertEquals($before, [self::answer(), self::answer('97AR_CHV'), SavedResult::awards(PremiacaoQuery::create()->findPk('97AR_P'))]);

        putenv(SavedResult::SETTING . '=calculado');
        $this->assertSame([3 => 140, 2 => 126, 1 => 112], self::points());
        $this->assertNull(self::answer()['official']);
        $this->assertSame([1, null], [self::answer('97AR_CHV')['rounds'][0]['matches'][0]['winner'], self::answer('97AR_CHV')['official']]);
        $this->assertSame([3, 2], SavedResult::awards(PremiacaoQuery::create()->findPk('97AR_P'))[0]['teams']);
    }

    public function testWithTheSwitchOffOnlyTheFieldIsNew(): void
    {
        $this->save();
        $event = EventoQuery::create()->findPk(self::EVENT);
        foreach (['', 'calculado', 'ofical'] as $value) {
            putenv(SavedResult::SETTING . '=' . $value);
            $answer = ResultadoEndpoint::handle(['evt' => self::EVENT, 'id' => '97AR_REL', 'display' => '1']);
            $calculated = ResultadoEndpoint::forEvento($event, ['id' => '97AR_REL', 'display' => '1']);
            $this->assertSame($calculated->body + ['official' => null], $answer->body);
            $this->assertSame([CachePolicy::EVENT_FINISHED_SECONDS, $calculated->cacheSeconds], [$answer->cacheSeconds, $answer->cacheSeconds]);
        }
    }

    /** The saved texts have everything that the spoilers hide. */
    public function testAnEventOpenedAgainHidesWhatTheSpoilersHide(): void
    {
        $this->sql("UPDATE resultado SET colunas = REPLACE(colunas, '\"header\": \"Pontos\"', '\"header\": \"Pontos\", \"val_spoilers\": \"\\'?\\'\"') WHERE evento_id = ?");
        $this->sql('UPDATE evento SET spoilers = 1 WHERE evento_id = ?');
        $this->save();
        $this->assertSame([2 => 63, 1 => 56, 3 => 49], self::points());
        $this->assertSame(1, self::answer('97AR_CHV')['rounds'][0]['matches'][0]['slots'][1]['seed']);

        $this->sql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?');
        foreach (['97AR_REL', '97AR_SEG'] as $id) {
            $answer = self::answer($id);
            $this->assertSame([true, null], [$answer['spoilers_active'], $answer['official']]);
            $this->assertSame([null], array_values(array_unique(array_column($answer['rows'], 'position'))));
            $this->assertSame(['?'], array_values(array_unique(self::points($id))));
        }
        $bracket = self::answer('97AR_CHV');
        $this->assertSame([true, null, null], [$bracket['spoilers_active'], $bracket['official'], $bracket['rounds'][0]['matches'][0]['slots'][1]['seed']]);
        $this->assertTrue(EventoEndpoint::handle(['evt' => self::EVENT])->body['status']['spoilers_active']);
        $this->assertSame(CachePolicy::EVENT_RUNNING_SECONDS, ResultadoEndpoint::handle(['evt' => self::EVENT, 'id' => '97AR_REL'])->cacheSeconds);
    }

    public function testATableThatWasNotSavedIsCalculatedAndSaysSo(): void
    {
        $this->sql("UPDATE resultado SET evento_id = '26BR' WHERE evento_id = ? AND resultado_id = '97AR_SEG'");
        $this->save();
        $this->sql("UPDATE resultado SET evento_id = ? WHERE resultado_id = '97AR_SEG'");
        $this->assertNull(self::answer('97AR_SEG')['official']);
        $this->assertSame(63, self::points('97AR_SEG')[2]);
        ['exit' => $exit, 'output' => $output] = $this->compare();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('NOT SAVED: tabela/97AR_SEG', $output);
    }

    public function testATextThatDoesNotOpenIsAnErrorAndNeverAnotherNumber(): void
    {
        $this->save();
        $this->sql("UPDATE resultado_oficial_item JOIN resultado_oficial USING (oficial_id) SET corpo = LEFT(corpo, 100) WHERE evento_id = ? AND item_id = '97AR_REL'");
        $reported = null;
        [$status, $cache] = Endpoint::respond(ResultadoEndpoint::PARAMS, 'evt=97AR&id=97AR_REL', '', ResultadoEndpoint::handle(...), static function (\Throwable $error) use (&$reported): void {
            $reported = $error->getMessage();
        });
        $this->assertSame([500, CachePolicy::forError()], [$status, $cache]);
        $this->assertStringContainsString('The saved text of tabela/97AR_REL', (string) $reported);
        $this->assertSame(63, self::points('97AR_SEG')[2], 'the others open');
    }

    public function testAnIdIsStillWrittenAsStoredAndOfTheRightKind(): void
    {
        $this->save();
        foreach (['97AR_rel' => 'not_found', '97AR_ZZZ' => 'not_found', '97AR_CHV' => 'wrong_type'] as $id => $code) {
            [$status, , $json] = Endpoint::respond(ResultadoEndpoint::PARAMS, 'evt=97AR&id=' . $id, '', ResultadoEndpoint::handle(...));
            $this->assertSame([404, $code], [$status, json_decode($json, true)['code']], $id);
        }
    }

    // --- "Corrigido em" ------------------------------------------------------

    public function testOnlyTheTableThatWasCorrectedSaysSo(): void
    {
        $this->save();
        $this->double('97AR_REL');
        $this->save(day: 3);
        $this->assertSame(126, self::points()[2]);
        $this->assertSame([3, null, null], array_map(self::correctedOn(...), ['97AR_REL', '97AR_SEG', '97AR_CHV']));
        $this->assertSame(2, self::answer('97AR_SEG')['official']['version']);
    }

    public function testEndingAgainWithNothingChangedIsNotACorrection(): void
    {
        $this->sql('UPDATE prova SET modificado = "2027-01-01 10:00:00" WHERE evento_id = ?');
        $this->save();
        // Somebody opened the prova and saved it as it was.
        $this->sql('UPDATE prova SET modificado = "2027-01-09 10:00:00" WHERE evento_id = ?');
        $before = self::answer()['prova_state']['updated_at_ms'];
        $this->save(day: 1);
        $this->assertNotSame($before, self::answer()['prova_state']['updated_at_ms'], 'the texts are not the same');
        $this->assertSame([null, null, null], array_map(self::correctedOn(...), ['97AR_REL', '97AR_SEG', '97AR_CHV']));
    }

    public function testALaterVersionThatChangesNothingKeepsTheNoteAndItsDate(): void
    {
        $this->save();
        $this->double('97AR_REL');
        $this->save(day: 3);
        $this->sql('UPDATE prova SET modificado = "2027-01-09 10:00:00" WHERE evento_id = ?');
        $this->save(day: 5);
        $this->assertSame([3, null], [self::correctedOn('97AR_REL'), self::correctedOn('97AR_SEG')]);
        $this->assertSame(['version' => 3, 'saved_at_ms' => self::FIRST + 5 * self::DAY, 'corrected_at_ms' => self::FIRST + 3 * self::DAY], self::answer()['official']);
    }

    public function testGoingBackToTheFirstResultIsACorrection(): void
    {
        $this->save();
        $this->double('97AR_REL');
        $this->save(day: 3);
        $this->double('97AR_REL', '1');
        $this->save(day: 6);
        $this->assertSame(63, self::points()[2]);
        $this->assertSame([6, null], [self::correctedOn('97AR_REL'), self::correctedOn('97AR_SEG')]);
    }

    public function testABracketAndANameAreCorrectedToo(): void
    {
        $this->save();
        $this->sql('UPDATE tournament SET winner = 1 WHERE evento_id = ?');
        $this->save(day: 1);
        $this->assertSame([null, 1], [self::correctedOn('97AR_REL'), self::correctedOn('97AR_CHV')]);
        $this->sql("UPDATE equipe SET equipe = 'NOME CERTO' WHERE evento_id = ? AND equipe_id = 2");
        $this->save(day: 2);
        $this->assertSame([2, 1], [self::correctedOn('97AR_REL'), self::correctedOn('97AR_CHV')]);
    }

    // --- The comparison before the switch ------------------------------------

    /** @return array{exit: int, output: string} */
    private function compare(): array
    {
        return OtherCompetitionEvent::runScript('resultado-oficial.php', ['--public', '--events', self::EVENT]);
    }

    public function testTheComparisonFindsWhatThePublicWouldReadInAnotherWay(): void
    {
        $this->save();
        ['exit' => $exit, 'output' => $output] = $this->compare();
        $this->assertSame(0, $exit, $output);
        // Two for each of the two tables, one for the bracket, and the awards' page and PDF.
        $this->assertStringContainsString('97AR  7 answers: the same', $output);
        $this->assertStringContainsString('The public reads the results saved now', $output);

        $this->sql("UPDATE equipe SET equipe = 'OUTRO NOME' WHERE evento_id = ? AND equipe_id = 2");
        ['exit' => $exit, 'output' => $output] = $this->compare();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('text        tabela/97AR_REL  car 2, name: "EQUIPE TESTE 2" -> "OUTRO NOME"', $output);
        $this->assertStringContainsString('premiacao/97AR_P  category 1, car 2, "Equipe"', $output);

        // Not in any list of differences, and still another text.
        $this->sql("UPDATE equipe SET equipe = 'EQUIPE TESTE 2' WHERE evento_id = ? AND equipe_id = 2");
        $this->sql('UPDATE prova SET modificado = "2027-01-09 10:00:00" WHERE evento_id = ?');
        $output = $this->compare()['output'];
        $this->assertStringContainsString('tabela/97AR_REL  the text of an answer differs (table): ', $output);
        $this->assertMatchesRegularExpression('/"updated_at_ms":(null|\d+).* -> .*"updated_at_ms":1799499600000/', $output, 'and says where');
    }

    public function testADifferenceThatWasKnownWhenItWasLoadedIsMarked(): void
    {
        $items = FrozenView::of(static fn(): array => Picture::of(self::EVENT)->items);
        $this->double('97AR_REL');
        FrozenView::of(static function () use ($items): void {
            $stored = (new EventComparison(self::EVENT, $items))->stored;
            OfficialResults::forApp()->add(self::EVENT, VersionKind::Loaded, 'zz_test', 'registro da v6.1', $items, self::FIRST, warnings: KnownDifferences::toWarnings($stored, []));
        });
        ['exit' => $exit, 'output' => $output] = $this->compare();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Known since it was saved', $output);
        $this->assertStringContainsString('car 2, "Pontos": 63 -> 126', $output);
    }

    public function testTheComparisonLeavesAnOpenEventAlone(): void
    {
        $this->save();
        $this->sql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?');
        ['exit' => $exit, 'output' => $output] = $this->compare();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('open again', $output);
    }
}
