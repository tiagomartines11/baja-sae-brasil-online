<?php
declare(strict_types=1);

namespace Baja\Tests\Evento\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EquipesPermanentesEndpoint;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\EventosEndpoint;
use Baja\Api\Resultados\FilasEndpoint;
use Baja\Equipes\EventCars;
use Baja\Equipes\Import\Registry;
use Baja\Equipes\Lists;
use Baja\Equipes\Records;
use Baja\Model\EventoQuery;
use Baja\Programa\SitePrograma;
use Baja\Push\Audience;
use Baja\Push\Devices;
use Baja\Push\Notifications;
use Baja\Push\Refused;
use Baja\Push\Settings;
use Baja\Tests\Equipes\Db\EquipesDbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A test event (BAJAAPP-160) is in no list that the public or the teams read,
 * and opens at its own address.
 *
 * Each list is read twice: with 96BR as a real event, when it must be there,
 * which proves that the test looks at the right place; and as a test event.
 * The volunteers' lists are in Voluntario/Db/EventoDeTesteTest.php.
 */
final class TestEventListsTest extends EquipesDbTestCase
{
    /** @var list<string> the real default events, put back afterwards */
    private array $defaults = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['SITE_PROGRAMA'] = 'BAJA';
        $this->defaults = array_column($this->rows('SELECT evento_id FROM evento WHERE em_andamento = 1'), 'evento_id');
        $this->con->exec("UPDATE evento SET ativo = 1, tipo = 0, menu = '[]' WHERE evento_id = '96BR'");
        $this->con->exec("UPDATE fila SET status = 1 WHERE evento_id = '96BR'");
        [, $campus] = $this->newSchool();
        $this->con->prepare("UPDATE equipe SET equipe_permanente_id = ? WHERE evento_id = '96BR' AND equipe_id = 1")->execute([$this->newTeam($campus)]);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SITE_PROGRAMA']);
        if ($this->defaults !== []) {
            $this->con->exec("UPDATE evento SET em_andamento = 1 WHERE evento_id IN ('" . implode("','", $this->defaults) . "')");
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function ask(string $endpoint, string $query = ''): array
    {
        [$status, , $json] = Endpoint::respond($endpoint::PARAMS, $query, '', [$endpoint, 'handle'], static fn(\Throwable $error) => throw $error);
        self::assertSame(200, $status);
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function devices(): Devices
    {
        return Devices::forRequest('BAJA');
    }

    /** @return array<string, array{callable(): bool}> whether 96BR, or its car, is there */
    public static function lists(): array
    {
        $has = static fn(array $ids): bool => in_array('96BR', $ids, true);
        return [
            'the events of the site' => [static fn(): bool => $has(array_column(array_column(self::ask(EventosEndpoint::class)['events'], 'event'), 'id'))],
            'the archive menu' => [static function (): bool {
                $_SERVER['REDIRECT_EVENT'] = '26BR';
                $_SERVER['SCRIPT_NAME'] = '/index.php';
                ob_start();
                \Baja\Site\Template::printMenu();
                return str_contains((string) ob_get_clean(), 'href="/96BR"');
            }],
            'the open queues' => [static fn(): bool => $has(array_column(array_column(self::ask(FilasEndpoint::class)['queues'], 'event'), 'id'))],
            'the teams of the site' => [static fn(): bool => in_array('Baja Lá', array_column(self::ask(EquipesPermanentesEndpoint::class)['teams'], 'name'), true)],
            'the events to follow' => [static fn(): bool => $has(array_column(self::devices()->events('96BR'), 'id'))],
            'how many cars a team had' => [static fn(): bool => array_sum(array_column(Lists::teams('BAJA'), 'cars')) > (int) Records::rows(
                "SELECT COUNT(*) AS n FROM equipe JOIN equipe_permanente t USING (equipe_permanente_id) WHERE evento_id <> '96BR' AND t.programa_id = 'BAJA'"
            )[0]['n']],
            'the cars without a team' => [static fn(): bool => $has(array_column(array_column(Lists::unlinkedCars('BAJA'), 'event'), 'id'))],
            'the events to copy cars from' => [static fn(): bool => $has(array_column(EventCars::sources('BAJA', '96SU', static fn(): bool => true), 'id'))],
            "a team's last cars" => [static fn(): bool => $has(array_column(array_merge(...array_column(EventCars::teams('BAJA', '96SU', static fn(): bool => true), 'last_cars')), 'event'))],
            'the import of teams' => [static fn(): bool => $has(array_keys(Registry::read(false)->programs))],
        ];
    }

    #[DataProvider('lists')]
    public function testItIsInNoList(callable $isThere): void
    {
        $this->assertTrue($isThere(), 'a real event is there');
        $this->con->exec("UPDATE evento SET teste = 1 WHERE evento_id = '96BR'");
        $this->assertFalse($isThere(), 'a test event is not');
    }

    public function testItIsNeverTheDefaultOfASite(): void
    {
        $this->con->exec('UPDATE evento SET em_andamento = 0');
        $default = static fn(): string => (string) SitePrograma::doPedido()->eventoPadrao()?->getEventoId();
        $this->assertSame('96BR', $default(), 'the newest');
        $this->con->exec("UPDATE evento SET teste = 1 WHERE evento_id = '96BR'");
        $this->assertNotSame('96BR', $default());

        // In the judge area, only for who can open nothing else.
        $test = EventoQuery::create()->findPk('96BR');
        $real = EventoQuery::create()->findPk('96SU');
        $this->assertSame('96SU', SitePrograma::doPedido()->preferidoEntre([$test, $real])->getEventoId());
        $this->assertSame('96BR', SitePrograma::doPedido()->preferidoEntre([$test])->getEventoId());
    }

    public function testItOpensAtItsOwnAddressAndSaysWhatItIs(): void
    {
        $this->assertFalse(self::ask(EventoEndpoint::class, 'evt=96BR')['event']['test']);
        $this->con->exec("UPDATE evento SET teste = 1 WHERE evento_id = '96BR'");
        $this->assertTrue(self::ask(EventoEndpoint::class, 'evt=96BR')['event']['test']);
        $queues = self::ask(FilasEndpoint::class, 'evt=96BR')['queues'];
        $this->assertSame([true, true], array_column(array_column($queues, 'event'), 'test'));
    }

    public function testNothingIsSentAboutIt(): void
    {
        // Already over when it is written, so that no worker sends it.
        $send = fn(): array => $this->rows('SELECT estado, terminada_em IS NULL AS open FROM push_mensagem WHERE id = ?', [
            (new Notifications($this->con))->send(Audience::event('96BR'), 'Título', 'Texto', '/resultados?evt=96BR', expiresAtMs: 1),
        ])[0];
        $this->con->exec("UPDATE evento SET teste = 1 WHERE evento_id = '96BR'");
        $this->assertEquals(['estado' => 'cancelada', 'open' => 0], $send());
        $this->assertSame(0, (new Notifications($this->con))->count(Audience::event('96BR'), Settings::fromEnv()));

        $this->expectException(Refused::class);
        self::devices()->follow(0, '96BR', Audience::EVENT_IN_GENERAL, true);
    }
}
