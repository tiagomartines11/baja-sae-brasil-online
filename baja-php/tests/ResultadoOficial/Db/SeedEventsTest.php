<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\Response;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Api\Resultados\TorneioEndpoint;
use Baja\Model\PremiacaoQuery;
use Baja\Premiacao\Renderer;
use Baja\Premiacao\Resolver;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultadoOficial\Item;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\OfficialResults;
use Baja\ResultadoOficial\Picture;
use Baja\ResultadoOficial\Reader;
use Baja\ResultadoOficial\VersionKind;
use Baja\Tests\Support\OtherCompetitionEvent;
use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Every finished event of the dev seed gets a version 1, and with those:
 * what is saved is what the API answers, and what the check says of it.
 * The versions are deleted at the end.
 */
final class SeedEventsTest extends TestCase
{
    /** @var list<string> */
    private static array $events = [];
    private static bool $saved = false;

    public static function setUpBeforeClass(): void
    {
        if (WritableTestDatabase::whyUnavailable() !== null) {
            return;
        }
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant);
        }
        $con = WritableTestDatabase::propel();
        if ((int) $con->query('SELECT COUNT(*) FROM resultado_oficial')->fetchColumn() !== 0) {
            self::fail('This database has official results, and this test would delete them. Run it on a fresh copy.');
        }
        self::$saved = true;
        foreach ($con->query('SELECT evento_id FROM evento WHERE finalizado = 1 ORDER BY evento_id')->fetchAll(PDO::FETCH_COLUMN) as $eventId) {
            if (Picture::hasResults($eventId)) {
                self::$events[] = $eventId;
                FrozenView::of(static fn(): int => OfficialResults::forApp()
                    ->add($eventId, VersionKind::Loaded, 'zz_test', 'calculado', Picture::of($eventId)->items, 1_800_000_000_000));
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$saved) {
            WritableTestDatabase::propel()->exec('DELETE FROM resultado_oficial');
        }
        [self::$events, self::$saved] = [[], false];
    }

    protected function setUp(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
    }

    /** @return iterable<string, Item> every saved item of the kind, by event and key */
    private static function items(ItemKind $kind): iterable
    {
        foreach (self::$events as $eventId) {
            foreach (OfficialResults::forApp()->latest($eventId)->items as $key => $item) {
                if ($item->kind === $kind) {
                    yield $eventId . ' ' . $key => $item;
                }
            }
        }
    }

    /** An answer as text, after a look at where it says it comes from. @param ?Item $item null for a calculated one */
    private static function answer(Response $response, ?Item $item = null): string
    {
        $body = $response->body;
        self::assertSame($item === null ? null : ['version' => 1, 'saved_at_ms' => 1_800_000_000_000, 'corrected_at_ms' => null], $body['official']);
        unset($body['official']);
        return Endpoint::encode($body);
    }

    public function testEveryTableIsTheApisAnswerWithAndWithoutTheShownText(): void
    {
        $tables = 0;
        foreach (self::items(ItemKind::Table) as $name => $item) {
            $params = ['evt' => substr($name, 0, 4), 'id' => $item->id];
            $this->assertSame(self::answer(ResultadoEndpoint::handle($params + ['display' => '1'], false)), self::answer(ResultadoEndpoint::handle($params + ['display' => '1'], true), $item), $name);
            $this->assertSame(self::answer(ResultadoEndpoint::handle($params, false)), self::answer(ResultadoEndpoint::handle($params, true), $item), $name);
            $tables++;
        }
        $this->assertGreaterThan(300, $tables);
    }

    public function testEveryBracketIsTheApisAnswer(): void
    {
        $brackets = 0;
        foreach (self::items(ItemKind::Bracket) as $name => $item) {
            $params = ['evt' => substr($name, 0, 4), 'id' => $item->id];
            $this->assertSame(self::answer(TorneioEndpoint::handle($params, false)), self::answer(TorneioEndpoint::handle($params, true), $item), $name);
            $brackets++;
        }
        $this->assertGreaterThan(0, $brackets);
    }

    public function testEveryAwardsListIsWhatItsPageDraws(): void
    {
        $lists = 0;
        foreach (self::items(ItemKind::Awards) as $name => $item) {
            Resolver::forget();
            $now = Resolver::resolve(PremiacaoQuery::create()->findPk($item->id));
            $saved = Reader::awards($item);
            $this->assertSame(Endpoint::encode($now), Endpoint::encode($saved), $name);
            $this->assertSame(Renderer::renderCategoryTables($now), Renderer::renderCategoryTables($saved), $name);
            $lists++;
        }
        $this->assertGreaterThan(0, $lists);
    }

    /** The command that is run before the switch, on every event. */
    public function testNoPublicAnswerChangesWithTheSwitch(): void
    {
        ['exit' => $exit, 'output' => $output] = OtherCompetitionEvent::runScript('resultado-oficial.php', ['--public', '--jobs', '4']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(count(self::$events) . ' with an official result, 0 of them to look at.', $output);
        $this->assertStringNotContainsString('->', $output);
    }

    public function testNoCopyIsAlteredAndEveryTableHasItsPlacings(): void
    {
        foreach (self::$events as $eventId) {
            $this->assertSame([], OfficialResults::forApp()->alterations($eventId), $eventId);
        }
        $winner = WritableTestDatabase::propel()->query("SELECT equipe_id, posicao, valor FROM resultado_oficial_linha WHERE resultado_id = '26BR_GER' AND linha = 1")->fetch(PDO::FETCH_NUM);
        $first = ResultadoEndpoint::handle(['evt' => '26BR', 'id' => '26BR_GER'])->body['rows'][0];
        $this->assertEquals([$first['team']['number'], 1], array_slice($winner, 0, 2));
        $this->assertGreaterThan(0, $winner[2]);
    }

    /**
     * The two events of the seed whose stored points are not what the formulas
     * give now (docs/resultado-oficial.md), and no other.
     */
    public function testTheCheckFindsTheTwoEventsThatCalculateDifferently(): void
    {
        ['exit' => $exit, 'output' => $output] = OtherCompetitionEvent::runScript('resultado-oficial.php', ['--check', '--jobs', '4']);
        $this->assertSame(1, $exit, $output);
        preg_match_all('/^(\w{4})  version 1: LOOK AT IT$/m', $output, $found);
        $this->assertSame(['23BR', '24NE'], $found[1], $output);
        $this->assertStringContainsString(count(self::$events) . ' with an official result, 2 of them to look at.', $output);
        $this->assertStringNotContainsString('The event, or how its tables are made, changed', $output);
        $this->assertStringNotContainsString('ALTERED', $output);
        $this->assertStringNotContainsString('Could not', $output);
    }
}
