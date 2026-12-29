<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\EventoEndpoint;
use Baja\Api\Resultados\EventosEndpoint;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Equipes\Cars;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Fórmula event from its creation to its published results, through the
 * same pages and code the organisers use (BAJAAPP-96).
 *
 * WHY
 *
 * The next Fórmula SAE is meant to be run on this system as it is. Every
 * page was written with Baja in mind, and some of them only worked for
 * Baja's event codes. This test does what the organisers will do, in order,
 * and at each step checks that the page accepted it:
 *
 *   1. the platform administrator creates the event 96FO in the program
 *      Fórmula SAE, and lists it;
 *   2. they add two cars (as the app's screen does), a judged event ("prova") and its results table;
 *   3. a judge with a role on that prova opens the event's judge area and
 *      enters the scores;
 *   4. the public sees the table: on the results site and through the API,
 *      at Fórmula's address. Baja's list does not mention the event.
 *
 * All the names are made up. The event is deleted at the end, with
 * everything in it.
 */
#[Group('rbac')]
final class FormulaFromCreationToResultsTest extends RbacPageTestCase
{
    private const EVENT = '96FO';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeEvent();
        // Formulas mention these bare words; src/bootstrap.php defines them.
        foreach (['Pos', 'EquipeNum', 'Equipe'] as $constant) {
            defined($constant) || define($constant, $constant);
        }
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SITE_PROGRAMA']);
        $this->removeEvent();
        parent::tearDown();
    }

    private function removeEvent(): void
    {
        $this->con->exec("DELETE FROM evento WHERE evento_id = '" . self::EVENT . "'");
    }

    /** Sends an administrator's form in the event and checks it was saved: the page moves on to a list. */
    private function save(string $page, string $newParameter, array $fields): void
    {
        $answer = $this->submitAs('admin', self::EVENT, $page, [$newParameter => 'true'], ['act' => 'Salvar'] + $fields);
        $this->assertSame(302, $answer['status'], $page . ': ' . strip_tags($answer['body']));
        $this->assertStringStartsWith('admin_', $answer['location'], $page);
    }

    /** @return array<string, mixed> the API's answer at an address of this program */
    private static function api(string $endpoint, string $query, string $site): array
    {
        $_SERVER['SITE_PROGRAMA'] = $site;
        [$status, , $json] = Endpoint::respond($endpoint::PARAMS, $query, '', [$endpoint, 'handle'], static function (\Throwable $e): void {
            throw $e;
        });
        self::assertSame(200, $status, $json);
        return json_decode($json, true);
    }

    public function testAFormulaEventFromItsCreationToItsPublishedResults(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());

        // 1. The event. Its page is opened at an address that names none:
        // the event does not exist yet.
        $created = $this->submitAs('admin', '', 'evento.php', ['novo' => 'true'], [
            'act' => 'Salvar', 'evento_id' => self::EVENT, 'programa_id' => 'FORMULA', 'programa' => 'Nacional',
            'titulo' => 'Formula de teste', 'nome' => 'Competição de teste', 'ano' => '2099', 'carga_horaria' => '10',
            'menu' => '[{"Estáticos": ["96FO_CST"]}]', 'ativo' => '1', 'data' => '', 'data_inicio' => '2099-03-10', 'data_fim' => '2099-03-12',
            'local' => '', 'presidente' => '', 'mandato' => '',
        ]);
        $this->assertSame('admin_eventos.php', $created['location'], strip_tags($created['body']));

        // 2. What is in it.
        Cars::add(self::EVENT, array_map(static fn(array $car): array => [
            'number' => $car[0], 'name' => $car[1], 'short_name' => 'INVENTADA', 'school' => 'ESCOLA INVENTADA', 'short_school' => 'EI',
            'city' => 'Cidade', 'state' => 'SP', 'team_id' => null, 'present' => true,
        ], [[7, 'EQUIPE INVENTADA A'], [107, 'EQUIPE INVENTADA B']]), null, 'admin');
        $this->save('prova.php', 'nova', [
            'prova_id' => 'CST', 'nome' => 'Custos',
            'params' => '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number", "precision": 2}], "pontos": {"CSTPTS": "$NOTA"}}',
        ]);
        $this->save('resultado.php', 'novo', [
            'resultado_id' => '96FO_CST', 'nome' => 'Custos', 'inputs' => 'CST',
            'colunas' => '{"pos": "Pontos", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$CSTPTS", "header": "Pontos"}]}',
        ]);

        // 3. The judge, who has a role on this prova and nowhere else.
        $this->giveDirectly($this->user('judge'), 'judge', ScopeNode::prova(self::EVENT, 'CST'));
        $home = $this->openAs('judge', self::EVENT, 'index.php');
        $this->assertStringContainsString('dashboard.php?p=CST', $home['body']);
        foreach ([7 => '80', 107 => '95.5'] as $number => $score) {
            $entry = ['p' => 'CST', 't' => (string) $number];
            $this->assertSame(200, $this->openAs('judge', self::EVENT, 'entry.php', $entry)['status']);
            $saved = $this->submitAs('judge', self::EVENT, 'save_entry.php', $entry, ['submit' => 'Salvar', 'NOTA' => $score]);
            $this->assertSame(302, $saved['status'], strip_tags($saved['body']));
        }

        // 4. The public. Team 107 scored more, so it is first.
        $page = $this->runPage(['dir' => 'resultados', 'page' => 'prova.php', 'username' => '', 'event' => self::EVENT, 'get' => ['id' => '96FO_CST'], 'post' => []]);
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('EQUIPE INVENTADA B', $page['body']);
        $this->assertStringContainsString('95.5', $page['body']);

        $list = self::api(EventosEndpoint::class, '', 'FORMULA');
        $this->assertContains(self::EVENT, array_column(array_column($list['events'], 'event'), 'id'));
        $event = self::api(EventoEndpoint::class, 'evt=96FO', 'FORMULA');
        $this->assertSame('FORMULA', $event['event']['program']['id']);
        $this->assertSame([['96FO_CST', 'Estáticos']], array_map(fn($r) => [$r['id'], $r['group']], $event['resultados']));
        $table = self::api(ResultadoEndpoint::class, 'evt=96FO&id=96FO_CST', 'FORMULA');
        $this->assertSame([[1, 107], [2, 7]], array_map(fn($row) => [$row['position'], $row['team']['number']], $table['rows']));

        $bajas = self::api(EventosEndpoint::class, '', 'BAJA');
        $this->assertNotContains(self::EVENT, array_column(array_column($bajas['events'], 'event'), 'id'));
    }
}
