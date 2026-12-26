<?php
declare(strict_types=1);

namespace Baja\Tests\Programa\Db;

use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EquipesEndpoint;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\EventosEndpoint;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Tests\Prova\Db\Support\JuizPages;
use Baja\Tests\Support\FormulaEvent;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * A Fórmula event beside Baja's: nothing changes for Baja (BAJAAPP-96).
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * The next Fórmula SAE will be run on the same system as Baja: same
 * database, same judge area, same queues. The people who follow Baja must
 * not notice. The strongest way to check that is not to list what could go
 * wrong, but to take a picture: open Baja's pages, add a Fórmula event, open
 * them again, and compare every byte. That is testBajasPagesAreTheSame...
 *
 * The event added, 97FO, is the worst case on purpose: newer than all the
 * others, listed, marked as default, with an open queue
 * (tests/Support/formula-event.sql).
 *
 * The pages are the real files, each run in a PHP process of its own
 * (JuizPages), told what nginx would tell them: the event in the address,
 * if any, and which program the address is about.
 *
 * Left out on purpose, because they are meant to show every program: the
 * administrators' list of events, and the list of events on the certificate
 * correction form.
 *
 * HOW TO RUN
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group programa
 */
#[Group('programa')]
final class FormulaBesideBajaTest extends TestCase
{
    use JuizPages;

    /** A judge of the dev seed, with roles in 26BR. */
    private const JUDGE = 'juiz1';
    /** The dev seed's platform administrator. */
    private const ADMIN = 'superadmin';
    /** An open queue added to 26BR, so that the list of queues is not empty. */
    private const BAJA_QUEUE = 97;

    private ConnectionInterface $con;

    protected function setUp(): void
    {
        $why = WritableTestDatabase::whyUnavailable();
        if ($why !== null) {
            $this->markTestSkipped($why);
        }
        $this->con = WritableTestDatabase::propel();
        // Formulas mention these bare words; src/bootstrap.php defines them.
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant);
        }
        $this->clean();
        $this->con->exec("INSERT INTO fila (evento_id, fila_id, nome, status) VALUES ('26BR', " . self::BAJA_QUEUE . ", 'Fila do Baja', 1)");
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SITE_PROGRAMA']);
        if (isset($this->con)) {
            $this->clean();
        }
    }

    private function clean(): void
    {
        FormulaEvent::remove($this->con);
        $this->con->exec("DELETE FROM fila WHERE evento_id = '26BR' AND fila_id = " . self::BAJA_QUEUE);
    }

    /**
     * One page, as [status, where it redirects to, html, PHP warnings]. An
     * empty $event: the address names none. Two public pages (tournament,
     * notifications) raise warnings today; the test only asks that a Fórmula
     * event does not change them either.
     */
    private function page(string $dir, string $event, string $page, array $query = [], string $username = '', string $site = 'BAJA'): array
    {
        $answer = $this->runPage([
            'dir' => $dir, 'page' => $page, 'event' => $event, 'site' => $site,
            'username' => $username, 'get' => $query, 'post' => [], 'warningsAllowed' => $dir === 'resultados',
        ]);
        // The login form's token is new on every load.
        $body = preg_replace('/(name="csrf" value=")[^"]*/', '$1', $answer['body']);
        return [$answer['status'], $answer['location'], $body, $answer['errors']];
    }

    /** One API answer, as [status, cache header, json text]. */
    private static function api(string $endpoint, string $query, string $site): array
    {
        $_SERVER['SITE_PROGRAMA'] = $site;
        return Endpoint::respond($endpoint::PARAMS, $query, '', [$endpoint, 'handle'], static function (\Throwable $e): void {
            throw $e;
        });
    }

    /** Everything a Baja visitor, team or judge may open that does not name a Fórmula event. */
    private function bajasPages(): array
    {
        return [
            'results home' => $this->page('resultados', '', 'index.php'),
            'results home of 26BR' => $this->page('resultados', '26BR', 'index.php'),
            'results home of a regional event' => $this->page('resultados', '25SU', 'index.php'),
            'a results table' => $this->page('resultados', '26BR', 'prova.php', ['id' => '26BR_GER']),
            'a results table, no event in the address' => $this->page('resultados', '', 'prova.php', ['id' => '26BR_GER']),
            'a tournament' => $this->page('resultados', '24SU', 'torneio.php', ['id' => '24SU_SPR']),
            'map' => $this->page('resultados', '', 'mapa.php'),
            'official clock' => $this->page('resultados', '', 'clock.php'),
            'notifications' => $this->page('resultados', '', 'notificacoes.php'),
            'overlay' => $this->page('resultados', '', 'overlay.php', ['evt' => '26BR', 'ovl' => '1']),
            'overlay data' => $this->page('resultados', '', 'overlaydata.php', ['evt' => '26BR', 'mode' => 'json']),
            'queues' => $this->page('fila', '', 'index.php'),
            'queues, at a Baja event' => $this->page('fila', '25SU', 'index.php'),
            'one queue' => $this->page('fila', '', 'fila.php', ['evento' => '26BR', 'fila' => (string) self::BAJA_QUEUE]),
            'judge login' => $this->page('juiz', '', 'login.php'),
            'judge home' => $this->page('juiz', '', 'index.php', [], self::JUDGE),
            'judge home of 26BR' => $this->page('juiz', '26BR', 'index.php', [], self::JUDGE),
            'administrator home' => $this->page('juiz', '', 'admin.php', [], self::ADMIN),
            'timers' => $this->page('juiz', '', 'timer.php', [], self::ADMIN),
            'api events' => self::api(EventosEndpoint::class, '', 'BAJA'),
            'api event' => self::api(EventoEndpoint::class, 'evt=26BR', 'BAJA'),
            'api teams' => self::api(EquipesEndpoint::class, 'evt=26BR', 'BAJA'),
            'api table' => self::api(ResultadoEndpoint::class, 'evt=26BR&id=26BR_GER', 'BAJA'),
        ];
    }

    /**
     * SITUATION: Fórmula's event is created, marked as its site's default,
     * and opens a queue, while Baja's people use Baja's pages.
     * EXPECTED: every page above, byte for byte the same as before.
     */
    public function testBajasPagesAreTheSameWithAndWithoutAFormulaEvent(): void
    {
        $before = $this->bajasPages();
        // A picture of a broken page would compare equal to itself.
        foreach ($before as $name => $answer) {
            $this->assertSame(200, $answer[0], $name);
            $this->assertNotSame('', $answer[2], $name);
        }
        $this->assertStringContainsString('Fila do Baja', $before['queues'][2]);
        $this->assertStringContainsString('dashboard.php?p=ABS', $before['judge home'][2]);

        FormulaEvent::load($this->con);

        foreach ($this->bajasPages() as $name => $answer) {
            $this->assertSame($before[$name], $answer, $name . ' changed when a Fórmula event was added');
        }
    }

    // --- Fórmula's side ---------------------------------------------------------

    /**
     * SITUATION: a team opens fila.<domain>/97FO/, the shared queue site at
     * a Fórmula event.
     * EXPECTED: Fórmula's queues only. The queue's own page says which
     * competition it is.
     */
    public function testTheQueuesOfAFormulaEvent(): void
    {
        FormulaEvent::load($this->con);

        [, , $list] = $this->page('fila', '97FO', 'index.php');
        $this->assertStringContainsString('Fila da Formula', $list);
        $this->assertStringNotContainsString('Fila do Baja', $list);

        [, , $queue] = $this->page('fila', '', 'fila.php', ['evento' => '97FO', 'fila' => '1']);
        $this->assertStringContainsString('<title>Fórmula SAE - Fila</title>', $queue);
    }

    /**
     * SITUATION: a Fórmula judge, not logged in, opens juiz.<domain>/97FO/
     * and lands on the login form.
     * USED TO: come back from the login to the address without the event, so
     * to Baja's default one, where they have no role: "Você não tem acesso a
     * essa página".
     * EXPECTED: the login comes back to /97FO/. The same on the queue site.
     * With no event in the address, it comes back to the home, as before.
     */
    public function testTheLoginComesBackToTheEventInTheAddress(): void
    {
        FormulaEvent::load($this->con);

        foreach (['juiz', 'fila'] as $dir) {
            [, , $withEvent] = $this->page($dir, '97FO', 'login.php');
            $this->assertStringContainsString(urlencode($dir . '.' . \Baja\Url::domain() . '/97FO/index.php'), $withEvent, $dir);
            [, , $without] = $this->page($dir, '', 'login.php');
            $this->assertStringContainsString(urlencode($dir . '.' . \Baja\Url::domain() . '/index.php'), $without, $dir);
        }
    }

    /**
     * SITUATION: an administrator at juiz.<domain>/97FO/ follows the
     * "Resultados" link.
     * EXPECTED: it opens 97FO's results, not Baja's default event.
     */
    public function testTheResultsLinkOfTheJudgeHomeKeepsTheEvent(): void
    {
        FormulaEvent::load($this->con);

        [$status, , $home] = $this->page('juiz', '97FO', 'index.php', [], self::ADMIN);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Evento de teste (Fórmula)', $home);
        $this->assertStringContainsString('/97FO/index_juiz.php"', $home);
    }

    /**
     * SITUATION: the results API at Fórmula's own address.
     * EXPECTED: the list has Fórmula's events only, each saying its program;
     * its event answers; and a Baja event, which exists, is "not found"
     * there, whichever endpoint asks for it. So a page of Fórmula's site can
     * never show Baja's data by mistake.
     */
    public function testFormulasApiKnowsFormulasEventsOnly(): void
    {
        FormulaEvent::load($this->con);

        [, , $json] = self::api(EventosEndpoint::class, '', 'FORMULA');
        $events = json_decode($json, true)['events'];
        $this->assertSame(['97FO'], array_column(array_column($events, 'event'), 'id'));
        $this->assertSame(['id' => 'FORMULA', 'name' => 'Fórmula SAE', 'site' => 'FORMULA'], $events[0]['event']['program']);
        $this->assertTrue($events[0]['status']['default_event']);

        $this->assertSame(200, self::api(EventoEndpoint::class, 'evt=97FO', 'FORMULA')[0]);
        $this->assertSame(200, self::api(ResultadoEndpoint::class, 'evt=97FO&id=97FO_CST', 'FORMULA')[0]);

        foreach ([
            [EventoEndpoint::class, 'evt=26BR'],
            [EventoEndpoint::class, 'evt=25SU'],
            [EquipesEndpoint::class, 'evt=26BR'],
            [ResultadoEndpoint::class, 'evt=26BR&id=26BR_GER'],
            [CorridaEndpoint::class, 'evt=26BR&p=END'],
        ] as [$endpoint, $query]) {
            [$status, $cache, $json] = self::api($endpoint, $query, 'FORMULA');
            $this->assertSame([404, 'not_found'], [$status, json_decode($json, true)['code']], "$endpoint $query");
            $this->assertSame('Cache-Control: no-store', $cache);
        }
    }

    /**
     * SITUATION: the same questions at Baja's address.
     * EXPECTED: 97FO is not in the list, and still opens by its code, as an
     * event of any program always has there.
     */
    public function testBajasApiStillOpensAFormulaEventByItsCode(): void
    {
        FormulaEvent::load($this->con);

        [, , $json] = self::api(EventosEndpoint::class, '', 'BAJA');
        $this->assertNotContains('97FO', array_column(array_column(json_decode($json, true)['events'], 'event'), 'id'));
        $this->assertSame(200, self::api(EventoEndpoint::class, 'evt=97FO', 'BAJA')[0]);
    }

    /** The public results page of a Fórmula event, on the current results site. */
    public function testTheResultsPageOfAFormulaEvent(): void
    {
        FormulaEvent::load($this->con);

        [$status, , $html] = $this->page('resultados', '97FO', 'prova.php', ['id' => '97FO_CST']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('FORMULA TESTE 101', $html);
    }

    // --- An event that does not exist -------------------------------------------

    /**
     * SITUATION: an address with a code no event has, /98ZZ/.
     * USED TO: for the codes nginx let through (98BR), break half way with a
     * PHP error; for the others, show the default event under that address.
     * EXPECTED: a plain "not found", never cached.
     */
    public function testAnUnknownEventInTheAddressIsNotFound(): void
    {
        foreach (['resultados', 'fila', 'juiz'] as $dir) {
            [$status, , $html] = $this->page($dir, '98ZZ', 'index.php', [], self::JUDGE);
            $this->assertSame(404, $status, $dir);
            $this->assertStringContainsString('Evento não encontrado', $html, $dir);
        }
    }
}
