<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EquipePermanenteEndpoint;
use Baja\Api\Resultados\EquipesEndpoint;
use Baja\Api\Resultados\EquipesPermanentesEndpoint;
use Baja\Equipes\CarLinks;
use Baja\Equipes\Schools;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What anybody, without a login, can read about the permanent teams
 * (docs/equipes.md, "The public pages").
 *
 * EquipesDbTestCase has the made-up events and cars. Here all the events are
 * made public first ("ativo"), and each test hides what it is about. The
 * database may have other teams, so every test looks for its own by id.
 */
final class PublicTeamsTest extends EquipesDbTestCase
{
    private const MADE_UP_EVENTS = "('96BR', '96SU', '96SE', '96AR')";

    protected function setUp(): void
    {
        parent::setUp();
        $this->con->exec('UPDATE evento SET ativo = 1, tipo = 0, ano = 2099, data_inicio = NULL WHERE evento_id IN ' . self::MADE_UP_EVENTS);
        $this->con->exec("UPDATE evento SET ano = 2098, titulo = 'Etapa de 2098', local = 'Lá', data = '1 a 3 de maio' WHERE evento_id = '96SU'");
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SITE_PROGRAMA']);
        parent::tearDown();
    }

    /** One request, as the web server makes it. @return array{0: int, 1: array<string, mixed>, 2: string} status, body, Cache-Control */
    private static function ask(string $endpoint, string $query, string $site = 'BAJA'): array
    {
        $_SERVER['SITE_PROGRAMA'] = $site;
        [$status, $cache, $json] = Endpoint::respond($endpoint::PARAMS, $query, '', [$endpoint, 'handle'], static fn(\Throwable $error) => throw $error);
        return [$status, json_decode($json, true, flags: JSON_THROW_ON_ERROR), $cache];
    }

    /** The team in the list of a site, or null. */
    private static function listed(int $team, string $site = 'BAJA'): ?array
    {
        return array_column(self::ask(EquipesPermanentesEndpoint::class, '', $site)[1]['teams'], null, 'id')[$team] ?? null;
    }

    private function link(int $team, string $event, int ...$cars): void
    {
        foreach ($cars as $car) {
            CarLinks::change($event === '96AR' ? 'AERO' : 'BAJA', $event, $car, null, $team, 'ana');
        }
    }

    /**
     * SITUATION: a team brought two cars to 96BR, and one, the year before, to
     * an event of its region.
     * EXPECTED: two events, the latest first, each with its cars under the
     * names they had there. The list counts events, and not cars.
     */
    public function testATeamWithTwoCarsInAnEvent(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus, ['name' => 'Nome de Hoje', 'founded' => 2001, 'text' => "Uma linha.\nOutra.", 'site' => 'https://example.org/baja', 'social' => ['youtube' => 'https://example.org/yt', 'instagram' => 'https://example.org/ig']]);
        $this->link($team, '96BR', 1, 2);
        $this->link($team, '96SU', 1);

        $summary = [
            'id' => $team, 'name' => 'Nome de Hoje', 'short_name' => null, 'active' => true,
            'school' => 'Universidade de Lá', 'school_short' => null, 'school_initials' => 'ULA', 'campus' => null,
            'city' => 'Lá', 'state' => 'SP', 'country' => 'BR',
        ];
        $this->assertSame($summary + ['events' => 2, 'last_year' => 2099], self::listed($team));

        [$status, $page, $cache] = self::ask(EquipePermanenteEndpoint::class, "id=$team");
        $this->assertSame([200, 'Cache-Control: public, max-age=300, s-maxage=300'], [$status, $cache]);
        $this->assertSame($summary + ['founded' => 2001, 'text' => "Uma linha.\nOutra.", 'links' => [
            ['kind' => 'site', 'address' => 'https://example.org/baja'],
            ['kind' => 'instagram', 'address' => 'https://example.org/ig'],
            ['kind' => 'youtube', 'address' => 'https://example.org/yt'],
        ]], $page['team']);
        $this->assertSame(['96BR', '96SU'], array_column(array_column($page['events'], 'event'), 'id'));
        $this->assertSame([['number' => 1, 'name' => 'Baja Lá'], ['number' => 2, 'name' => 'Baja Lá 2']], $page['events'][0]['cars']);
        $this->assertSame(['id' => '96SU', 'title' => 'Etapa de 2098', 'year' => 2098, 'type' => 'Nacional', 'location' => 'Lá', 'dates' => '1 a 3 de maio'], $page['events'][1]['event']);
    }

    /** @return array<string, array{0: string}> */
    public static function whatHidesACar(): array
    {
        return [
            'the event is not public yet' => ["UPDATE evento SET ativo = 0 WHERE evento_id = '96BR'"],
            'the event is a test, of the type "Outro"' => ["UPDATE evento SET tipo = 4 WHERE evento_id = '96BR'"],
            'the car did not come' => ["UPDATE equipe SET presente = 0 WHERE evento_id = '96BR' AND equipe_id = 1"],
        ];
    }

    /**
     * SITUATION: the only car of a team is one the public doesn't see.
     * EXPECTED: the team is not in the list, its page is "not found" (and that
     * is never kept in a cache), and the results have no link to it.
     */
    #[DataProvider('whatHidesACar')]
    public function testWhatThePublicDoesNotSee(string $change): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        $this->link($team, '96BR', 1);
        $this->assertNotNull(self::listed($team));
        $this->assertSame($team, $this->linkInTheResults('96BR', 1));

        $this->con->exec($change);
        $this->newRequest();
        $this->assertNull(self::listed($team));
        [$status, $body, $cache] = self::ask(EquipePermanenteEndpoint::class, "id=$team");
        $this->assertSame([404, 'not_found', 'Cache-Control: no-store'], [$status, $body['code'], $cache]);
        $this->assertNull($this->linkInTheResults('96BR', 1));
    }

    /** What the list of an event's teams says of a car. */
    private function linkInTheResults(string $event, int $car, string $site = 'BAJA'): ?int
    {
        return array_column(self::ask(EquipesEndpoint::class, "evt=$event", $site)[1]['teams'], 'permanent_team_id', 'number')[$car];
    }

    /**
     * SITUATION: the same school has a team of BAJA and one of AERO.
     * EXPECTED: each is only on its program's site. Baja's address opens
     * another program's event, but it has no page for that event's teams, so
     * the cars there have no link.
     */
    public function testEachSiteHasItsOwnTeams(): void
    {
        [, $campus] = $this->newSchool();
        $baja = $this->newTeam($campus);
        $aero = $this->newTeam($campus, ['name' => 'Aero Lá'], 'AERO');
        $this->link($baja, '96BR', 1);
        $this->link($aero, '96AR', 1);

        $this->assertSame([true, false], [self::listed($baja) !== null, self::listed($aero) !== null]);
        $this->assertSame([false, true], [self::listed($baja, 'AERO') !== null, self::listed($aero, 'AERO') !== null]);
        $this->assertSame([200, 404], [self::ask(EquipePermanenteEndpoint::class, "id=$baja")[0], self::ask(EquipePermanenteEndpoint::class, "id=$aero")[0]]);
        $this->assertSame([404, 200], [self::ask(EquipePermanenteEndpoint::class, "id=$baja", 'AERO')[0], self::ask(EquipePermanenteEndpoint::class, "id=$aero", 'AERO')[0]]);
        $this->assertSame([null, $aero], [$this->linkInTheResults('96AR', 1), $this->linkInTheResults('96AR', 1, 'AERO')]);
        $this->assertNull($this->linkInTheResults('96BR', 3), 'a car without a team');
    }

    /** An inactive team keeps its page: its past is still true. A school with two campuses says which one it is. */
    public function testAnInactiveTeamOfASchoolWithTwoCampuses(): void
    {
        [$school, $campus] = $this->newSchool();
        Schools::addCampus($school, self::campus(['name' => 'Norte', 'city' => 'Acolá', 'state' => null, 'country' => 'AR']), self::manager('BAJA'));
        $team = $this->newTeam($campus, ['active' => false]);
        $this->link($team, '96BR', 1);
        $this->assertSame([false, 'Centro'], [self::listed($team)['active'], self::listed($team)['campus']]);
    }

    /** Only the documented address is answered, so that nobody can go around the cache with made-up ones. */
    public function testStrangeAddresses(): void
    {
        foreach (['', 'id=', 'id=0', 'id=012', 'id=1&id=2', 'id=1&x=1', 'id=26BR', 'id=1234567890'] as $query) {
            $this->assertSame(400, self::ask(EquipePermanenteEndpoint::class, $query)[0], $query);
        }
        $this->assertSame(400, self::ask(EquipesPermanentesEndpoint::class, 'estado=SP')[0]);
        $this->assertSame(404, self::ask(EquipePermanenteEndpoint::class, 'id=999999999')[0]);
    }
}
