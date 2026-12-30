<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Fila\Status;
use Baja\Auth\UserAccounts;
use Baja\Fila\Fila;
use Baja\Tests\Support\FakeForum;
use Baja\Model\Map\UserTableMap;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Support\AppContract;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The queues' part of the app's API: who may do what, and that every answer
 * is as the contract (docs/app-api.yaml) says.
 *
 * WHO IS WHO in the made-up event 96BR
 *
 *   manager       runs queue 1 (the role queue_manager, on that queue)
 *   other         runs queue 2 only
 *   eventManager  manages the whole event 96BR
 *   aero          manages 96AR, an event of another program
 *   team10        has the code of car 10 for queue 1
 *   team10at2     has the code of car 10 for queue 2 only
 *   stranger      is logged in and has nothing
 *   volunteer     has a forum account only, not even a row in our `user` table
 *
 * The requests go through the real Dispatcher and the real list of endpoints;
 * only the web server and the forum's session are left out. These use the
 * real clock: queue 1 is simply open.
 */
final class ApiTest extends FilaDbTestCase
{
    /** @var array<string, mixed> */
    private array $cookies = [];
    private FakeForum $forum;
    private string|false $cookiePrefix = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = $_COOKIE;
        // The forum's cookie names start with this; CI has no forum, so no name.
        $this->cookiePrefix = getenv('PHPBB_COOKIE_PREFIX');
        if ((string) $this->cookiePrefix === '') {
            putenv('PHPBB_COOKIE_PREFIX=fake');
        }
        $_COOKIE[getenv('PHPBB_COOKIE_PREFIX') . '_sid'] = md5('made-up-session-id');
        $this->giveDirectly($this->user('manager'), 'queue_manager', ScopeNode::fila('96BR', 1));
        $this->giveDirectly($this->user('other'), 'queue_manager', ScopeNode::fila('96BR', 2));
        $this->giveDirectly($this->user('eventManager'), 'event_manager', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('aero'), 'event_manager', ScopeNode::evento('96AR'));
        foreach (['team10' => '96BR_FILA_1_10', 'team10at2' => '96BR_FILA_2_10'] as $name => $code) {
            $this->con->prepare('UPDATE user SET permissions = ? WHERE user_id = ?')->execute(["| index | $code |", $this->user($name)]);
        }
        $this->user('stranger');
        $this->forum = new FakeForum(['zzrbac_friend' => 700001, 'zzrbac_téam10' => 700002]);
        UserAccounts::useForum($this->forum);
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        putenv($this->cookiePrefix === false ? 'PHPBB_COOKIE_PREFIX' : 'PHPBB_COOKIE_PREFIX=' . $this->cookiePrefix);
        Authorization::useServices(null);
        UserAccounts::useForum(null);
        parent::tearDown();
    }

    /** One request, as $name. Checked against the contract, whatever the answer. */
    private function call(string $name, string $method, string $address, ?array $body = null, ?Limits $limits = null): Answer
    {
        // Grants are remembered for one request; this is a new one.
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $caller = $name === 'volunteer'
            ? new Caller(9002, 'zz_volunteer', null)
            : new Caller(9001, "zzrbac_$name", UserQuery::create()->findPk($this->user($name)));
        $dispatcher = new Dispatcher(Endpoints::all(), static fn(): Caller => $caller, $limits ?? new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]));
        [$path, $query] = explode('?', $address . '?', 3);
        $answer = $dispatcher->respond([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $address,
            'QUERY_STRING' => $query,
            'HTTP_X_CSRF_TOKEN' => SessionToken::current(),
            'CONTENT_TYPE' => 'application/json',
        ], $body === null ? '' : (string) json_encode($body));
        AppContract::assertAnswer($method, $path, $answer->status, (string) json_encode($answer->body));
        return $answer;
    }

    /** Limits that count, in a window that never ends, whatever is asked in this test. */
    private static function counting(): Limits
    {
        $counted = [];
        return new Limits(static function (string $bucket, int $limit, int $seconds) use (&$counted): array {
            // The general limits, a minute's, have tests of their own.
            $counted[$bucket] = ($counted[$bucket] ?? 0) + 1;
            return ['allowed' => $seconds === 60 || $counted[$bucket] <= $limit, 'reset' => time() + 30];
        });
    }

    /** How many of this request are accepted in ten minutes. */
    private function accepted(string $name, string $address, array $body, int $most): int
    {
        $limits = self::counting();
        for ($i = 0; $i <= $most; $i++) {
            if ($this->call($name, 'POST', $address, $body, $limits)->status === 429) {
                return $i;
            }
        }
        return $i;
    }

    /** A team takes and swaps 30 numbers in ten minutes, both together; leaving the queue has no limit of its own. */
    public function testHowManyNumbersATeamMayTake(): void
    {
        $limits = self::counting();
        $place = '?evt=96BR&id=1&car=10';
        for ($i = 0; $i < 15; $i++) {
            $this->assertSame(200, $this->call('team10', 'POST', "/api/app/queue/team/take$place", ['open' => []], $limits)->status);
            $this->assertSame(200, $this->call('team10', 'POST', "/api/app/queue/team/swap$place", ['number' => 1, 'seen' => 1], $limits)->status);
        }
        foreach (['take' => ['open' => []], 'swap' => ['number' => 1, 'seen' => 1]] as $what => $body) {
            $this->assertSame(429, $this->call('team10', 'POST', "/api/app/queue/team/$what$place", $body, $limits)->status);
        }
        $this->assertSame(200, $this->call('team10', 'POST', "/api/app/queue/team/give-up$place", ['number' => 1, 'seen' => 1], $limits)->status);
        $this->assertSame(200, $this->call('team10', 'GET', "/api/app/queue/team$place", limits: $limits)->status);
    }

    /**
     * SITUATION: the busiest queue of 26BR gave 351 numbers in the whole event.
     * EXPECTED: with all of them in ONE hour, and one manager who types each
     * number, calls it and attends it, not even half of the limit is used.
     */
    public function testTheBusiestQueueIsFarFromTheLimit(): void
    {
        $inTenMinutes = (int) ceil(351 / 6);
        $numbers = $this->accepted('manager', '/api/app/queue/take?evt=96BR&id=1', ['car' => 20, 'open' => []], 1000);
        $changes = $this->accepted('manager', '/api/app/queue/status?evt=96BR&id=1', ['number' => 1, 'seen' => 1, 'to' => 'at_door', 'as_next' => false], 1000);
        $this->assertSame([120, 300], [$numbers, $changes]);
        $this->assertGreaterThan(2 * $inTenMinutes, $numbers);
        $this->assertGreaterThan(2 * 2 * $inTenMinutes, $changes);
    }

    /** Three hundred teams behind the venue's one address take a number in the same minute, and again. */
    public function testAllTheTeamsOfAVenueFit(): void
    {
        foreach (Endpoints::all() as $endpoint) {
            if (str_starts_with($endpoint->path, '/api/app/queue/') && $endpoint->limit !== null) {
                $this->assertGreaterThanOrEqual(2 * 300, $endpoint->limit->perAddress, $endpoint->path);
                $this->assertSame(600, $endpoint->limit->seconds);
            }
        }
    }

    /**
     * Every action, tried by everybody.
     *
     * @return array<string, array{0: string, 1: string, 2: ?array<string, mixed>, 3: list<string>}> method, address, body, who may
     */
    public static function doors(): array
    {
        $managers = ['manager', 'eventManager'];
        $team = ['team10', ...$managers];
        $settings = ['name' => 'Nova', 'mode' => 'closed', 'opens_at' => null, 'closes_at' => null, 'allows_swap' => true, 'allows_multiple' => false, 'calls_while_waiting' => true, 'wait_seconds' => 60];
        $n = ['number' => 1, 'seen' => 1];
        return [
            'seeing everything' => ['GET', '/api/app/queue?evt=96BR&id=1', null, $managers],
            'calling a number' => ['POST', '/api/app/queue/status?evt=96BR&id=1', $n + ['to' => 'at_door', 'as_next' => true], $managers],
            'undoing' => ['POST', '/api/app/queue/undo?evt=96BR&id=1', ['history_id' => 1], $managers],
            'taking for any car' => ['POST', '/api/app/queue/take?evt=96BR&id=1', ['car' => 20, 'open' => []], $managers],
            'notifying' => ['POST', '/api/app/queue/notify?evt=96BR&id=1', ['number' => null], $managers],
            'giving access' => ['POST', '/api/app/queue/access?evt=96BR&id=1', ['username' => 'zzrbac_friend', 'car' => 10], $managers],
            "a team's page" => ['GET', '/api/app/queue/team?evt=96BR&id=1&car=10', null, $team],
            'a team taking' => ['POST', '/api/app/queue/team/take?evt=96BR&id=1&car=10', ['open' => []], $team],
            'a team swapping' => ['POST', '/api/app/queue/team/swap?evt=96BR&id=1&car=10', $n, $team],
            'a team leaving' => ['POST', '/api/app/queue/team/give-up?evt=96BR&id=1&car=10', $n, $team],
            "another team's page" => ['GET', '/api/app/queue/team?evt=96BR&id=1&car=11', null, $managers],
            'acting for another team' => ['POST', '/api/app/queue/team/take?evt=96BR&id=1&car=11', ['open' => []], $managers],
            'seeing the settings' => ['GET', '/api/app/queue/settings?evt=96BR', null, ['eventManager']],
            'creating a queue' => ['POST', '/api/app/queue/settings?evt=96BR', $settings, ['eventManager']],
            'changing a queue' => ['PUT', '/api/app/queue/settings?evt=96BR&id=1', $settings + ['seen' => 'x'], ['eventManager']],
            'deleting a queue' => ['DELETE', '/api/app/queue/settings?evt=96BR&id=2', ['x' => 1], ['eventManager']],
        ];
    }

    /**
     * SITUATION: each action is tried by each of the eight people above.
     * EXPECTED: only those named get in; for everybody else it is 403, and
     * nothing changes. A right to one queue, one car, or another program's
     * event opens nothing else.
     *
     * @param ?array<string, mixed> $body
     * @param list<string> $mayEnter
     */
    #[DataProvider('doors')]
    public function testWhoMayDoIt(string $method, string $address, ?array $body, array $mayEnter): void
    {
        $everything = fn(): array => [
            $this->rows("SELECT * FROM senha WHERE evento_id = '96BR'"),
            $this->rows("SELECT * FROM fila WHERE evento_id = '96BR'"),
            $this->rows("SELECT username FROM user WHERE username LIKE 'zzrbac\\_%' ORDER BY 1"),
        ];
        $people = ['manager', 'other', 'eventManager', 'aero', 'team10', 'team10at2', 'stranger', 'volunteer'];
        $before = $everything();
        foreach (array_diff($people, $mayEnter) as $name) {
            $this->assertSame(403, $this->call($name, $method, $address, $body)->status, "$name must not");
        }
        $this->assertSame($before, $everything());
        foreach ($mayEnter as $name) {
            $this->assertSame(200, $this->call($name, $method, $address, $body)->status, "$name may");
        }
    }

    /** A queue that does not exist answers a manager of others exactly as one that is not theirs. */
    public function testAQueueThatDoesNotExistSaysNothing(): void
    {
        $this->assertEquals(
            $this->call('manager', 'GET', '/api/app/queue?evt=96BR&id=2')->body,
            $this->call('manager', 'GET', '/api/app/queue?evt=96BR&id=77')->body
        );
    }

    /**
     * SITUATION: a team takes a number, the manager calls it, both through the
     * API, and Bruno acts on what he saw before.
     * EXPECTED: each answer brings the new state. The refused one is a normal
     * answer that says who changed the number and shows the queue as it is.
     */
    public function testAWholeTurn(): void
    {
        $taken = $this->call('team10', 'POST', '/api/app/queue/team/take?evt=96BR&id=1&car=10', ['open' => []])->body;
        $this->assertSame(['done', 1, 'waiting'], [$taken['outcome'], $taken['view']['numbers'][0]['number'], $taken['view']['numbers'][0]['status']]);

        $call = ['number' => 1, 'seen' => $taken['view']['numbers'][0]['seen'], 'to' => 'at_door', 'as_next' => true];
        $called = $this->call('manager', 'POST', '/api/app/queue/status?evt=96BR&id=1', $call)->body;
        $this->assertSame('at_door', $called['view']['content']['numbers'][0]['status']);

        $late = $this->call('eventManager', 'POST', '/api/app/queue/status?evt=96BR&id=1', $call)->body;
        $this->assertSame(['refused', 'changed', 'zzrbac_manager'], [$late['outcome'], $late['reason'], $late['last_change']['who']]);
        $this->assertSame('at_door', $late['view']['content']['numbers'][0]['status']);
    }

    /** A refused team is not told who acted: teams see numbers, cars and teams, never a person's name. */
    public function testATeamIsNotToldWho(): void
    {
        $this->take(10);
        $seen = $this->seen(1);
        $this->set(1, Status::AT_DOOR);
        $answer = $this->call('team10', 'POST', '/api/app/queue/team/give-up?evt=96BR&id=1&car=10', ['number' => 1, 'seen' => $seen]);
        $this->assertSame('refused', $answer->body['outcome']);
        $this->assertStringNotContainsString('zzrbac', (string) json_encode($answer->body));
    }

    /**
     * SITUATION: the manager calls a car.
     * EXPECTED: when the answer is ready, the notification is only in the
     * queue of phone notifications. Telling the worker is left for after it.
     * WHY: sending may take seconds. Nobody at the door should wait.
     */
    public function testTheNotificationLeavesAfterTheAnswer(): void
    {
        $this->take(10);
        $answer = $this->call('manager', 'POST', '/api/app/queue/status?evt=96BR&id=1', ['number' => 1, 'seen' => $this->seen(1), 'to' => 'at_door', 'as_next' => true]);
        $this->assertSame('done', $answer->body['outcome']);
        $this->assertSame('pending', $answer->body['view']['content']['notices'][0]['state']);
        $this->assertCount(1, $answer->afterwards);
        $this->assertSame([['estado' => 'nova', 'equipes' => '[10]']], $this->rows("SELECT estado, equipes FROM push_mensagem WHERE evento_id = '96BR'"));
    }

    /**
     * SITUATION: the event's manager presses "Apagar" on queue 1, where the
     * volunteers have an activity.
     * EXPECTED: a normal answer that says "refused" and why, in the words the
     * screen shows, with the queue still in the list.
     * WHY: the refusal is made in the volunteers' code. If it is not turned
     * into the queues' own, the answer is a server error, and the person
     * presses again and again without ever learning the reason.
     */
    public function testDeletingAQueueTheVolunteersUseSaysWhy(): void
    {
        $this->volunteersUse(1);
        $answer = $this->call('eventManager', 'DELETE', '/api/app/queue/settings?evt=96BR&id=1', ['x' => 1]);
        $this->assertSame([200, 'refused', 'in_use'], [$answer->status, $answer->body['outcome'], $answer->body['reason']]);
        $this->assertSame('Esta fila não pode ser apagada, porque a área de voluntários usa: atividade "Fila de teste" da rodada "Rodada de teste".'
            . ' Nada foi apagado. Fale com quem cuida dos voluntários.', $answer->body['message']);
        $this->assertSame([1, 2], array_column($answer->body['queues'], 'id'));
    }

    /** Asked with the last "state", an unchanged queue answers in a few hundred bytes. */
    public function testAnUnchangedQueueCostsLittle(): void
    {
        for ($car = 1; $car <= 40; $car++) {
            $this->take($car);
        }
        $first = $this->call('manager', 'GET', '/api/app/queue?evt=96BR&id=1')->body;
        $again = $this->call('manager', 'GET', '/api/app/queue?evt=96BR&id=1&state=' . $first['state'])->body;
        $this->assertNull($again['content']);
        $this->assertLessThan(600, strlen((string) json_encode($again)));
        $this->take(41);
        $this->assertNotNull($this->call('manager', 'GET', '/api/app/queue?evt=96BR&id=1&state=' . $first['state'])->body['content']);
    }

    /** "Minhas filas": what each person finds. */
    public function testMyQueues(): void
    {
        $mine = fn(string $name): array => $this->call($name, 'GET', '/api/app/queues')->body;
        $this->assertSame([1], array_column($mine('manager')['managed'], 'id'));
        $this->assertSame([1, 2], array_column($mine('eventManager')['managed'], 'id'));
        $this->assertSame(['96BR'], array_column($mine('eventManager')['configurable_events'], 'id'));
        $this->assertSame([10, 'Equipe 10'], [$mine('team10')['teams'][0]['car'], $mine('team10')['teams'][0]['team']]);
        $this->assertSame(['managed' => [], 'teams' => [], 'configurable_events' => []], $mine('volunteer'));
    }

    /** What is typed wrong is said field by field, and creates nobody. */
    public function testGivingAccessChecksWhatWasTyped(): void
    {
        $answer = $this->call('manager', 'POST', '/api/app/queue/access?evt=96BR&id=1', ['username' => ' ', 'car' => 999]);
        $this->assertSame([422, ['car', 'username']], [$answer->status, array_keys($answer->body['fields'])]);
    }

    /** The name has to be somebody's on the forum, and only the forum knows whose. */
    public function testAccessIsOnlyGivenToAForumAccount(): void
    {
        $give = fn(string $name): Answer => $this->call('manager', 'POST', '/api/app/queue/access?evt=96BR&id=1', ['username' => $name, 'car' => 10]);
        $nobody = $give('zzrbac_nobody');
        $this->assertSame(422, $nobody->status);
        $this->assertStringContainsString('não existe no fórum', $nobody->body['fields']['username']);
        $this->forum->answers = false;
        $silent = $give('zzrbac_friend');
        $this->assertSame(422, $silent->status);
        $this->assertStringContainsString('Não consegui consultar o fórum', $silent->body['fields']['username']);
        $this->assertSame([], $this->rows("SELECT username FROM user WHERE username IN ('zzrbac_nobody', 'zzrbac_friend')"));

        $this->forum->answers = true;
        $this->assertSame(200, $give('zzrbac_friend')->status);
        $this->assertSame([700001], array_map(intval(...), array_column($this->rows("SELECT forum_user_id FROM user WHERE username = 'zzrbac_friend'"), 'forum_user_id')));
    }

    /**
     * SITUATION: team10's row is tied to no forum account.
     * EXPECTED: its queue code opens nothing, asked for by name or not.
     */
    public function testACodeOnARowOfNobodyOpensNothing(): void
    {
        $this->assertTrue(Fila::checkPermissaoFila('zzrbac_team10', '96BR', 1, '10'));
        $this->con->prepare('UPDATE user SET forum_user_id = NULL WHERE user_id = ?')->execute([$this->user('team10')]);
        UserTableMap::clearInstancePool();
        $this->assertFalse(Fila::checkPermissaoFila('zzrbac_team10', '96BR', 1, '10'));
        $this->assertFalse(Fila::getFilasUsuario('zzrbac_team10'));
    }

    /**
     * SITUATION: the manager types "zzrbac_téam10". There is a "zzrbac_team10",
     * and the database takes the two for the same name.
     * EXPECTED: the page says that this user exists, beside the field.
     */
    public function testANameTooCloseToAnotherIsExplained(): void
    {
        $answer = $this->call('manager', 'POST', '/api/app/queue/access?evt=96BR&id=1', ['username' => 'zzrbac_téam10', 'car' => 10]);
        $this->assertSame(422, $answer->status);
        $this->assertStringContainsString('já existe o usuário', $answer->body['fields']['username']);
    }
}
