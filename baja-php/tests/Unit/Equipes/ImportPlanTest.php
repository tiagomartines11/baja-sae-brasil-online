<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Equipes;

use Baja\Equipes\Fields;
use Baja\Equipes\History;
use Baja\Equipes\Import\CarList;
use Baja\Equipes\Import\Plan;
use Baja\Equipes\Import\Registry;
use PHPUnit\Framework\TestCase;

/**
 * What the import decides to do (Baja\Equipes\Import), without a database.
 *
 * A test writes a small list, says what the database has ("registry"), and
 * looks at the plan. tests/Equipes/Db/ImportTest runs whole imports.
 *
 * Every school, team and event here is invented.
 */
final class ImportPlanTest extends TestCase
{
    /** One car of the list. Whatever a test doesn't say is as here. */
    private static function row(array $changes = []): array
    {
        return array_merge([
            'evento' => '96BR', 'carro' => '1', 'nome_do_carro' => 'Baja Lá', 'equipe_chave' => 'la',
            'equipe' => 'Baja Lá', 'equipe_curto' => '', 'escola' => 'Universidade de Lá', 'escola_curto' => '', 'sigla' => 'ULA',
            'campus' => 'Lá', 'campus_curto' => '', 'cidade' => 'Lá', 'estado' => 'SP', 'pais' => 'BR',
        ], $changes);
    }

    private static function csv(array ...$rows): string
    {
        $file = fopen('php://temp', 'r+');
        fputcsv($file, CarList::COLUMNS, escape: '');
        foreach ($rows as $row) {
            fputcsv($file, $row, escape: '');
        }
        rewind($file);
        return (string) stream_get_contents($file);
    }

    /** What the database has. The events 96BR and 96SU are of BAJA, 96AR of AERO. */
    private static function registry(array $cars = [], array $schools = [], array $campuses = [], array $teams = [], array $lastActions = [], array $imported = []): Registry
    {
        return new Registry(['96BR' => 'BAJA', '96SU' => 'BAJA', '96AR' => 'AERO'], $cars, $schools, $campuses, $teams, $lastActions, $imported);
    }

    private static function car(string $name = 'Baja Lá', ?int $team = null): array
    {
        return ['name' => $name, 'team' => $team];
    }

    private static function plan(string $csv, Registry $registry): Plan
    {
        return Plan::make(CarList::read($csv), $registry);
    }

    /** @return array<string, list<string>> key => the cars to link */
    private static function links(Plan $plan): array
    {
        return array_map(static fn(array $link): array => array_map(static fn($line): string => $line->carId(), $link['cars']), $plan->links);
    }

    /** The team 7, "Baja Lá", of the campus 5 of the school 3, as an import would have made it. */
    private static function known(array $cars, string $teamName = 'Baja Lá', string $schoolName = 'Universidade de Lá', array $lastActions = [], array $imported = []): Registry
    {
        $team = ['program' => 'BAJA', 'campus_id' => 5, 'name' => $teamName, 'short_name' => null, 'founded' => null, 'text' => null, 'site' => null, 'social' => array_fill_keys(Fields::NETWORKS, null), 'active' => true];
        return self::registry(
            $cars,
            [3 => ['name' => $schoolName, 'short_name' => null, 'initials' => 'ULA', 'site' => null, 'active' => true]],
            [5 => ['school_id' => 3, 'name' => 'Lá', 'short_name' => null, 'city' => 'Lá', 'state' => 'SP', 'country' => 'BR', 'active' => true]],
            [7 => $team, 8 => ['name' => 'Baja Outra'] + $team],
            $lastActions,
            $imported
        );
    }

    // ---- Reading the file --------------------------------------------------

    /** A list with anything wrong is refused whole, and every problem is said with its line. */
    public function testWrongCellsAreSaidWithTheirLine(): void
    {
        $list = CarList::read(self::csv(
            self::row(),
            self::row(['evento' => '96br', 'carro' => 'dois']),
            self::row(['carro' => '3', 'equipe' => '', 'estado' => 'NE']),
        ));
        $this->assertCount(4, $list->problems);
        $this->assertStringStartsWith('line 3, evento:', $list->problems[0]);
        $this->assertStringStartsWith('line 3, carro:', $list->problems[1]);
        $this->assertStringStartsWith('line 4, equipe:', $list->problems[2]);
        $this->assertStringStartsWith('line 4, estado:', $list->problems[3]);
    }

    /** The usual accidents of a spreadsheet: semicolons, another encoding, nothing at all. */
    public function testAFileThatIsNotTheList(): void
    {
        $good = self::csv(self::row());
        $this->assertStringContainsString('first line must be exactly', CarList::read(str_replace(',', ';', $good))->problems[0]);
        $this->assertStringContainsString('UTF-8', CarList::read(mb_convert_encoding($good, 'Windows-1252', 'UTF-8'))->problems[0]);
        $this->assertStringContainsString('empty', CarList::read("\n")->problems[0]);
        // Excel puts an invisible mark at the start of "CSV UTF-8". That one is fine.
        $this->assertSame([], CarList::read("\xEF\xBB\xBF" . $good)->problems);
    }

    public function testACarWithTwoTeamsStopsEverything(): void
    {
        $list = CarList::read(self::csv(self::row(), self::row(['equipe_chave' => 'outra', 'equipe' => 'Outra'])));
        $this->assertSame(['lines 2 and 3: the car 96BR/1 has two teams, "la" and "outra".'], $list->problems);
        $this->assertStringContainsString('is there twice', CarList::read(self::csv(self::row(), self::row()))->problems[0]);
    }

    /** One key is one team: the same name, school and campus in all its lines. */
    public function testLinesThatContradictEachOther(): void
    {
        $with = static fn(array $changes): array => CarList::read(self::csv(self::row(), self::row(['carro' => '2'] + $changes)))->problems;
        $this->assertStringContainsString('the team "la" has two names', $with(['equipe' => 'Baja Cá'])[0]);
        $this->assertStringContainsString('or has two cities', $with(['equipe_chave' => 'x', 'equipe' => 'X', 'cidade' => 'Cá'])[0]);
        $this->assertStringContainsString('or has two short names or initials', $with(['equipe_chave' => 'x', 'equipe' => 'X', 'sigla' => 'ULÁ'])[0]);
        // The database could not have both spellings: they differ only in the accent.
        $this->assertStringContainsString('is written in two ways', $with(['equipe_chave' => 'x', 'equipe' => 'X', 'escola' => 'Universidade de La'])[0]);
    }

    // ---- What is created and linked ----------------------------------------

    /** The first run: a school, its campus and a team for all the cars with the key, two of them in one event. */
    public function testAnEmptyDatabase(): void
    {
        $plan = self::plan(
            self::csv(self::row(), self::row(['carro' => '2']), self::row(['evento' => '96SU'])),
            self::registry(['96BR/1' => self::car(), '96BR/2' => self::car(), '96SU/1' => self::car()])
        );
        $this->assertSame([], $plan->problems);
        $this->assertCount(1, $plan->newSchools);
        $this->assertCount(1, $plan->newCampuses);
        $this->assertSame('BAJA', $plan->newTeams['la']['program'], 'from the events: 96SU is of a region, and BAJA is above it');
        $this->assertSame(['la' => ['96BR/1', '96BR/2', '96SU/1']], self::links($plan));
    }

    /** A key made only of digits is a key like any other. PHP turns such an array key into a number. */
    public function testAKeyMayBeANumber(): void
    {
        $plan = self::plan(self::csv(self::row(['equipe_chave' => '12'])), self::registry(['96BR/1' => self::car()]));
        $this->assertSame('12', $plan->links['12']['team'], 'a text: an integer would be the id of a team that exists');
    }

    /** One team has one program. The same people with a Baja and an AeroDesign team are two teams, with two keys. */
    public function testATeamInTwoProgramsStopsEverything(): void
    {
        $plan = self::plan(self::csv(self::row(), self::row(['evento' => '96AR'])), self::registry(['96BR/1' => self::car(), '96AR/1' => self::car()]));
        $this->assertStringContainsString('has cars in two programs, BAJA and AERO', $plan->problems[0]);
    }

    public function testTwoKeysForOneTeamStopEverything(): void
    {
        $plan = self::plan(self::csv(self::row(), self::row(['carro' => '2', 'equipe_chave' => 'la2'])), self::registry(['96BR/1' => self::car(), '96BR/2' => self::car()]));
        $this->assertStringContainsString('two keys for the team', $plan->problems[0]);
    }

    /** SITUATION: the database has "Itajubá" and the list "Itajuba". EXPECTED: stop and say it; no second school, no silent choice. */
    public function testASchoolThatTheDatabaseSpellsInAnotherWay(): void
    {
        $plan = self::plan(self::csv(self::row(['escola' => 'Universidade de La'])), self::known(['96BR/1' => self::car()]));
        $this->assertSame(['line 2: "Universidade de La" is "Universidade de Lá" in the database. Write it the same way in both.'], $plan->problems);
    }

    /** A team typed on the screens before the import is found by its name and used. */
    public function testATeamThatIsThereAlreadyIsUsed(): void
    {
        $plan = self::plan(self::csv(self::row()), self::known(['96BR/1' => self::car()]));
        $this->assertSame([[], [], []], [$plan->newSchools, $plan->newCampuses, $plan->newTeams]);
        $this->assertSame(7, $plan->links['la']['team']);
    }

    // ---- What is only told -------------------------------------------------

    public function testCarsAndEventsThatTheDatabaseDoesNotHave(): void
    {
        $plan = self::plan(
            self::csv(self::row(), self::row(['carro' => '99']), self::row(['evento' => '03SU']), self::row(['evento' => '03SU', 'carro' => '2']), self::row(['evento' => '04BR'])),
            self::registry(['96BR/1' => self::car(), '96BR/50' => self::car('Alguém')])
        );
        $this->assertSame(['03SU' => 2, '04BR' => 1], $plan->missingEvents, 'counted, not one line for each');
        $this->assertSame(['96BR/99'], $plan->missingCars);
        $this->assertSame(['96BR' => ['96BR/50']], $plan->notInList);
        $this->assertSame(['la' => ['96BR/1']], self::links($plan));
    }

    /** No car of the team can be linked, so there is nothing to say which program it is of: it is not created. */
    public function testATeamOnlyInMissingEventsIsNotCreated(): void
    {
        $plan = self::plan(self::csv(self::row(['evento' => '03SU'])), self::registry());
        $this->assertTrue($plan->changesNothing());
    }

    /** The name says whether the number is the same car. Spaces at the ends don't count. */
    public function testACarWithAnotherNameIsLeftAlone(): void
    {
        $plan = self::plan(self::csv(self::row(), self::row(['carro' => '2'])), self::registry(['96BR/1' => self::car(' Baja Lá '), '96BR/2' => self::car('Baja lá')]));
        $this->assertSame(['la' => ['96BR/1']], self::links($plan));
        $this->assertSame(['96BR/2: the list calls it "Baja Lá" and the database "Baja lá"'], $plan->leftAlone);
    }

    public function testATestCarIsOnlyCounted(): void
    {
        $plan = self::plan(self::csv(self::row(['equipe_chave' => '', 'equipe' => '', 'escola' => '', 'campus' => '', 'pais' => ''])), self::registry(['96BR/1' => self::car()]));
        $this->assertSame(1, $plan->testCars);
        $this->assertSame([], $plan->notInList, 'it is in the list, so nobody has to look at it');
        $this->assertTrue($plan->changesNothing());
    }

    public function testNamesThatLookAlikeArePointedOut(): void
    {
        $plan = self::plan(
            self::csv(self::row(), self::row(['carro' => '2', 'equipe_chave' => 'x', 'escola' => 'Univercidade de Lá'])),
            self::registry(['96BR/1' => self::car(), '96BR/2' => self::car()])
        );
        $this->assertSame([], $plan->problems, 'it may be right, so it doesn\'t stop');
        $this->assertSame(['schools: "Univercidade de Lá" and "Universidade de Lá"'], $plan->lookAlike);
    }

    // ---- The second run, and what people did in between --------------------

    public function testTheSecondRunChangesNothing(): void
    {
        $plan = self::plan(self::csv(self::row()), self::known(['96BR/1' => self::car(team: 7)], lastActions: ['96BR/1' => History::IMPORTED], imported: ['96BR/1' => 7]));
        $this->assertTrue($plan->changesNothing());
        $this->assertSame(1, $plan->alreadyLinked);
        $this->assertSame([[], []], [$plan->leftAlone, $plan->keptDifferent]);
    }

    /**
     * SITUATION: after the import somebody renamed the team and the school, and
     * then the list gets one more car of the team, and a new team of the school.
     * EXPECTED: both go to the renamed records. Nothing is created twice and
     * nothing gets its old name back; the difference is told.
     */
    public function testRenamedOnTheScreensSince(): void
    {
        $plan = self::plan(
            self::csv(self::row(), self::row(['carro' => '2']), self::row(['carro' => '3', 'equipe_chave' => 'la2', 'equipe' => 'Baja Lá 2'])),
            self::known(
                ['96BR/1' => self::car(team: 7), '96BR/2' => self::car(), '96BR/3' => self::car()],
                'Baja Renomeada', 'Universidade Renomeada', ['96BR/1' => History::IMPORTED], ['96BR/1' => 7]
            )
        );
        $this->assertSame([[], []], [$plan->newSchools, $plan->newCampuses]);
        $this->assertSame(5, $plan->newTeams['la2']['campus']);
        $this->assertSame(['la' => ['96BR/2'], 'la2' => ['96BR/3']], self::links($plan));
        $this->assertSame([
            'team "Baja Renomeada": the list has name "Baja Lá" and the database "Baja Renomeada"',
            'school "Universidade Renomeada": the list has name "Universidade de Lá" and the database "Universidade Renomeada"',
        ], $plan->keptDifferent);
    }

    /** A person moved one car to another team and took the team from another. The list doesn't undo it. */
    public function testWhatAPersonDidStays(): void
    {
        $plan = self::plan(
            self::csv(self::row(), self::row(['carro' => '2']), self::row(['carro' => '3'])),
            self::known(
                ['96BR/1' => self::car(team: 7), '96BR/2' => self::car(team: 8), '96BR/3' => self::car()],
                lastActions: ['96BR/1' => History::IMPORTED, '96BR/2' => History::LINKED, '96BR/3' => History::UNLINKED],
                imported: ['96BR/1' => 7, '96BR/2' => 7, '96BR/3' => 7]
            )
        );
        $this->assertTrue($plan->changesNothing());
        $this->assertSame([
            '96BR/2: somebody linked it to "Baja Outra" (8), and the list says "la"',
            '96BR/3: somebody took its team away, and the list says "la"',
        ], $plan->leftAlone);
    }

    /** People linked the cars of one key to two teams before any import. Which is right? Not for a program to say. */
    public function testCarsOfOneKeyInTwoTeams(): void
    {
        $plan = self::plan(
            self::csv(self::row(), self::row(['carro' => '2']), self::row(['carro' => '3'])),
            self::known(['96BR/1' => self::car(team: 7), '96BR/2' => self::car(team: 8), '96BR/3' => self::car()])
        );
        $this->assertTrue($plan->changesNothing());
        $this->assertSame(['all of "la": its cars are in different teams, "Baja Lá" (7) and "Baja Outra" (8)'], $plan->leftAlone);
    }
}
