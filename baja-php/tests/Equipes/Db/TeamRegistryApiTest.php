<?php
declare(strict_types=1);

namespace Baja\Tests\Equipes\Db;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Support\AppContract;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The registry through the app's API: who may see and change it, and that
 * every answer is as the contract (docs/app-api.yaml) says.
 *
 * WHO IS WHO
 *
 *   admin         manages everything (platform_admin)
 *   baja          manages the program BAJA (program_manager)
 *   sul           manages BAJA_SU, a region of BAJA
 *   aero          manages the program AERO
 *   eventManager  manages the event 96BR, and so the cars in it
 *   stranger      is logged in and has nothing
 *   volunteer     has a forum account only
 *
 * The requests go through the real Dispatcher and the real list of endpoints;
 * only the web server and the forum's session are left out.
 */
final class TeamRegistryApiTest extends EquipesDbTestCase
{
    /** @var array<string, mixed> */
    private array $cookies = [];
    private string|false $cookiePrefix = false;
    private int $school;
    private int $campus;
    private int $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = $_COOKIE;
        // The forum's cookie names start with this; CI has no forum, so no name.
        $this->cookiePrefix = getenv('PHPBB_COOKIE_PREFIX');
        if ((string) $this->cookiePrefix === '') {
            putenv('PHPBB_COOKIE_PREFIX=fake');
        }
        $_COOKIE[getenv('PHPBB_COOKIE_PREFIX') . '_sid'] = 'made-up-session-id';
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('baja'), 'program_manager', ScopeNode::programa('BAJA'));
        $this->giveDirectly($this->user('sul'), 'program_manager', ScopeNode::programa('BAJA_SU'));
        $this->giveDirectly($this->user('aero'), 'program_manager', ScopeNode::programa('AERO'));
        $this->giveDirectly($this->user('eventManager'), 'event_manager', ScopeNode::evento('96BR'));
        $this->user('stranger');
        [$this->school, $this->campus] = $this->newSchool();
        $this->team = $this->newTeam($this->campus);
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        putenv($this->cookiePrefix === false ? 'PHPBB_COOKIE_PREFIX' : 'PHPBB_COOKIE_PREFIX=' . $this->cookiePrefix);
        Authorization::useServices(null);
        parent::tearDown();
    }

    /** One request, as $name. Checked against the contract, whatever the answer. */
    private function call(string $name, string $method, string $address, ?array $body = null): Answer
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $caller = $name === 'volunteer'
            ? new Caller(9002, 'zz_volunteer', null)
            : new Caller(9001, "zzrbac_$name", UserQuery::create()->findPk($this->user($name)));
        $dispatcher = new Dispatcher(Endpoints::all(), static fn(): Caller => $caller, new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]));
        [$path, $query] = explode('?', $address . '?', 3);
        $answer = $dispatcher->respond([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $address,
            'QUERY_STRING' => $query,
            'HTTP_X_CSRF_TOKEN' => SessionToken::current(),
            'CONTENT_TYPE' => 'application/json',
        ], $body === null ? '' : (string) json_encode($body ?: new \stdClass()));
        AppContract::assertAnswer($method, $path, $answer->status, (string) json_encode($answer->body));
        return $answer;
    }

    /**
     * Every endpoint. {team}, {school} and {campus} are the ones made above.
     *
     * @return array<string, array{0: string, 1: string, 2: ?array<string, mixed>}>
     */
    public static function doors(): array
    {
        $school = self::school(['name' => 'Outra Universidade']);
        return [
            'the list' => ['GET', 'teams?prog=BAJA', null],
            'the cars without a team' => ['GET', 'teams/unlinked?prog=BAJA', null],
            'a team' => ['GET', 'team?prog=BAJA&id={team}', null],
            'creating a team' => ['POST', 'team?prog=BAJA', ['campus_id' => '{campus}'] + self::team(0, ['name' => 'Baja Nova', 'social' => new \stdClass()])],
            'changing a team' => ['PUT', 'team?prog=BAJA&id={team}', ['campus_id' => '{campus}', 'version' => str_repeat('0', 16)] + self::team(0)],
            'deleting a team' => ['DELETE', 'team?prog=BAJA&id={team}', []],
            'linking a car' => ['POST', 'team/car?prog=BAJA', ['event' => '96BR', 'car' => 1, 'seen' => null, 'team' => '{team}']],
            'creating a school' => ['POST', 'school?prog=BAJA', $school + ['campus' => self::campus()]],
            'changing a school' => ['PUT', 'school?prog=BAJA&id={school}', $school + ['version' => str_repeat('0', 16)]],
            'deleting a school' => ['DELETE', 'school?prog=BAJA&id={school}', []],
            'adding a campus' => ['POST', 'campus?prog=BAJA&school={school}', self::campus(['name' => 'Norte'])],
            'changing a campus' => ['PUT', 'campus?prog=BAJA&id={campus}', self::campus(['name' => 'Sul']) + ['version' => str_repeat('0', 16)]],
            'deleting a campus' => ['DELETE', 'campus?prog=BAJA&id={campus}', []],
        ];
    }

    /**
     * SITUATION: each action on the teams of BAJA is tried by everybody.
     * EXPECTED: only who manages BAJA gets in, or the platform. Whoever manages
     * a region, another program or one event gets 403, and nothing changes.
     */
    #[DataProvider('doors')]
    public function testWhoMayDoIt(string $method, string $address, ?array $body): void
    {
        $ids = ['{team}' => $this->team, '{school}' => $this->school, '{campus}' => $this->campus];
        $address = '/api/app/' . strtr($address, $ids);
        $body = $body === null ? null : array_map(static fn(mixed $value): mixed => is_string($value) ? $ids[$value] ?? $value : $value, $body);
        $everything = fn(): array => array_map(fn(string $table): array => $this->rows("SELECT * FROM $table"), ['instituicao', 'campus', 'equipe_permanente', 'equipe_historico', 'equipe']);

        $before = $everything();
        foreach (['sul', 'aero', 'eventManager', 'stranger', 'volunteer'] as $name) {
            $this->assertSame(403, $this->call($name, $method, $address, $body)->status, $name);
        }
        $this->assertEquals($before, $everything());
        foreach (['admin', 'baja'] as $name) {
            // Undone after each one, so that both find the same things there.
            $this->con->beginTransaction();
            $status = $this->call($name, $method, $address, $body)->status;
            $this->con->rollBack();
            $this->assertSame(200, $status, $name);
        }
    }

    /** A region has no teams of its own: who manages it is told where they are. */
    public function testARegionHasNoRegistry(): void
    {
        $answer = $this->call('sul', 'GET', '/api/app/teams?prog=BAJA_SU');
        $this->assertSame([404, 'As equipes permanentes ficam no programa BAJA.'], [$answer->status, $answer->body['error']]);
    }

    /** From nothing to a car with a team, as the screens do it. */
    public function testTheWholeWay(): void
    {
        $made = $this->call('baja', 'POST', '/api/app/school?prog=BAJA', self::school(['name' => 'Escola Nova']) + ['campus' => self::campus(['name' => 'Cá'])])->body;
        $this->assertSame('done', $made['outcome']);
        $schools = array_column($this->call('baja', 'GET', '/api/app/teams?prog=BAJA')->body['schools'], null, 'id');
        $campus = $schools[$made['id']]['campuses'][0]['id'];

        $team = $this->call('baja', 'POST', '/api/app/team?prog=BAJA', self::team($campus, ['name' => 'Baja Nova', 'social' => ['instagram' => 'https://example.com/nova', 'facebook' => null, 'youtube' => null, 'linkedin' => null, 'tiktok' => null]]))->body['id'];
        $this->call('baja', 'POST', '/api/app/team/car?prog=BAJA', ['event' => '96BR', 'car' => 2, 'seen' => null, 'team' => $team]);

        $page = $this->call('baja', 'GET', "/api/app/team?prog=BAJA&id=$team")->body;
        $this->assertSame('https://example.com/nova', $page['team']['social']['instagram']);
        $this->assertSame(['96BR', 2, 'Baja Lá 2'], [$page['cars'][0]['event']['id'], $page['cars'][0]['car'], $page['cars'][0]['name']]);
        $this->assertSame(['vincular', 'criar'], array_column($page['history'], 'action'));
        $this->assertSame('zzrbac_baja', $page['history'][0]['username']);
    }

    /** The answers to a save that didn't happen: wrong field, conflict, a rule, somebody else's, and one that is gone. */
    public function testRefusals(): void
    {
        $address = "/api/app/team?prog=BAJA&id=$this->team";
        $team = self::team($this->campus, ['social' => ['instagram' => null, 'facebook' => null, 'youtube' => null, 'linkedin' => null, 'tiktok' => null]]);

        $answer = $this->call('baja', 'PUT', $address, ['name' => '', 'version' => str_repeat('0', 16)] + $team);
        $this->assertSame([422, ['name' => 'Preencha o nome.']], [$answer->status, $answer->body['fields']]);

        $answer = $this->call('baja', 'PUT', $address, ['name' => 'Baja Mudada', 'version' => str_repeat('0', 16)] + $team)->body;
        $this->assertSame('conflict', $answer['outcome']);
        $this->assertSame([['field' => 'name', 'stored' => 'Baja Lá']], $answer['conflict']['differences']);
        // Saving again with the mark that came is on purpose.
        $saved = $this->call('baja', 'PUT', $address, ['name' => 'Baja Mudada', 'version' => $answer['conflict']['version']] + $team)->body;
        $this->assertSame('done', $saved['outcome']);
        // The same screen goes on saving, with the mark of what it has just saved.
        $this->assertSame($saved['version'], $this->call('baja', 'GET', $address)->body['team']['version']);
        $this->assertSame('done', $this->call('baja', 'PUT', $address, ['name' => 'Baja Lá', 'version' => $saved['version']] + $team)->body['outcome']);

        $this->assertSame('refused', $this->call('baja', 'DELETE', "/api/app/school?prog=BAJA&id=$this->school", [])->body['outcome']);

        // AERO has a team there too: who manages only BAJA is told so.
        $this->newTeam($this->campus, ['name' => 'Aero'], 'AERO');
        $answer = $this->call('baja', 'PUT', "/api/app/school?prog=BAJA&id=$this->school", self::school(['initials' => 'X']) + ['version' => str_repeat('0', 16)]);
        $this->assertSame(403, $answer->status);
        $this->assertStringContainsString('AERO', $answer->body['error']);

        $this->assertSame(404, $this->call('baja', 'GET', '/api/app/team?prog=BAJA&id=999999999')->status);
        $this->assertSame(422, $this->call('baja', 'POST', '/api/app/team/car?prog=BAJA', ['event' => '96BR', 'car' => '1', 'seen' => null, 'team' => 1])->status);
    }

    /** Início shows the way in only to who may use it, in the events of their program and of its regions. */
    public function testTheLinkInInicio(): void
    {
        foreach ([['baja', '96BR', 'BAJA'], ['baja', '96SU', 'BAJA'], ['sul', '96SU', null], ['eventManager', '96BR', null]] as [$name, $event, $program]) {
            $this->assertSame($program, $this->call($name, 'GET', "/api/app/home?evt=$event")->body['teams_program'], "$name in $event");
        }
    }
}
