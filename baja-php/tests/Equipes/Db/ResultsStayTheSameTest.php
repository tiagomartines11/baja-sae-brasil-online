<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EquipesEndpoint;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\Response;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Api\Resultados\TorneioEndpoint;
use Baja\Equipes\Import\CarList;
use Baja\Equipes\Import\Importer;
use Baja\Equipes\TopProgram;
use Baja\Model\ResultadoQuery;
use Baja\Results\ResultsConfig;

/**
 * No published result changes because of the registry.
 *
 * Every table, bracket and list of teams of every event of the development
 * database is asked before and after an import that links EVERY car, and they
 * must be equal to the letter. The names in the registry are made different
 * from the events' on purpose: if one of them ever got into a result, this fails.
 *
 * One field is there to change, and is left out of the comparison: which
 * permanent team each car is of, in the list of teams (PublicTeamsTest).
 *
 * All in one transaction that is undone at the end, so nothing stays.
 */
final class ResultsStayTheSameTest extends EquipesDbTestCase
{
    public function testEveryResultIsTheSameWithEveryCarLinked(): void
    {
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant); // as src/bootstrap.php: formulas mention them
        }
        $cars = $this->rows('SELECT evento_id, equipe_id, equipe FROM equipe ORDER BY evento_id, equipe_id');
        $this->assertGreaterThan(500, count($cars), 'the development database is loaded');

        $this->con->beginTransaction();
        try {
            // Whatever other tests left linked, or unlinked by hand, which the import would respect.
            $this->con->exec('UPDATE equipe SET equipe_permanente_id = NULL');
            $this->con->exec('DELETE FROM equipe_historico');
            $before = $this->results();
            $this->assertGreaterThan(100, count($before));
            $broken = array_filter($before, static fn(string $answer): bool => !str_starts_with($answer, '{'));
            $this->assertLessThan(10, count($broken), 'almost all are results, not errors: ' . implode(', ', array_keys($broken)));

            $file = fopen('php://temp', 'r+');
            fputcsv($file, CarList::COLUMNS, escape: '');
            foreach ($cars as $place => $car) {
                $team = $place % 40;
                fputcsv($file, [$car['evento_id'], $car['equipe_id'], trim($car['equipe']), $car['evento_id'][0] . $this->topOf($car['evento_id']) . $team, "Registro $team {$car['evento_id'][0]}", '', "Escola $team", '', '', 'Sede', '', 'Sede', 'SP', 'BR'], escape: '');
            }
            rewind($file);
            [$isUsable, $text] = Importer::run((string) stream_get_contents($file), apply: true);
            $this->assertTrue($isUsable, $text);
            $this->assertSame(0, (int) $this->rows('SELECT COUNT(*) AS n FROM equipe WHERE equipe_permanente_id IS NULL')[0]['n'], $text);

            $after = $this->results();
            foreach ($before as $address => $answer) {
                $this->assertSame($answer, $after[$address], $address);
            }
        } finally {
            $this->con->rollBack();
        }
    }

    private function topOf(string $event): string
    {
        static $programs = null;
        $programs ??= array_column($this->rows('SELECT evento_id, programa_id FROM evento'), 'programa_id', 'evento_id');
        return TopProgram::tree()->topOf($programs[$event]);
    }

    private static function teamsWithoutTheLink(array $params): Response
    {
        $answer = EquipesEndpoint::handle($params);
        $teams = array_map(static fn(array $team): array => array_diff_key($team, ['permanent_team_id' => 0]), $answer->body['teams']);
        return new Response(['teams' => $teams] + $answer->body, $answer->cacheSeconds);
    }

    /** @return array<string, string> what the public API answers, by address */
    private function results(): array
    {
        $answers = [];
        $ask = static function (string $name, callable $handler, array $params) use (&$answers): void {
            try {
                $answer = Endpoint::encode($handler($params)->body);
            } catch (\Throwable $error) {
                $answer = $error::class . ': ' . $error->getMessage(); // a config that is broken stays broken in the same way
            }
            $answers[$name . '?' . http_build_query($params)] = $answer;
        };
        foreach (array_column($this->rows('SELECT DISTINCT evento_id FROM equipe ORDER BY 1'), 'evento_id') as $event) {
            $ask('evento', EventoEndpoint::handle(...), ['evt' => $event]);
            $ask('equipes', self::teamsWithoutTheLink(...), ['evt' => $event]);
        }
        foreach (ResultadoQuery::create()->orderByEventoId()->orderByResultadoId()->find() as $result) {
            $isBracket = ResultsConfig::fromColunas($result->getColunas())->type == 'tournament';
            $ask($isBracket ? 'torneio' : 'resultado', $isBracket ? TorneioEndpoint::handle(...) : ResultadoEndpoint::handle(...), ['evt' => $result->getEventoId(), 'id' => $result->getResultadoId()]);
        }
        return $answers;
    }
}
