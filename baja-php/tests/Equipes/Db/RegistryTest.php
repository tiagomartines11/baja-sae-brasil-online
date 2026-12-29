<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Equipes\CarLinks;
use Baja\Equipes\Fields;
use Baja\Equipes\History;
use Baja\Equipes\Kind;
use Baja\Equipes\Lists;
use Baja\Equipes\Records;
use Baja\Equipes\Refused;
use Baja\Equipes\SameName;
use Baja\Equipes\Schools;
use Baja\Equipes\Teams;

/**
 * The rules of the registry: schools, campuses, teams and the link of each car
 * (Baja\Equipes\Schools, Teams and CarLinks). TeamRegistryApiTest has who may
 * do what through the API.
 */
final class RegistryTest extends EquipesDbTestCase
{
    // ---- Names --------------------------------------------------------------

    /** "Itajuba" and "Itajubá" are one school. The second is refused, with a message, whichever comes first. */
    public function testNamesIgnoreAccentsAndCapitals(): void
    {
        [$school, $campus] = $this->newSchool(['name' => 'Universidade de Itajubá']);
        foreach (['Universidade de Itajuba', 'UNIVERSIDADE DE ITAJUBÁ'] as $same) {
            $refused = $this->assertRefused(Refused::INVALID, fn() => $this->newSchool(['name' => $same]));
            $this->assertStringContainsString('Já existe uma escola com este nome', $refused->fields['name']);
        }
        $this->newSchool(['name' => 'Universidade de Itajubá do Norte']);

        // The same for the campuses of one school and the teams of one campus...
        $this->assertRefused(Refused::INVALID, fn() => Schools::addCampus($school, self::campus(['name' => 'CÊNTRO']), self::manager('BAJA')));
        $this->newTeam($campus, ['name' => 'Equipe Itajubá']);
        $this->assertRefused(Refused::INVALID, fn() => $this->newTeam($campus, ['name' => 'equipe itajuba']));
        // ...but another program may have a team with the same name there.
        $this->assertGreaterThan(0, $this->newTeam($campus, ['name' => 'Equipe Itajubá'], 'AERO'));
    }

    /**
     * The import compares names in PHP (SameName) and the database compares
     * them with its own rule. What the database takes for one name must be one
     * for PHP too, or an import would stop halfway with a database error. PHP
     * may be stricter: for it "d'Água" with either apostrophe is one name.
     */
    public function testPhpFindsEveryNameTheDatabaseTakesForTheSame(): void
    {
        $pairs = [
            ['Itajuba', 'ITAJUBÁ'], ['São João', 'Sao Joao'], ['Baja A', 'Baja-A'], ['BajaA', 'Baja A'], ['Größe', 'Grosse'], ['Ação', 'acao'], ['Baja 1', 'Baja 2'],
            ['nº 1', 'no 1'], ["d'Água", 'd’Água'], ['Ñandú', 'Nandu'], ['A.B.', 'AB'], ['Æro', 'Aero'], ['Baja – X', 'Baja - X'], ['Ø', 'O'],
        ];
        $equal = 0;
        foreach ($pairs as [$one, $other]) {
            $database = (bool) $this->rows('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_ai_ci = CONVERT(? USING utf8mb4) AS same', [$one, $other])[0]['same'];
            $php = SameName::key($one) === SameName::key($other);
            $this->assertTrue($php || !$database, "the database takes \"$one\" and \"$other\" for the same");
            $equal += (int) $database;
        }
        $this->assertGreaterThan(4, $equal, 'the list has pairs of both sorts');
        $this->assertNotSame(SameName::key('Baja 1'), SameName::key('Baja 2'));
    }

    // ---- Schools and campuses -------------------------------------------------

    /** A school is born with a campus. When the campus is wrong there is no school either. */
    public function testASchoolAlwaysHasACampus(): void
    {
        [$school, $campus] = $this->newSchool();
        $this->assertSame([['instituicao', (string) $school, 'criar', 'zz_baja'], ['campus', (string) $campus, 'criar', 'zz_baja']], $this->history());

        $refused = $this->assertRefused(Refused::INVALID, fn() => Schools::create(self::school(['name' => 'Outra']), self::campus(['name' => '']), self::manager('BAJA')));
        $this->assertSame(['campus_name'], array_keys($refused->fields), 'the form has both, so the field says which');

        $this->assertRefused(Refused::RULE, fn() => Schools::deleteCampus($campus, self::manager('BAJA')));
        $second = Schools::addCampus($school, self::campus(['name' => 'Norte']), self::manager('BAJA'));
        Schools::deleteCampus($campus, self::manager('BAJA'));
        $this->assertSame([$second], array_map(intval(...), array_column($this->rows('SELECT campus_id FROM campus WHERE instituicao_id = ?', [$school]), 'campus_id')));
    }

    public function testDeletingASchool(): void
    {
        [$school, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        $this->assertRefused(Refused::RULE, fn() => Schools::delete($school, self::manager('BAJA')));
        $this->assertRefused(Refused::RULE, fn() => Schools::deleteCampus($campus, self::manager('BAJA')));

        Teams::delete('BAJA', $team, self::manager('BAJA'));
        Schools::delete($school, self::manager('BAJA'));
        $this->assertNull(Records::find(Kind::SCHOOL, $school));
        // It is gone, and the history still says what it was called.
        $last = $this->rows("SELECT antes FROM equipe_historico WHERE tipo = 'instituicao' AND acao = 'apagar' AND registro_id = ?", [$school])[0];
        $this->assertSame('Universidade de Lá', json_decode($last['antes'], true)['name']);
    }

    /**
     * SITUATION: BAJA and AERO both have a team in the school. Ana manages the
     * teams of BAJA only; Caio manages both.
     * EXPECTED: Ana can't change or delete the school or that campus. She can
     * change a campus that only BAJA uses, and add one.
     */
    public function testChangingASharedSchoolTakesEveryProgram(): void
    {
        [$ana, $caio] = [self::manager('BAJA'), self::manager('BAJA', 'AERO')];
        [$school, $shared] = $this->newSchool();
        $onlyBaja = Schools::addCampus($school, self::campus(['name' => 'Norte']), $ana);
        $this->newTeam($shared);
        $this->newTeam($shared, ['name' => 'Aero Lá'], 'AERO');
        $this->newTeam($onlyBaja, ['name' => 'Baja Norte']);
        $version = static fn(Kind $kind, int $id): string => Records::version(Records::find($kind, $id));

        $refused = $this->assertRefused(Refused::NOT_ALLOWED, fn() => Schools::save($school, self::school(['initials' => 'X']), $version(Kind::SCHOOL, $school), $ana));
        $this->assertStringContainsString('AERO', $refused->getMessage(), 'it says whom to talk to');
        $this->assertRefused(Refused::NOT_ALLOWED, fn() => Schools::saveCampus($shared, self::campus(['city' => 'X']), $version(Kind::CAMPUS, $shared), $ana));
        Schools::saveCampus($onlyBaja, self::campus(['name' => 'Norte', 'city' => 'Cá']), $version(Kind::CAMPUS, $onlyBaja), $ana);

        Schools::save($school, self::school(['initials' => 'X', 'active' => false]), $version(Kind::SCHOOL, $school), $caio);
        $this->assertSame('X', Records::find(Kind::SCHOOL, $school)['initials']);

        // The screens know it beforehand.
        $shown = static fn(array $schools): array => array_values(array_filter($schools, static fn(array $one): bool => $one['id'] === $school))[0];
        $seen = $shown(Lists::schools($ana));
        $this->assertSame([false, ['AERO', 'BAJA']], [$seen['can_change'], $seen['programs']]);
        $this->assertSame(['Centro' => false, 'Norte' => true], array_column($seen['campuses'], 'can_change', 'name'));
        $this->assertTrue($shown(Lists::schools($caio))['can_change']);
    }

    // ---- Two people at the same time --------------------------------------------

    /**
     * SITUATION: Ana and Bruno open the same team. Ana saves a new site. Bruno,
     * whose screen still shows the old one, saves a new year.
     * EXPECTED: Bruno is told, and nothing is written. When he saves again
     * having seen it, his screen goes over Ana's on purpose.
     */
    public function testTheSecondToSaveIsTold(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        $opened = Records::version(Records::find(Kind::TEAM, $team));

        Teams::save('BAJA', $team, self::team($campus, ['site' => 'https://example.com/']), $opened, self::manager('BAJA'));
        $refused = $this->assertRefused(Refused::CONFLICT, fn() => Teams::save('BAJA', $team, self::team($campus, ['founded' => 1995]), $opened, self::manager('BAJA')));
        $this->assertStringContainsString('zz_baja salvou enquanto você editava', $refused->getMessage());
        $this->assertSame('https://example.com/', $refused->stored['site']);

        Teams::save('BAJA', $team, self::team($campus, ['founded' => 1995]), Records::version($refused->stored), self::manager('BAJA'));
        $this->assertSame([1995, null], [Records::find(Kind::TEAM, $team)['founded'], Records::find(Kind::TEAM, $team)['site']]);
    }

    /** Pressing "Salvar" with nothing changed writes nothing, not even a line of history. */
    public function testSavingTheSameWritesNothing(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus, ['social' => ['youtube' => 'https://example.com/y', 'instagram' => 'https://example.com/i']]);
        $lines = count($this->history());
        Teams::save('BAJA', $team, self::team($campus, ['social' => ['instagram' => 'https://example.com/i', 'youtube' => 'https://example.com/y']]), 'old', self::manager('BAJA'));
        $this->assertCount($lines, $this->history());
    }

    // ---- Teams and their cars -----------------------------------------------------

    /** One team, two cars in one event, and one in its region's event. A car without a team stays without. */
    public function testATeamWithTwoCarsInOneEvent(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        foreach ([['96BR', 1], ['96BR', 2], ['96SU', 1]] as [$event, $car]) {
            CarLinks::change('BAJA', $event, $car, null, $team, 'ana');
        }

        $cars = array_map(static fn(array $car): string => "{$car['event']['id']}/{$car['car']} {$car['name']}", Lists::carsOf($team));
        $this->assertEqualsCanonicalizing(['96BR/1 Baja Lá', '96BR/2 Baja Lá 2', '96SU/1 Baja Lá'], $cars);
        $summary = array_values(array_filter(Lists::teams('BAJA'), static fn(array $one): bool => $one['id'] === $team))[0];
        $this->assertSame([3, 2, 2099, 2099], [$summary['cars'], $summary['events'], $summary['first_year'], $summary['last_year']]);

        $unlinked = array_filter(Lists::unlinkedCars('BAJA'), static fn(array $car): bool => $car['event']['year'] === 2099);
        $this->assertSame(['Baja Cá'], array_column($unlinked, 'name'), 'and not the car of AERO');
        $this->assertNull($this->teamOfCar('96BR', 3));
    }

    /** A move is two lines of history, so the page of each team tells its half. */
    public function testMovingAndUnlinkingACar(): void
    {
        [, $campus] = $this->newSchool();
        $one = $this->newTeam($campus);
        $other = $this->newTeam($campus, ['name' => 'Baja Outra']);
        CarLinks::change('BAJA', '96BR', 1, null, $one, 'ana');
        CarLinks::change('BAJA', '96BR', 1, $one, $other, 'bruno');
        CarLinks::change('BAJA', '96BR', 1, $other, null, 'caio');

        $this->assertNull($this->teamOfCar('96BR', 1));
        $told = static fn(int $team): array => array_map(static fn(array $line): array => [$line['action'], $line['car'], $line['username']], History::ofTeam($team));
        $this->assertSame([['desvincular', '96BR/1', 'bruno'], ['vincular', '96BR/1', 'ana'], ['criar', null, 'zz_baja']], $told($one));
        $this->assertSame([['desvincular', '96BR/1', 'caio'], ['vincular', '96BR/1', 'bruno'], ['criar', null, 'zz_baja']], $told($other));
    }

    /** Ana's screen shows a car without a team, and Bruno has just linked it. Ana's press must not undo that unseen. */
    public function testACarThatSomebodyElseJustLinked(): void
    {
        [, $campus] = $this->newSchool();
        $one = $this->newTeam($campus);
        $other = $this->newTeam($campus, ['name' => 'Baja Outra']);
        CarLinks::change('BAJA', '96BR', 1, null, $one, 'bruno');
        $refused = $this->assertRefused(Refused::CONFLICT, fn() => CarLinks::change('BAJA', '96BR', 1, null, $other, 'ana'));
        $this->assertStringStartsWith('bruno mudou', $refused->getMessage());
        // Both wanted the same team: there is nothing to say.
        CarLinks::change('BAJA', '96BR', 1, null, $one, 'ana');
        $this->assertSame($one, $this->teamOfCar('96BR', 1));
    }

    /** A Baja car has no AeroDesign team, and who manages BAJA doesn't reach AERO's cars. */
    public function testTheCarAndTheTeamAreOfTheSameProgram(): void
    {
        [, $campus] = $this->newSchool();
        $baja = $this->newTeam($campus);
        $aero = $this->newTeam($campus, ['name' => 'Aero Lá'], 'AERO');
        $this->assertRefused(Refused::NOT_FOUND, fn() => CarLinks::change('BAJA', '96BR', 1, null, $aero, 'ana'));
        $this->assertRefused(Refused::NOT_FOUND, fn() => CarLinks::change('BAJA', '96AR', 1, null, $baja, 'ana'));
        $this->assertRefused(Refused::NOT_FOUND, fn() => CarLinks::change('BAJA', '96BR', 77, null, $baja, 'ana'));
        $this->assertRefused(Refused::NOT_FOUND, fn() => Teams::save('BAJA', $aero, self::team($campus), 'x', self::manager('BAJA')));
        // A region's event takes the teams of the program above it.
        CarLinks::change('BAJA', '96SU', 1, null, $baja, 'ana');
        $this->assertSame($baja, $this->teamOfCar('96SU', 1));
    }

    /** A team that ever had a car is part of the past: it becomes inactive, and keeps its cars. */
    public function testATeamWithCarsIsNotDeleted(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        CarLinks::change('BAJA', '96BR', 1, null, $team, 'ana');
        $this->assertRefused(Refused::RULE, fn() => Teams::delete('BAJA', $team, self::manager('BAJA')));
        Teams::save('BAJA', $team, self::team($campus, ['active' => false]), Records::version(Records::find(Kind::TEAM, $team)), self::manager('BAJA'));
        $this->assertSame($team, $this->teamOfCar('96BR', 1));
        $this->assertSame([['field' => 'active', 'before' => 'sim', 'after' => 'não']], History::ofTeam($team)[0]['changes']);

        CarLinks::change('BAJA', '96BR', 1, $team, null, 'ana');
        Teams::delete('BAJA', $team, self::manager('BAJA'));
        $this->assertNull(Records::find(Kind::TEAM, $team));
    }

    /** The names of a car are the event's. Neither linking nor renaming the team touches anything else in its row. */
    public function testNothingElseInACarChanges(): void
    {
        $car = fn(): array => array_diff_key($this->rows("SELECT * FROM equipe WHERE evento_id = '96BR' AND equipe_id = 1")[0], ['equipe_permanente_id' => 0]);
        $before = $car();
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus, ['name' => 'Nome Novo', 'social' => array_fill_keys(Fields::NETWORKS, null)]);
        CarLinks::change('BAJA', '96BR', 1, null, $team, 'ana');
        Teams::save('BAJA', $team, self::team($campus, ['name' => 'Outro Nome']), Records::version(Records::find(Kind::TEAM, $team)), self::manager('BAJA'));
        $this->assertSame($before, $car());
    }
}
