<?php
declare(strict_types=1);

namespace Baja\Tests\ResultadoOficial\Db;

use Baja\Evento\EventEnding;
use Baja\Model\ProvaQuery;
use Baja\ResultadoOficial\EventCheck;
use Baja\ResultadoOficial\Finishing\Check;
use Baja\ResultadoOficial\Finishing\Finishing;
use Baja\ResultadoOficial\Finishing\Outcome;
use Baja\ResultadoOficial\KnownDifferences;
use Baja\ResultadoOficial\OfficialResults;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;
use Baja\Tests\Support\WritableTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Keeping the published points of an event of full size: that is when it
 * matters most, and when the list of what is kept is long.
 *
 * 80 cars and 12 provas, D01 to D12. Each prova has its table, three tables add
 * up four of them each, and GER has a column for every prova and the total. The
 * formula of now turns the order round, so points and positions differ.
 */
final class FinishingBigEventTest extends JudgeWorldTestCase
{
    protected const EVENT = '14FG';
    private const ALL_CARS = 80;
    private const PROVAS = 12;

    protected function setUp(): void
    {
        $this->cleanUp();
        parent::setUp();
        $world = $this->world;
        $world->execute('DELETE FROM prova WHERE evento_id = ?', [self::EVENT]);
        $world->database->beginTransaction();
        for ($car = JudgeWorld::CARS + 1; $car <= self::ALL_CARS; $car++) {
            $world->execute("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado, presente, desclassificado) VALUES (?, ?, 'ESCOLA DE TESTE', ?, 'SP', 1, 0)", [self::EVENT, $car, 'EQUIPE ' . $car]);
        }
        foreach (self::provas() as $number => $prova) {
            $world->addProva($prova, 'Avaliação dinâmica ' . $number, [
                'inputs' => [['code' => 'T', 'name' => 'Tempo [s]', 'type' => 'number', 'precision' => 2, 'pass' => 1]],
                'min_max' => ['T' => '$T'],
                'pontos' => [$prova . 'PTS' => 'ROUND(100 * $Tmin / $T, 2)'],
            ]);
            $this->addTable($prova, 'Avaliação dinâmica ' . $number, [$prova]);
            for ($car = 1; $car <= self::ALL_CARS; $car++) {
                $world->putScore($prova, $car, ['T' => 20 + $car + $number / 10]);
            }
        }
        foreach (array_chunk(self::provas(), 4) as $index => $provas) {
            $this->addTable('G' . $index, 'Avaliações do grupo ' . ($index + 1), $provas);
        }
        $this->addTable('GER', 'Classificação geral', array_values(self::provas()));
        $world->database->commit();
        JudgeWorld::asInARequest(static function (): void {
            foreach (ProvaQuery::create()->filterByEventoId(self::EVENT)->find() as $prova) {
                $prova->refreshVarsAndPontos();
            }
        });
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        if (WritableTestDatabase::whyUnavailable() === null) {
            foreach (['resultado_oficial', 'evento_arquivamento'] as $table) {
                WritableTestDatabase::separatePdo()->prepare("DELETE FROM $table WHERE evento_id = ?")->execute([self::EVENT]);
            }
        }
    }

    /** @return array<int, string> 1 => D01... */
    private static function provas(): array
    {
        $numbers = range(1, self::PROVAS);
        return array_combine($numbers, array_map(static fn(int $number): string => sprintf('D%02d', $number), $numbers));
    }

    /** With a column for each prova, and their sum. @param list<string> $provas */
    private function addTable(string $id, string $name, array $provas): void
    {
        $points = array_map(static fn(string $prova): string => '$' . $prova . 'PTS', $provas);
        $this->world->addResultado($id, $name, $provas, implode(' + ', $points));
        $columns = [['header' => 'Pos', 'val' => 'Pos'], ['header' => '#', 'val' => 'EquipeNum'], ['header' => 'Equipe', 'val' => 'Equipe']];
        foreach (count($provas) > 1 ? $provas : [] as $index => $prova) {
            $columns[] = ['header' => 'Avaliação dinâmica ' . (int) substr($prova, 1), 'val' => $points[$index]];
        }
        $columns[] = ['header' => 'Total', 'val' => implode(' + ', $points)];
        $this->world->execute('UPDATE resultado SET colunas = ? WHERE resultado_id = ?', [json_encode(['pos' => 'Total', 'colunas' => $columns]), self::EVENT . '_' . $id]);
    }

    private function check(): Check
    {
        return JudgeWorld::asInARequest(static fn(): Check => (new Finishing())->check(self::EVENT));
    }

    private function finish(Check $read): Outcome
    {
        return JudgeWorld::asInARequest(static fn(): Outcome => (new Finishing())->finish(self::EVENT, 'zz_test', $read->fingerprint(), true, 'As fórmulas mudaram depois das provas'));
    }

    /** @return array<string, array{string, int}> the provas whose formula changed, in SQL, and the least bytes of the list */
    public static function changes(): array
    {
        return ['one prova' => ["prova_id = 'D01'", 30_000], 'every prova' => ['TRUE', 300_000]];
    }

    /** The points published until now stay as they are. */
    private function changeFormulas(string $which): void
    {
        $this->world->execute("UPDATE prova SET params = REPLACE(params, '100 * \$Tmin / \$T', '10 + 0.7 * \$T') WHERE evento_id = ? AND $which", [self::EVENT]);
    }

    #[DataProvider('changes')]
    public function testThePublishedPointsOfEveryCarAreKept(string $which, int $least): void
    {
        $this->changeFormulas($which);
        $check = $this->check();
        $this->assertSame([], $check->problems);
        $this->assertCount(self::ALL_CARS, $check->points->cars());

        $outcome = $this->finish($check);
        $this->assertSame(Outcome::DONE, $outcome->result, (string) $outcome->message);
        $warnings = OfficialResults::forApp()->latest(self::EVENT)->warnings;
        // 44 KB and 430 KB when this was written. A TEXT takes 64 KB.
        $bytes = KnownDifferences::bytes($warnings);
        $this->assertGreaterThan($least, $bytes);
        $this->assertLessThan(KnownDifferences::MOST_BYTES / 4, $bytes, 'the limit is far from a real event');
        foreach (range(1, self::ALL_CARS) as $car) {
            $this->assertMatchesRegularExpression("/^Ficaram os pontos publicados\\. .*\\bcarro $car /m", implode("\n", $warnings));
        }
        $this->assertSame([], OfficialResults::forApp()->alterations(self::EVENT));

        $nightly = new EventCheck(self::EVENT);
        $nightly->run();
        $this->assertSame([null, false], [$nightly->error, $nightly->failed()]);
        $this->assertSame([], $nightly->recalculated, 'nothing that is new since the event ended');
    }

    /** A limit there is, and it says so. The name of what is worked out, 60 KB long, is in the list of each car. */
    public function testWhatDoesNotFitIsRefusedAndTheEventStaysOpen(): void
    {
        $this->changeFormulas("prova_id = 'D01'");
        $this->world->execute('UPDATE input SET pontos = JSON_SET(pontos, ?, 1) WHERE evento_id = ? AND prova_id = ?', ['$."' . str_repeat('X', 60000) . '"', self::EVENT, 'D01']);
        $outcome = $this->finish($this->check());
        $this->assertSame(Outcome::REFUSED, $outcome->result);
        $this->assertStringContainsString('não cabem com o resultado', (string) $outcome->message);
        $this->assertNull(OfficialResults::forApp()->latest(self::EVENT));
        $this->assertNull(EventEnding::lastEnd(self::EVENT));
    }
}
