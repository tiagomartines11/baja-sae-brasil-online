<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\Lookup;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Model\PremiacaoQuery;
use Baja\Premiacao\Renderer;
use Baja\Premiacao\Resolver;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\Reader;
use Baja\ResultadoOficial\Version;
use Baja\ResultadoOficial\VersionKind;
use Baja\Tests\Support\MadeUpRecord;
use Baja\Tests\Support\OtherCompetitionEvent;
use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Loading the old events from a record of v6.1, here a made-up one: the events
 * of the dev seed, and the small event 97AR (see OneEventTest), which changes
 * after its record was made.
 */
final class LoadingTest extends TestCase
{
    private const EVENT = OtherCompetitionEvent::EVENT;
    private const TABLE_FILE = 'api/97AR.97AR_REL.json';

    private PDO $db;
    private ?MadeUpRecord $record = null;

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant);
        }
        $this->db = WritableTestDatabase::separatePdo();
        if ((int) $this->db->query("SELECT COUNT(*) FROM resultado_oficial WHERE evento_id <> '97AR'")->fetchColumn() !== 0) {
            self::fail('This database has official results, and this test would delete them. Run it on a fresh copy.');
        }
        $this->sql('DELETE FROM resultado_oficial WHERE evento_id = ?');
        $this->assertInstanceOf(PDO::class, OtherCompetitionEvent::load());
        $this->sql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?');
        $this->sql(
            "INSERT INTO premiacao (premiacao_id, evento_id, nome, categorias, status) VALUES ('97AR_P', ?, 'Premiação', ?, 1)",
            [json_encode(['categorias' => [
                ['titulo' => 'Relatório', 'modo' => 'result_top', 'resultado_id' => '97AR_REL', 'top_n' => 2],
                ['titulo' => 'Sem número', 'modo' => 'result_top', 'resultado_id' => '97AR_REL', 'top_n' => 1, 'mostrar' => ['Equipe', 'Pontos']],
            ]])]
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec('DELETE FROM resultado_oficial');
            OtherCompetitionEvent::remove($this->db);
        }
        $this->record?->remove();
    }

    private function sql(string $sql, array $more = []): void
    {
        $this->db->prepare($sql)->execute([self::EVENT, ...$more]);
    }

    /** @return array{int, string} exit code and what it says */
    private function load(string ...$options): array
    {
        $run = OtherCompetitionEvent::runScript('resultado-oficial-carregar.php', ['--record', $this->record->folder, ...$options]);
        return [$run['exit'], $run['output']];
    }

    private static function official(string $eventId = self::EVENT): ?Version
    {
        return OfficialResults::forApp()->latest($eventId);
    }

    // --- The events of the seed ----------------------------------------------

    public function testAllTheEventsOfTheSeed(): void
    {
        $events = $this->db->query("SELECT evento_id FROM evento WHERE finalizado = 1 AND evento_id <> '97AR' ORDER BY evento_id")->fetchAll(PDO::FETCH_COLUMN);
        $this->record = MadeUpRecord::of($events);

        [$exit, $trial] = $this->load('--jobs', '8');
        $this->assertSame(0, $exit, $trial);
        $this->assertStringContainsString('A TRIAL: nothing is saved', $trial);
        $this->assertStringContainsString('result      tabela/24NE_SUS  car 1, "Pontos": 50 -> 0', $trial);
        $this->assertStringNotContainsString('The app shows now', $trial, 'Nothing changed since the record.');
        $this->assertStringContainsString('not in the record or not finished in it, 1: 97AR', $trial);
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM resultado_oficial')->fetchColumn());

        // Many at once: none waits for another.
        [$exit, $output] = $this->load('--jobs', '8', '--apply');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Loaded now, ' . count($events) . ':', $output);
        foreach ($events as $event) {
            $version = self::official($event);
            $this->assertSame([VersionKind::Loaded, 'registro da v6.1', 'v6.1', 'eval'], [$version->kind, $version->origin, $version->codeVersion, $version->formulaEngine]);
            $this->assertSame([], OfficialResults::forApp()->alterations($event));
            foreach ($version->items as $item) {
                if ($item->kind === ItemKind::Table) {
                    $this->assertSame(Endpoint::encode(ResultadoEndpoint::forEvento(Lookup::evento($event), ['id' => $item->id, 'display' => '1'])->body), $item->text, $item->id);
                }
            }
            $now = FrozenView::of(static fn(): Picture => Picture::of($event));
            foreach ($version->items as $key => $item) {
                $this->assertSame($now->items[$key]->text, $item->text, $key);
            }
        }

        // The differences there were when it was loaded are no news.
        $check = OtherCompetitionEvent::runScript('resultado-oficial.php', ['--check', '--jobs', '4']);
        $this->assertSame(0, $check['exit'], $check['output']);
        $this->assertMatchesRegularExpression('/24NE  version 1: the same\n  \d+ differences known since it was loaded/', $check['output']);

        [$exit, $output] = $this->load('--apply');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Already had an official result, left alone, ' . count($events), $output);
        $this->assertSame(count($events), (int) $this->db->query('SELECT COUNT(*) FROM resultado_oficial')->fetchColumn());
    }

    // --- One event, changed after its record ---------------------------------

    public function testWhatTheRecordShowsIsLoadedAndANewCalculationIsOnlyTold(): void
    {
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->sql("UPDATE prova SET params = REPLACE(params, '\$NOTA * 0.7', '100 - \$NOTA') WHERE evento_id = ?");
        [$exit, $output] = $this->load('--apply');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('A new calculation would give', $output);
        $this->assertStringContainsString('car 3, "Pontos": 49 -> 30', $output);
        $this->assertSame(63, Reader::table(self::official()->items['tabela/97AR_REL'], false)['rows'][0]['cells'][3]['raw']);

        $check = static fn(): array => OtherCompetitionEvent::runScript('resultado-oficial.php', ['--check', '--events', self::EVENT]);
        $this->assertSame(0, $check()['exit']);
        // Another one is news.
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 99}' WHERE evento_id = ? AND equipe_id = 1");
        $this->assertSame(1, $check()['exit']);
        $this->assertStringContainsString('car 1, "Pontos": 56 -> 99', $check()['output']);
    }

    public function testAnEventThatShowsSomethingElseNowIsLoadedOnlyWhenAccepted(): void
    {
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->sql("UPDATE input SET dados = '{\"NOTA\": 100}', pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        [$exit, $output] = $this->load('--apply');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('97AR  NOT LOADED: The app shows something else than the record.', $output);
        $this->assertStringContainsString('car 3, "Pontos": 49 -> 70', $output);
        $this->assertNull(self::official());

        [$exit, $output] = $this->load('--apply', '--accept', self::EVENT);
        $this->assertSame(0, $exit, $output);
        $table = Reader::table(self::official()->items['tabela/97AR_REL'], false);
        $this->assertSame([2, 1, 3], array_column(array_column($table['rows'], 'team'), 'number'));
        $this->assertSame([[2, 1], [2]], array_column(Reader::awards(self::official()->items['premiacao/97AR_P']), 'teams'));
    }

    /** The record does not say which cells are text. Taken as HTML, a team's name would run in the page of the awards. */
    public function testATeamWhoseNameHasHtmlIsDrawnTheSameFromTheRecord(): void
    {
        $this->sql("UPDATE equipe SET equipe = '<b>Equipe</b> & <script>1</script>', escola = '<i>Escola</i>' WHERE evento_id = ? AND equipe_id = 2");
        $columns = ['pos' => 'Pontos', 'colunas' => [
            ['val' => 'EquipeNum', 'header' => '#'],
            ['val' => 'Equipe', 'header' => 'Nome'],
            // A formula with the name of a team's column: HTML, as in any other.
            ['val' => '"<u>SP</u>"', 'header' => 'UF'],
            ['val' => '"<b>" . $RELPTS . "</b>"', 'header' => 'Nota'],
            ['val' => '$RELPTS', 'header' => 'Pontos'],
        ]];
        $awards = ['categorias' => [
            ['titulo' => 'Relatório', 'modo' => 'result_top', 'resultado_id' => '97AR_REL', 'top_n' => 2, 'mostrar' => ['Pos', '#', 'Nome', 'Equipe', 'Escola', 'UF', 'Nota']],
            ['titulo' => 'Escolhida', 'modo' => 'manual', 'manual_team_ids' => [2]],
            ['titulo' => 'Ninguém', 'modo' => 'manual', 'manual_team_ids' => []],
        ]];
        $this->db->prepare('UPDATE resultado SET colunas = ? WHERE evento_id = ?')->execute([json_encode($columns), self::EVENT]);
        $this->db->prepare('UPDATE premiacao SET categorias = ? WHERE evento_id = ?')->execute([json_encode($awards), self::EVENT]);
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->assertStringNotContainsString('plain', $this->record->read('paginas/97AR/premiacao.97AR_P.json'));
        [$exit, $output] = $this->load('--apply');
        $this->assertSame(0, $exit, $output);

        $item = self::official()->items['premiacao/97AR_P'];
        $this->assertSame([['Nome', 'Equipe', 'Escola'], ['Equipe', 'UF'], []], array_column($item->body()['categories'], 'plain_text'));
        FrozenView::forget();
        $now = Resolver::resolve(PremiacaoQuery::create()->findPk('97AR_P'));
        $html = Renderer::renderCategoryTables(Reader::awards($item));
        $this->assertSame(Renderer::renderCategoryTables($now), $html);
        $this->assertStringContainsString('<td>&lt;b&gt;Equipe&lt;/b&gt; &amp; &lt;script&gt;1&lt;/script&gt;</td>', $html);
        $this->assertStringContainsString('<td><u>SP</u></td>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testATwoTimesRunCommandMakesOneVersion(): void
    {
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->assertSame(0, $this->load('--apply')[0]);
        $before = self::official();
        $this->sql("UPDATE input SET pontos = '{\"RELPTS\": 70}' WHERE evento_id = ? AND equipe_id = 3");
        [$exit, $output] = $this->load('--apply', '--accept', self::EVENT);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('97AR  already loaded', $output);
        $this->assertEquals($before, self::official());
    }

    /** @return array<string, array{callable(MadeUpRecord): void, string}> */
    public static function brokenTexts(): array
    {
        $change = static fn(callable $change): callable => static function (MadeUpRecord $record) use ($change): void {
            $record->write(self::TABLE_FILE, json_encode($change(json_decode($record->read(self::TABLE_FILE), true))));
        };
        return [
            'half a file' => [static fn(MadeUpRecord $record) => $record->write(self::TABLE_FILE, substr($record->read(self::TABLE_FILE), 0, 200)), self::TABLE_FILE . ' does not open in format 1: it is not JSON'],
            'without a field' => [$change(static fn(array $body): array => array_diff_key($body, ['ranking' => 0])), self::TABLE_FILE . ' does not open in format 1: the table has no ranking'],
            'with one more' => [$change(static fn(array $body): array => $body + ['novo' => 1]), 'has a field that format 1 does not: novo'],
            'without the shown texts' => [$change(static function (array $body): array {
                unset($body['rows'][1]['cells'][0]['display']);
                return $body;
            }), self::TABLE_FILE . ' does not open in format 1: a cell of row 2 has no display'],
            'of another event' => [$change(static fn(array $body): array => ['event_id' => '26BR'] + $body), 'it is not of 97AR, 97AR_REL'],
            'missing' => [static fn(MadeUpRecord $record) => $record->delete(self::TABLE_FILE), self::TABLE_FILE . ' is missing'],
            'an awards list' => [static fn(MadeUpRecord $record) => $record->write('paginas/97AR/premiacao.97AR_P.json', '{"premiacao": "97AR_P", "evento": "97AR", "categorias": [{}]}'), 'premiacao.97AR_P.json does not open in format 1: category 1 has no config'],
        ];
    }

    #[DataProvider('brokenTexts')]
    public function testATextThatDoesNotOpenStopsEverythingAndIsNamed(callable $break, string $message): void
    {
        // 23NE is fine, and comes first.
        $this->record = MadeUpRecord::of(['23NE', self::EVENT]);
        $break($this->record);
        [$exit, $output] = $this->load('--apply');
        $this->assertSame(2, $exit, $output);
        $this->assertStringContainsString('STOPPED, nothing was loaded', $output);
        $this->assertStringContainsString($message, $output);
        $this->assertNull(self::official('23NE'));
        $this->assertNull(self::official());
    }

    public function testWhatIsNotLoadedAndWhy(): void
    {
        // Open in the record: its own page ends it.
        $this->sql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?');
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->sql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?');
        [$exit, $output] = $this->load('--apply');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Not finished in the record: they are finished on their page, 1: 97AR', $output);
        $this->record->remove();

        // Open now.
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->sql('UPDATE evento SET finalizado = 0 WHERE evento_id = ?');
        [$exit, $output] = $this->load('--apply');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('It was finished in the record, and is open now.', $output);
        $this->sql('UPDATE evento SET finalizado = 1 WHERE evento_id = ?');

        // A formula that ends PHP, which only the eval engine tries.
        $this->sql("UPDATE prova SET params = REPLACE(params, 'ROUND(\$NOTA * 0.7, 2)', '1 ? 2 : 3 ? 4 : 5') WHERE evento_id = ?");
        [$exit, $output] = self::withEval(fn(): array => $this->load('--apply', '--accept', self::EVENT));
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('97AR  NOT LOADED: ', $output);
        $this->assertNull(self::official());
    }

    public function testItSaysWhichEngineEachSideUsed(): void
    {
        $this->record = MadeUpRecord::of([self::EVENT]);
        $this->assertStringContainsString('the record was made with "eval" (v6.1); the app calculates now with "safe"', $this->load()[1]);
        $output = self::withEval(fn(): array => $this->load())[1];
        $this->assertStringContainsString('the record was made with "eval" (v6.1); the app calculates now with "eval"', $output);
    }

    /** What the command says when .env asks for the old engine. */
    private static function withEval(callable $run): array
    {
        putenv('FORMULA_ENGINE=eval');
        try {
            return $run();
        } finally {
            putenv('FORMULA_ENGINE');
        }
    }

    /** One event gets its first version while another's is being saved. */
    public function testSavingAnEventDoesNotMakeAnotherWait(): void
    {
        $this->record = MadeUpRecord::of(['23NE']);
        [$exit, $output] = FrozenView::of(function (): array {
            OfficialResults::forApp()->add(self::EVENT, VersionKind::Finished, 'zz_test', 'calculado', Picture::of(self::EVENT)->items, 1);
            return $this->load('--apply');
        });
        $this->assertSame(0, $exit, $output);
        $this->assertNotNull(self::official('23NE'));
        $this->assertNotNull(self::official());
    }

    public function testWrongUse(): void
    {
        $this->record = MadeUpRecord::of([self::EVENT]);
        foreach ([['--events', '26BR'], ['--accept', 'nada'], ['--save']] as $options) {
            $this->assertSame(2, $this->load(...$options)[0], implode(' ', $options));
        }
        $this->assertSame(2, OtherCompetitionEvent::runScript('resultado-oficial-carregar.php', ['--apply'])['exit']);
        $this->assertSame(2, OtherCompetitionEvent::runScript('resultado-oficial-carregar.php', ['--record', '/nada'])['exit']);
    }
}
