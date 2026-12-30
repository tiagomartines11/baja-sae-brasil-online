<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Evento\EventDeletion;
use Baja\Model\EquipeQuery;
use Baja\Model\EventoQuery;
use Baja\Model\Map\EquipeTableMap;
use Baja\Model\PremiacaoQuery;
use Baja\Model\UserQuery;
use Baja\Premiacao\Renderer;
use Baja\Premiacao\Resolver;
use Baja\ResultadoOficial\DifferenceKind;
use Baja\ResultadoOficial\EventCheck;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\Reader;
use Baja\ResultadoOficial\VersionKind;
use Baja\Tests\Support\OtherCompetitionEvent;
use Baja\Tests\Support\WritableTestDatabase;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Propel;

/**
 * One small made-up event, 97AR (OtherCompetitionEvent), ended and saved:
 * then something changes, and the check must say what, and how much it matters.
 *
 * The event: NOTA of cars 1, 2 and 3 is 80, 90 and 70; RELPTS is NOTA * 0.7,
 * 56, 63 and 49; the table 97AR_REL shows it. Here it also has an awards list
 * with the first two of that table.
 */
final class OneEventTest extends TestCase
{
    private const EVENT = OtherCompetitionEvent::EVENT;
    private const TABLE = 'tabela/97AR_REL';

    private PDO $db;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant);
        }
        $this->db = WritableTestDatabase::separatePdo();
        $this->removeEvent();
        $loaded = OtherCompetitionEvent::load();
        $this->assertInstanceOf(PDO::class, $loaded);
        $this->sql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?');
        $this->sql(
            "INSERT INTO premiacao (premiacao_id, evento_id, nome, categorias, status) VALUES ('97AR_P', ?, 'Premiação', ?, 1)",
            [json_encode(['categorias' => [['titulo' => 'Relatório', 'modo' => 'result_top', 'resultado_id' => '97AR_REL', 'top_n' => 2]]])]
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            Propel::disableInstancePooling();
            $this->removeEvent();
        }
    }

    private function removeEvent(): void
    {
        $this->sql('DELETE FROM resultado_oficial WHERE evento_id = ?');
        OtherCompetitionEvent::remove($this->db);
    }

    /** The first "?" is the event, unless it says otherwise. */
    private function sql(string $sql, array $more = []): void
    {
        $this->db->prepare($sql)->execute([self::EVENT, ...$more]);
    }

    private function save(VersionKind $kind = VersionKind::Finished): int
    {
        return FrozenView::of(static fn(): int => OfficialResults::forApp()->add(self::EVENT, $kind, 'zz_test', 'calculado', Picture::of(self::EVENT)->items, 1_800_000_000_000));
    }

    /** @return array{int, string} exit code and what it says */
    private function check(): array
    {
        $run = OtherCompetitionEvent::runScript('resultado-oficial.php', ['--check', '--events', self::EVENT]);
        return [$run['exit'], $run['output']];
    }

    // --- The check ---------------------------------------------------------

    public function testNothingChanged(): void
    {
        $this->save();
        [$exit, $output] = $this->check();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('97AR  version 1: the same', $output);
        $this->assertStringNotContainsString('->', $output);
    }

    public function testAChangedScoreIsFoundInTheTableAndInTheAwards(): void
    {
        $this->save();
        $this->sql("UPDATE input SET dados = '{\"NOTA\": 100}', pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        [$exit, $output] = $this->check();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('The event, or how its tables are made, changed', $output);
        $this->assertStringContainsString(self::TABLE . '  car 3, position: 3 -> 1', $output);
        $this->assertStringContainsString(self::TABLE . '  car 3, "Pontos": 49 -> 70', $output);
        $this->assertStringContainsString('premiacao/97AR_P  category 1, winners: [2,1] -> [3,2]', $output);
        $this->assertStringNotContainsString('Another calculation', $output, 'It is all known already.');
    }

    public function testAChangedConfigurationIsFound(): void
    {
        $this->save();
        $this->sql("UPDATE resultado SET colunas = REPLACE(colunas, 'ROUND(\$RELPTS,2)', 'ROUND(\$RELPTS * 2,2)') WHERE evento_id = ?");
        [$exit, $output] = $this->check();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString(self::TABLE . '  car 2, "Pontos": 63 -> 126', $output);
    }

    /** The points in the database are the published ones, and only a new calculation gives others: in the table AND in the awards, which are worked out again. */
    public function testPointsThatTheFormulaDoesNotGiveAnyMore(): void
    {
        $this->save();
        $this->sql("UPDATE prova SET params = REPLACE(params, '\$NOTA * 0.7', '100 - \$NOTA') WHERE evento_id = ?");
        [$exit, $output] = $this->check();
        $this->assertSame(1, $exit, $output);
        $this->assertStringNotContainsString('The event, or how its tables are made, changed', $output);
        $this->assertStringContainsString('Another calculation gives something else', $output);
        $this->assertStringContainsString(self::TABLE . '  car 3, position: 3 -> 1', $output);
        $this->assertStringContainsString('premiacao/97AR_P  category 1, winners: [2,1] -> [3,1]', $output);
    }

    public function testEmptyInPlaceOfZeroIsToldAndIsNotAnError(): void
    {
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 0}' WHERE evento_id = ? AND equipe_id = 3");
        // Not the ranked column: there, an empty cell also takes the position.
        $this->sql("UPDATE resultado SET colunas = '{\"colunas\": [{\"val\": \"EquipeNum\", \"header\": \"#\"}, {\"val\": \"\$RELPTS\", \"header\": \"Pontos\"}]}' WHERE evento_id = ?");
        $this->sql('DELETE FROM premiacao WHERE evento_id = ?');
        $this->save();
        $this->sql("UPDATE input SET dados = '{}', pontos = '{\"RELPTS\": null}' WHERE evento_id = ? AND equipe_id = 3");
        $this->sql("UPDATE prova SET params = REPLACE(params, 'ROUND(\$NOTA * 0.7, 2)', 'isset(\$NOTA) && \$NOTA ? ROUND(\$NOTA * 0.7, 2) : null') WHERE evento_id = ?");
        [$exit, $output] = $this->check();
        $this->assertStringContainsString('empty or 0  ' . self::TABLE . '  car 3, "Pontos": 0 -> empty', $output);
        $this->assertSame(0, $exit, $output);
    }

    public function testANewNameOfATeamIsToldAndIsNotAnError(): void
    {
        $this->save();
        $this->sql("UPDATE equipe SET equipe = 'NOVO NOME' WHERE evento_id = ? AND equipe_id = 2");
        [$exit, $output] = $this->check();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('car 2, name: "EQUIPE TESTE 2" -> "NOVO NOME"', $output);
    }

    public function testAFormulaThatEndsPhpIsToldWithWhatWasFoundBefore(): void
    {
        $this->save();
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        // A nested ternary without parentheses: PHP 8 does not compile it.
        $this->sql("UPDATE prova SET params = REPLACE(params, 'ROUND(\$NOTA * 0.7, 2)', '1 ? 2 : 3 ? 4 : 5') WHERE evento_id = ?");
        // Only as PHP code: the safe engine, the default, refuses it and goes on.
        putenv('FORMULA_ENGINE=eval');
        try {
            [$exit, $output] = $this->check();
        } finally {
            putenv('FORMULA_ENGINE');
        }
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Could not be checked to the end', $output);
        $this->assertStringContainsString('car 3, "Pontos": 49 -> 70', $output);
    }

    /** @return array<string, array{string, string}> */
    public static function alterations(): array
    {
        $item = 'UPDATE resultado_oficial_item JOIN resultado_oficial USING (oficial_id) SET ';
        $newText = "corpo = REPLACE(corpo, '\"raw\":49', '\"raw\":94')";
        return [
            'a text' => [$item . $newText . " WHERE evento_id = ? AND item_id = '97AR_REL'", 'version 1: the text of ' . self::TABLE],
            'a text cut short' => [$item . "corpo = LEFT(corpo, 100) WHERE evento_id = ? AND item_id = '97AR_REL'", 'version 1: the text of ' . self::TABLE],
            'a text and its fingerprint' => [$item . $newText . ", sha256 = SHA2(corpo, 256) WHERE evento_id = ? AND item_id = '97AR_REL'", 'version 1: it, one of its texts'],
            'a text taken away' => ['DELETE i FROM resultado_oficial_item i JOIN resultado_oficial USING (oficial_id) WHERE evento_id = ? AND i.tipo = "premiacao"', 'version 1: it, one of its texts'],
            'who saved it' => ["UPDATE resultado_oficial SET usuario = 'outro' WHERE evento_id = ? AND versao = 1", 'version 1: it, one of its texts'],
            'a placing' => ['UPDATE resultado_oficial_linha SET posicao = 1 WHERE evento_id = ? AND equipe_id = 3', 'version 1: the placings'],
            'an old version taken away' => ['DELETE FROM resultado_oficial WHERE evento_id = ? AND versao = 1', 'version 1 is missing'],
        ];
    }

    #[DataProvider('alterations')]
    public function testAnAlteredCopyIsFound(string $sql, string $message): void
    {
        $this->save();
        $this->assertSame(2, $this->save(VersionKind::Corrected));
        $this->assertSame([], OfficialResults::forApp()->alterations(self::EVENT));
        $this->sql($sql);
        [$exit, $output] = $this->check();
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('ALTERED: ' . $message, $output);
    }

    public function testAnEventOpenAgainAndAResultOfAnotherSystemAreNotCompared(): void
    {
        $this->save(VersionKind::Imported);
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        [$exit, $output] = $this->check();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Another system worked it out', $output);

        $this->save(VersionKind::Corrected);
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 71}' WHERE evento_id = ? AND equipe_id = 3");
        $this->assertSame(1, $this->check()[0]);
        $this->sql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?');
        [$exit, $output] = $this->check();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('open again', $output);
    }

    public function testAFinishedEventWithoutACopyIsListedAndOneWithoutResultsIsCounted(): void
    {
        [$exit, $output] = $this->check();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('1 finished, with results and no official one: 97AR', $output);
        $this->sql('DELETE FROM resultado WHERE evento_id = ?');
        $this->sql('DELETE FROM premiacao WHERE evento_id = ?');
        $this->assertStringContainsString('1 finished, without results', $this->check()[1]);
    }

    public function testTheCheckWritesNothing(): void
    {
        $this->save();
        $this->sql("UPDATE input SET dados = '{\"NOTA\": 100}' WHERE evento_id = ? AND equipe_id = 3");
        $tables = $this->db->query("SELECT CONCAT('`', TABLE_NAME, '`') FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        $sums = fn(): array => $this->db->query('CHECKSUM TABLE ' . implode(', ', $tables))->fetchAll(PDO::FETCH_KEY_PAIR);
        $before = $sums();
        $this->assertSame(1, $this->check()[0]);
        $this->assertSame($before, $sums());
    }

    public function testWrongUse(): void
    {
        foreach ([[], ['--save'], ['--check', '--events', '97ZZ'], ['--check', '--events', 'nada'], ['--check', '--jobs', '0']] as $arguments) {
            $this->assertSame(2, OtherCompetitionEvent::runScript('resultado-oficial.php', $arguments)['exit'], implode(' ', $arguments));
        }
    }

    // --- The picture and the instant ---------------------------------------

    public function testWhatWasInMemoryNeverReachesTheCopy(): void
    {
        Propel::enableInstancePooling();
        EquipeTableMap::clearInstancePool();
        $changed = EquipeQuery::create()->findPk([self::EVENT, 1]);
        $changed->setEquipe('ONLY IN MEMORY');
        $this->assertSame($changed, EquipeQuery::create()->findPk([self::EVENT, 1]), 'Propel gives the same object back');

        $items = FrozenView::of(static fn(): array => Picture::of(self::EVENT)->items);
        $this->assertStringContainsString('EQUIPE TESTE 1', $items[self::TABLE]->text);
        $this->assertStringNotContainsString('ONLY IN MEMORY', implode('', array_column($items, 'text')));
        $this->assertStringContainsString('EQUIPE TESTE 1', $items['premiacao/97AR_P']->text);
    }

    /** In JSON a team's name is a string like the cells that hold HTML. The page must still escape it. */
    public function testATeamWhoseNameHasHtmlIsDrawnTheSameFromTheSavedText(): void
    {
        $this->sql("UPDATE equipe SET equipe = '<b>Equipe</b> & <script>1</script>', escola = '<i>Escola</i>', estado = '<u' WHERE evento_id = ? AND equipe_id = 2");
        // The name under another header, and a score that is meant to be HTML.
        $columns = ['pos' => 'Pontos', 'colunas' => [
            ['val' => 'EquipeNum', 'header' => '#'],
            ['val' => 'Equipe', 'header' => 'Nome'],
            ['val' => '"<b>" . $RELPTS . "</b>"', 'header' => 'Nota'],
            ['val' => '$RELPTS', 'header' => 'Pontos'],
        ]];
        $awards = ['categorias' => [
            ['titulo' => 'Relatório', 'modo' => 'result_top', 'resultado_id' => '97AR_REL', 'top_n' => 2, 'mostrar' => ['Pos', '#', 'Nome', 'Escola', 'UF', 'Nota']],
            ['titulo' => 'Escolhida', 'modo' => 'manual', 'manual_team_ids' => [2]],
        ]];
        $this->db->prepare('UPDATE resultado SET colunas = ? WHERE evento_id = ?')->execute([json_encode($columns), self::EVENT]);
        $this->db->prepare('UPDATE premiacao SET categorias = ? WHERE evento_id = ?')->execute([json_encode($awards), self::EVENT]);
        $saved = Reader::awards(FrozenView::of(static fn(): array => Picture::of(self::EVENT)->items)['premiacao/97AR_P']);
        Resolver::forget();
        $now = Resolver::resolve(PremiacaoQuery::create()->findPk('97AR_P'));
        $this->assertEquals($now, $saved);
        foreach (['screen', 'pdf'] as $variant) {
            $html = Renderer::renderCategoryTables($saved, $variant);
            $this->assertSame(Renderer::renderCategoryTables($now, $variant), $html);
            // Once in each category.
            $this->assertSame(2, substr_count($html, '<td>&lt;b&gt;Equipe&lt;/b&gt; &amp; &lt;script&gt;1&lt;/script&gt;</td>'), $html);
            $this->assertStringContainsString('<td>&lt;i&gt;Escola&lt;/i&gt;</td>', $html);
            $this->assertStringContainsString('<td><b>63</b></td>', $html);
            $this->assertStringNotContainsString('<script>', $html);
        }
    }

    public function testAJudgeWhoSavesMeanwhileDoesNotChangeTheCopy(): void
    {
        $items = FrozenView::of(function (): array {
            $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 99}' WHERE evento_id = ? AND equipe_id = 3"); // on another connection, not refused and not waiting
            return Picture::of(self::EVENT)->items;
        });
        $this->assertSame([2, 1, 3], array_column(array_column(Reader::table($items[self::TABLE], false)['rows'], 'team'), 'number'));
        $after = FrozenView::of(static fn(): array => Picture::of(self::EVENT)->items);
        $this->assertSame([3, 2, 1], array_column(array_column(Reader::table($after[self::TABLE], false)['rows'], 'team'), 'number'));
    }

    /** Before the end, as when it is saved: what the spoilers hide is in the copy, and the event is as it was. */
    public function testSpoilersAreInTheCopy(): void
    {
        $this->sql('UPDATE evento SET finalizado = 0, spoilers = 1, ativo = 1 WHERE evento_id = ?');
        $this->sql("UPDATE resultado SET colunas = REPLACE(colunas, '\"header\": \"Pontos\"', '\"header\": \"Pontos\", \"val_spoilers\": \"?\"') WHERE evento_id = ?");
        $table = Reader::table(FrozenView::of(static fn(): array => Picture::of(self::EVENT)->items)[self::TABLE], false);
        $this->assertFalse($table['spoilers_active']);
        $this->assertSame(63, $table['rows'][0]['cells'][3]['raw']);
        $this->assertSame('0', (string) $this->db->query("SELECT finalizado FROM evento WHERE evento_id = '97AR'")->fetchColumn());
    }

    // --- Saving ------------------------------------------------------------

    public function testAVersionIsReadBackAsItWasSaved(): void
    {
        $items = FrozenView::of(static function (): array {
            $items = Picture::of(self::EVENT)->items;
            OfficialResults::forApp()->add(self::EVENT, VersionKind::Finished, 'zz_test', 'calculado', $items, 1_800_000_000_123, 'Um motivo com acentuação', ['Aviso “um”'], 'v7.1', 'safe');
            return $items;
        });
        $version = OfficialResults::forApp()->latest(self::EVENT);
        $this->assertSame(
            [1, VersionKind::Finished, 'zz_test', 'Um motivo com acentuação', 'calculado', 1_800_000_000_123, 'v7.1', 'safe', ['Aviso “um”']],
            [$version->number, $version->kind, $version->user, $version->reason, $version->origin, $version->savedAtMs, $version->codeVersion, $version->formulaEngine, $version->warnings]
        );
        $this->assertEqualsCanonicalizing(array_keys($items), array_keys($version->items));
        foreach ($items as $key => $item) {
            $this->assertEquals($item, $version->items[$key]);
        }
        $this->assertSame([], OfficialResults::forApp()->alterations(self::EVENT));
        $this->assertNull(OfficialResults::forApp()->latest('26BR'));
    }

    public function testAVersionIsSavedWholeOrNotAtAll(): void
    {
        $items = FrozenView::of(static fn(): array => Picture::of(self::EVENT)->items);
        try {
            OfficialResults::forApp()->add(self::EVENT, VersionKind::Finished, 'zz_test', 'calculado', $items, 1);
            $this->fail('Outside a transaction');
        } catch (LogicException) {
        }
        try {
            FrozenView::of(static function () use ($items): void {
                OfficialResults::forApp()->add(self::EVENT, VersionKind::Finished, 'zz_test', 'calculado', $items, 1);
                throw new \RuntimeException('something else failed');
            });
        } catch (\RuntimeException) {
        }
        $this->assertNull(OfficialResults::forApp()->latest(self::EVENT));
    }

    public function testDeletingAnEventDeletesItsVersions(): void
    {
        $this->save();
        $author = (int) UserQuery::create()->findOne()->getUserId();
        EventDeletion::ofAny(EventoQuery::create()->findPk(self::EVENT), $author);
        $this->assertNull(EventoQuery::create()->findPk(self::EVENT));
        foreach (['resultado_oficial', 'resultado_oficial_linha'] as $table) {
            $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM $table WHERE evento_id = '97AR'")->fetchColumn());
        }
    }

    public function testTheCheckOfOneEventSaysWhatItSaw(): void
    {
        $this->save();
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        $check = new EventCheck(self::EVENT);
        $check->run();
        $this->assertNull($check->error);
        $this->assertTrue($check->failed());
        $this->assertContains(DifferenceKind::Result, array_column($check->stored, 'kind'));
        // What is typed still gives the published points.
        $this->assertSame([], $check->recalculated);
    }
}
