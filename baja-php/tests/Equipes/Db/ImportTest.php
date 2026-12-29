<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Equipes\Import\CarList;
use Baja\Equipes\Import\Importer;
use Baja\Equipes\Kind;
use Baja\Equipes\Records;
use Baja\Equipes\Teams;

/**
 * Whole imports, on the database: a trial, a first run, and a second run that
 * changes nothing. What the import decides in each case is in
 * tests/Unit/Equipes/ImportPlanTest.
 */
final class ImportTest extends EquipesDbTestCase
{
    /** Two teams, one of them with two cars in 96BR; a test car; an event that nobody has. All invented. */
    private const LIST = [
        ['96BR', '1', 'Baja Lá', 'la', 'Baja Lá', 'Lá', 'Universidade de Lá', 'U. de Lá', 'ULA', 'Cidade de Lá', '', 'Cidade de Lá', 'SP', 'BR'],
        ['96BR', '2', 'Baja Lá 2', 'la', 'Baja Lá', 'Lá', 'Universidade de Lá', 'U. de Lá', 'ULA', 'Cidade de Lá', '', 'Cidade de Lá', 'SP', 'BR'],
        ['96SU', '1', 'Baja Lá', 'la', 'Baja Lá', 'Lá', 'Universidade de Lá', 'U. de Lá', 'ULA', 'Cidade de Lá', '', 'Cidade de Lá', 'SP', 'BR'],
        ['96BR', '3', 'Baja Cá', 'ca', 'Baja Cá', '', 'Universidad de Acá', '', '', 'Ciudad Inventada', '', 'Ciudad Inventada', '', 'AR'],
        ['96AR', '1', 'Aero Lá', 'la-aero', 'Aero Lá', '', 'Universidade de Lá', 'U. de Lá', 'ULA', 'Cidade de Lá', '', 'Cidade de Lá', 'SP', 'BR'],
        ['96SE', '50', 'Carro de teste', '', '', '', '', '', '', '', '', '', '', ''],
        ['03ZZ', '7', 'Baja Lá', 'la', 'Baja Lá', 'Lá', 'Universidade de Lá', 'U. de Lá', 'ULA', 'Cidade de Lá', '', 'Cidade de Lá', 'SP', 'BR'],
    ];

    private static function csv(array $rows = self::LIST): string
    {
        return implode("\n", array_map(static fn(array $row): string => implode(',', $row), [CarList::COLUMNS, ...$rows])) . "\n";
    }

    /** @return array<string, mixed> all the tables that an import may write to */
    private function everything(): array
    {
        return array_map(fn(string $table): array => $this->rows("SELECT * FROM $table"), ['instituicao', 'campus', 'equipe_permanente', 'equipe_historico', 'equipe']);
    }

    /** Without --apply it says what it would do, and does none of it. */
    public function testATrialWritesNothing(): void
    {
        $before = $this->everything();
        [$isUsable, $text] = Importer::run(self::csv(), apply: false);
        $this->assertTrue($isUsable);
        $this->assertStringStartsWith('Trial: nothing is written.', $text);
        $this->assertStringContainsString('Would write: 2 schools, 2 campuses, 3 teams, 5 links.', $text);
        $this->assertStringContainsString("The database doesn't have 1 event of the list, with 1 car:\n  03ZZ", $text);
        $this->assertSame($before, $this->everything());
    }

    public function testTheFirstRunAndTheSecond(): void
    {
        [$isUsable, $text] = Importer::run(self::csv(), apply: true);
        $this->assertTrue($isUsable, $text);
        $this->assertStringContainsString('Written: 2 schools, 2 campuses, 3 teams, 5 links.', $text);

        $team = $this->teamOfCar('96BR', 1);
        $this->assertNotNull($team);
        $this->assertSame([$team, $team], [$this->teamOfCar('96BR', 2), $this->teamOfCar('96SU', 1)], 'one team, two cars in 96BR');
        $aero = $this->teamOfCar('96AR', 1);
        $this->assertSame('AERO', Records::find(Kind::TEAM, $aero)['program'], 'the program comes from the event');
        $this->assertSame(Records::find(Kind::TEAM, $team)['campus_id'], Records::find(Kind::TEAM, $aero)['campus_id'], 'one school for both programs');
        $campus = Records::find(Kind::CAMPUS, Records::find(Kind::TEAM, $this->teamOfCar('96BR', 3))['campus_id']);
        $this->assertSame([null, 'AR'], [$campus['state'], $campus['country']]);
        $this->assertSame(array_fill(0, 12, ['importar', 'importação do CSV']), array_map(static fn(array $line): array => [$line[2], $line[3]], $this->history()));

        $after = $this->everything();
        [, $text] = Importer::run(self::csv(), apply: true);
        $this->assertStringEndsWith("7 lines read: 5 cars already linked, 1 test car without a team.\nNothing to change.\n", $text);
        $this->assertSame($after, $this->everything(), 'the second run changed nothing, not even the history');
    }

    /** What somebody corrected on the screens after the first run is still so after the second. */
    public function testACorrectionSurvivesAnotherRun(): void
    {
        Importer::run(self::csv(), apply: true);
        $team = $this->teamOfCar('96BR', 1);
        $typed = array_diff_key(Records::find(Kind::TEAM, $team), ['program' => 0]);
        Teams::save('BAJA', $team, ['name' => 'Baja de Lá'] + $typed, Records::version(Records::find(Kind::TEAM, $team)), self::manager('BAJA'));

        $after = $this->everything();
        [, $text] = Importer::run(self::csv(), apply: true);
        $this->assertSame($after, $this->everything());
        $this->assertStringContainsString('team "Baja de Lá": the list has name "Baja Lá" and the database "Baja de Lá"', $text);
    }

    /** One wrong line and none of the others is written. */
    public function testAListWithAProblemWritesNothing(): void
    {
        $before = $this->everything();
        $rows = self::LIST;
        $rows[3][13] = 'Argentina';
        [$isUsable, $text] = Importer::run(self::csv($rows), apply: true);
        $this->assertFalse($isUsable);
        $this->assertStringContainsString('line 5, pais: Use as duas letras do país', $text);
        $this->assertSame($before, $this->everything());
    }

    /** The command itself: standard input, the exit code, and an option that it doesn't know. */
    public function testTheCommand(): void
    {
        $run = static function (string $input, string ...$options): array {
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/scripts/importar-equipes.php', ...$options], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
            [$out, $error] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
            return [proc_close($process), $out, $error];
        };
        [$code, $out] = $run(self::csv());
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Would write: 2 schools', $out);

        [$code, $out, $error] = $run("evento,carro\n96BR,1\n", '--apply');
        $this->assertSame([1, ''], [$code, $out]);
        $this->assertStringContainsString('The first line must be exactly', $error);

        $this->assertSame(2, $run(self::csv(), '--aplicar')[0]);
        $this->assertSame([], $this->history());
    }
}
