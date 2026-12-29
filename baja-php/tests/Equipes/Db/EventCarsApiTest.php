<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Model\ProvaQuery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The cars of an event through the app's API: who may see and change them,
 * and that every answer is as the contract (docs/app-api.yaml) says. CarsTest
 * has the rules. EquipesApiTestCase says who is who.
 */
final class EventCarsApiTest extends EquipesApiTestCase
{
    private const NEW_CAR = ['number' => 9, 'name' => 'Carro 9', 'short_name' => null, 'school' => null, 'short_school' => null, 'city' => null, 'state' => 'SP', 'team_id' => null, 'present' => true];

    /** @return array<string, array{0: string, 1: string, 2: ?array<string, mixed>}> */
    public static function doors(): array
    {
        $car = array_diff_key(self::NEW_CAR, ['number' => 0]) + ['disqualified' => false, 'version' => str_repeat('0', 16), 'reason' => null];
        return [
            'the list' => ['GET', 'cars?evt=96BR', null],
            'the cars of another event' => ['GET', 'cars/repeat?evt=96BR&from=96SU', null],
            'adding' => ['POST', 'cars?evt=96BR', ['cars' => [self::NEW_CAR], 'reason' => null]],
            'one car' => ['GET', 'car?evt=96BR&car=1', null],
            'changing' => ['PUT', 'car?evt=96BR&car=1', $car],
            'deleting' => ['DELETE', 'car?evt=96BR&car=1', ['reason' => null]],
        ];
    }

    /**
     * SITUATION: each action on the cars of 96BR is tried by everybody.
     * EXPECTED: only who manages that event gets in, by a role on it, on its
     * program or on the platform. For all others, 403 and nothing changes.
     */
    #[DataProvider('doors')]
    public function testWhoMayDoIt(string $method, string $address, ?array $body): void
    {
        $this->con->exec("UPDATE evento SET ativo = 1 WHERE evento_id = '96SU'");
        $everything = fn(): array => [$this->rows('SELECT * FROM equipe'), $this->rows('SELECT * FROM equipe_historico')];
        $before = $everything();
        foreach (['sul', 'aero', 'stranger', 'volunteer'] as $name) {
            $this->assertSame(403, $this->call($name, $method, "/api/app/$address", $body)->status, $name);
        }
        $this->assertEquals($before, $everything());
        foreach (['admin', 'baja', 'eventManager'] as $name) {
            // Undone after each one, so that all find the same things there.
            $this->con->beginTransaction();
            $status = $this->call($name, $method, "/api/app/$address", $body)->status;
            $this->con->rollBack();
            $this->assertSame(200, $status, $name);
        }
    }

    /** As the screens do it: add two, change one, delete the other. */
    public function testTheWholeWay(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        $page = $this->call('eventManager', 'GET', '/api/app/cars?evt=96BR')->body;
        $this->assertSame([1, 2, 3], array_column($page['cars'], 'number'));
        // They manage the event and not the program: they choose among its teams, and create none.
        $this->assertFalse($page['can_create_teams']);
        $this->assertTrue($this->call('baja', 'GET', '/api/app/cars?evt=96BR')->body['can_create_teams']);
        $choice = $this->teamIn($page, $team);
        $this->assertSame([null, null], [$choice['campus'], $choice['last_cars'][0]['number']]);

        $answer = $this->call('eventManager', 'POST', '/api/app/cars?evt=96BR', ['cars' => [['team_id' => $team] + self::NEW_CAR, ['number' => 8] + self::NEW_CAR], 'reason' => null]);
        $this->assertSame('done', $answer->body['outcome']);
        $car = $this->call('eventManager', 'GET', '/api/app/car?evt=96BR&car=9')->body['car'];
        $this->assertSame([$team, true], [$car['team_id'], $car['present']]);

        $sent = array_diff_key($car, ['number' => 0]) + ['reason' => null];
        $saved = $this->call('eventManager', 'PUT', '/api/app/car?evt=96BR&car=9', ['present' => false] + $sent)->body;
        $this->assertSame('done', $saved['outcome']);
        // From another screen, still with the first version: what is stored comes by its name, not its number.
        $conflict = $this->call('baja', 'PUT', '/api/app/car?evt=96BR&car=9', ['team_id' => null] + $sent)->body;
        $this->assertSame(['conflict', [['field' => 'team_id', 'stored' => 'Baja Lá'], ['field' => 'present', 'stored' => 'não']]], [$conflict['outcome'], $conflict['conflict']['differences']]);

        $this->assertSame('done', $this->call('eventManager', 'DELETE', '/api/app/car?evt=96BR&car=8', ['reason' => null])->body['outcome']);
        $this->assertSame(404, $this->call('eventManager', 'GET', '/api/app/car?evt=96BR&car=8')->status);
    }

    /** One team of the list, by its id: a developer's database may have others. */
    private function teamIn(array $page, int $team): array
    {
        return array_column($page['teams'], null, 'id')[$team];
    }

    public function testRefusals(): void
    {
        $answer = $this->call('baja', 'POST', '/api/app/cars?evt=96BR', ['cars' => [['number' => 1] + self::NEW_CAR], 'reason' => null]);
        $this->assertSame([422, ['0.number' => 'O número 1 já é de Baja Lá neste evento.']], [$answer->status, $answer->body['fields']]);
        foreach ([[], ['cars' => []], ['cars' => [1]], ['cars' => array_fill(0, 201, self::NEW_CAR)]] as $body) {
            $this->assertSame(422, $this->call('baja', 'POST', '/api/app/cars?evt=96BR', $body)->status);
        }
        // An event of another program, and one that is hidden from who asks.
        $this->con->exec("UPDATE evento SET ativo = 0 WHERE evento_id = '96SU'");
        $this->assertSame(404, $this->call('baja', 'GET', '/api/app/cars/repeat?evt=96BR&from=96AR')->status);
        $this->assertSame(404, $this->call('eventManager', 'GET', '/api/app/cars/repeat?evt=96BR&from=96SU')->status);
        $this->assertSame(200, $this->call('baja', 'GET', '/api/app/cars/repeat?evt=96BR&from=96SU')->status);

        $this->con->exec("INSERT INTO input (evento_id, prova_id, equipe_id, dados) VALUES ('96BR', 'ZZA', 1, '{}')");
        $page = $this->call('baja', 'GET', '/api/app/car?evt=96BR&car=1')->body;
        $this->assertSame(['notas em ' . ProvaQuery::create()->findPk(['96BR', 'ZZA'])->getNome()], $page['kept_by']);
        $this->assertSame('refused', $this->call('admin', 'DELETE', '/api/app/car?evt=96BR&car=1', ['reason' => null])->body['outcome'], 'not even the platform');
    }

    /**
     * SITUATION: a team's last event, 96SU, is one the public doesn't see yet.
     * EXPECTED: who manages the program is offered the team's car of 96SU. Who
     * manages only 96BR isn't told of it, until 96SU is public.
     */
    public function testACarOfAHiddenEventIsNotShown(): void
    {
        [, $campus] = $this->newSchool();
        $team = $this->newTeam($campus);
        $this->con->exec("UPDATE evento SET ativo = 0 WHERE evento_id = '96SU'");
        $this->con->exec("DELETE FROM equipe WHERE evento_id = '96SU' AND equipe_id = 77");
        $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, equipe_permanente_id) VALUES ('96SU', 77, '', 'Escondido', $team)");
        $lastEvent = fn(string $name): ?string => $this->teamIn($this->call($name, 'GET', '/api/app/cars?evt=96BR')->body, $team)['last_cars'][0]['event'];
        $this->assertSame(['96SU', null], [$lastEvent('baja'), $lastEvent('eventManager')]);
        $this->con->exec("UPDATE evento SET ativo = 1 WHERE evento_id = '96SU'");
        $this->assertSame('96SU', $lastEvent('eventManager'));
    }

    public function testTheLinkInInicio(): void
    {
        foreach ([['baja', '96BR', true], ['eventManager', '96BR', true], ['sul', '96SU', true]] as [$name, $event, $may]) {
            $this->assertSame($may, $this->call($name, 'GET', "/api/app/home?evt=$event")->body['can_manage_cars'], "$name in $event");
        }
    }
}
