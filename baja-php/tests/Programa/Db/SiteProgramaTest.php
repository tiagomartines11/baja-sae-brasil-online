<?php
declare(strict_types=1);

namespace Baja\Tests\Programa\Db;

use Baja\Model\EventoQuery;
use Baja\Programa\SitePrograma;
use Baja\Tests\Support\FormulaEvent;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Which program a site is about, and which event it opens (BAJAAPP-96).
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * The same server and the same database hold several competitions. Each is
 * a "program": Baja SAE BRASIL (BAJA), Fórmula SAE (FORMULA)... Every event
 * belongs to one. Baja also has three regional programs under it, and their
 * events count as Baja's.
 *
 * A site is about one program, and its ADDRESS says which. nginx knows the
 * address and passes the program to PHP as $_SERVER['SITE_PROGRAMA']; these
 * tests set that value by hand, as nginx would.
 *
 * An address may not say which event it is about (just "resultados."). The
 * site then opens its default event: the one an administrator marked
 * ("Evento padrão site?"), or, with none marked, the newest national one.
 *
 * Why it matters: before this, the marked event was looked for among ALL
 * programs. The day somebody created a Fórmula event newer than Baja's, the
 * whole Baja site could have opened on it.
 *
 * Uses the dev seed's Baja events (26BR is the marked one) and the made-up
 * Fórmula event 97FO. The marks are put back after each test.
 *
 * HOW TO RUN
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group programa
 */
#[Group('programa')]
final class SiteProgramaTest extends TestCase
{
    private ConnectionInterface $con;

    /** @var list<string> the events marked as default before the test */
    private array $marked = [];

    protected function setUp(): void
    {
        $why = WritableTestDatabase::whyUnavailable();
        if ($why !== null) {
            $this->markTestSkipped($why);
        }
        $this->con = WritableTestDatabase::propel();
        FormulaEvent::remove($this->con);
        $this->marked = $this->markedEvents();
        unset($_SERVER['SITE_PROGRAMA']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SITE_PROGRAMA']);
        if (!isset($this->con)) {
            return; // skipped in setUp
        }
        FormulaEvent::remove($this->con);
        $this->con->exec('UPDATE evento SET em_andamento = 0');
        foreach ($this->marked as $eventoId) {
            $this->con->prepare('UPDATE evento SET em_andamento = 1 WHERE evento_id = ?')->execute([$eventoId]);
        }
    }

    /** @return list<string> */
    private function markedEvents(): array
    {
        return $this->con->query('SELECT evento_id FROM evento WHERE em_andamento = 1 ORDER BY evento_id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function site(string $programa): SitePrograma
    {
        $_SERVER['SITE_PROGRAMA'] = $programa;
        return SitePrograma::doPedido();
    }

    // --- Which program ----------------------------------------------------------

    /**
     * SITUATION: nothing says which site this is: a script, a test, or an
     * nginx that passes an empty value.
     * EXPECTED: Baja's, as everything was before.
     */
    public function testWithoutNginxTheSiteIsBajas(): void
    {
        $this->assertSame('BAJA', SitePrograma::doPedido()->id());
        $this->assertSame('BAJA', $this->site('')->id());
        $this->assertSame('Baja SAE BRASIL', SitePrograma::doPedido()->nome());
    }

    /**
     * SITUATION: a visitor adds SITE_PROGRAMA=FORMULA to Baja's address, or
     * sends it in a form, a cookie or a header.
     * EXPECTED: ignored. Only the web server's own value counts. Otherwise
     * one visitor's request could put Fórmula's page in the cache under
     * Baja's address, for everybody.
     */
    public function testNothingTheVisitorSendsChoosesTheProgram(): void
    {
        $_GET['SITE_PROGRAMA'] = $_POST['SITE_PROGRAMA'] = $_REQUEST['SITE_PROGRAMA'] = $_COOKIE['SITE_PROGRAMA'] = 'FORMULA';
        // PHP gives a header "Site-Programa: FORMULA" this name.
        $_SERVER['HTTP_SITE_PROGRAMA'] = 'FORMULA';
        try {
            $this->assertSame('BAJA', SitePrograma::doPedido()->id());
        } finally {
            unset($_GET['SITE_PROGRAMA'], $_POST['SITE_PROGRAMA'], $_REQUEST['SITE_PROGRAMA'], $_COOKIE['SITE_PROGRAMA'], $_SERVER['HTTP_SITE_PROGRAMA']);
        }
    }

    // --- Which events -----------------------------------------------------------

    /**
     * EXPECTED: Baja's site covers the national events and the three
     * regions'; not Fórmula's. Fórmula's covers its own only.
     */
    public function testASiteCoversItsProgramAndTheOnesBelowIt(): void
    {
        FormulaEvent::load($this->con);
        $ids = static fn(SitePrograma $site): array => array_map(static fn($e) => $e->getEventoId(), $site->eventos()->find()->getData());

        $baja = $ids($this->site('BAJA'));
        foreach (['26BR', '25SU', '25SE', '25NE'] as $eventoId) {
            $this->assertContains($eventoId, $baja);
        }
        $this->assertNotContains('97FO', $baja);

        $formula = $ids($this->site('FORMULA'));
        $this->assertContains('97FO', $formula);
        $this->assertNotContains('26BR', $formula);
        $this->assertNotContains('25SU', $formula);
    }

    /**
     * SITUATION: somebody asks for an event by its code.
     * EXPECTED: Baja's addresses open any event, as they always have (links
     * already published must keep working). Fórmula's opens Fórmula's only.
     */
    public function testWhichEventsASiteOpensByTheirCode(): void
    {
        FormulaEvent::load($this->con);
        $formulaEvent = EventoQuery::create()->findPk('97FO');
        $bajaEvent = EventoQuery::create()->findPk('26BR');
        $regionalEvent = EventoQuery::create()->findPk('25SU');

        $baja = $this->site('BAJA');
        $this->assertTrue($baja->abre($formulaEvent) && $baja->abre($bajaEvent) && $baja->abre($regionalEvent));

        $formula = $this->site('FORMULA');
        $this->assertTrue($formula->abre($formulaEvent));
        $this->assertFalse($formula->abre($bajaEvent));
        $this->assertFalse($formula->abre($regionalEvent));
    }

    /**
     * SITUATION: the judge area opens /25SU/ and /97FO/, on one address.
     * EXPECTED: the event says the program, by what is stored: a region's
     * event is Baja's. An event that does not exist says nothing, so the
     * site's own program stays.
     */
    public function testAnEventsOwnProgram(): void
    {
        FormulaEvent::load($this->con);

        $this->assertSame('BAJA', SitePrograma::doEvento('25SU')->id());
        $this->assertSame('FORMULA', SitePrograma::doEvento('97FO')->id());
        $this->assertSame('BAJA', SitePrograma::doEvento('98ZZ')->id());
    }

    // --- The default event ------------------------------------------------------

    /**
     * SITUATION: 97FO is newer than every Baja event, and marked.
     * EXPECTED: Baja still opens 26BR, and Fórmula opens 97FO.
     */
    public function testEachSiteOpensItsOwnMarkedEvent(): void
    {
        FormulaEvent::load($this->con);

        $this->assertSame('26BR', $this->site('BAJA')->eventoPadrao()?->getEventoId());
        $this->assertSame('97FO', $this->site('FORMULA')->eventoPadrao()?->getEventoId());
    }

    /**
     * SITUATION: a regional event is marked, as the organisers do while it
     * is on.
     * EXPECTED: Baja's site opens it.
     */
    public function testARegionalEventCanBeBajasDefault(): void
    {
        $this->con->exec("UPDATE evento SET em_andamento = (evento_id = '25NE')");

        $this->assertSame('25NE', $this->site('BAJA')->eventoPadrao()?->getEventoId());
    }

    /**
     * SITUATION: no event is marked at all.
     * USED TO: fail inside, quietly, and open 11BR, an event of 2011.
     * EXPECTED: the newest national event that is listed. Not a newer
     * regional one, not one hidden from the site.
     */
    public function testWithNoneMarkedTheNewestListedNationalOpens(): void
    {
        FormulaEvent::load($this->con);
        $this->con->exec('UPDATE evento SET em_andamento = 0');

        $this->assertSame('26BR', $this->site('BAJA')->eventoPadrao()?->getEventoId());
        $this->assertSame('97FO', $this->site('FORMULA')->eventoPadrao()?->getEventoId());

        $this->con->exec("UPDATE evento SET ativo = 0 WHERE evento_id = '26BR'");
        try {
            $this->assertSame('25BR', $this->site('BAJA')->eventoPadrao()?->getEventoId());
        } finally {
            $this->con->exec("UPDATE evento SET ativo = 1 WHERE evento_id = '26BR'");
        }
    }

    /** A program with no event has no default one. Never another program's. */
    public function testAProgramWithNoEventHasNoDefault(): void
    {
        $this->assertNull($this->site('H2')->eventoPadrao());
    }

    /**
     * SITUATION: 25NE becomes Baja's default event.
     * EXPECTED: the mark comes off 26BR, Baja's previous one, and stays on
     * 97FO, Fórmula's.
     */
    public function testANewDefaultReplacesOnlyItsOwnProgramsOne(): void
    {
        FormulaEvent::load($this->con);
        $this->con->exec("UPDATE evento SET em_andamento = 1 WHERE evento_id = '25NE'");

        SitePrograma::desmarcarOutros('25NE');

        $this->assertSame(['25NE', '97FO'], $this->markedEvents());
    }
}
