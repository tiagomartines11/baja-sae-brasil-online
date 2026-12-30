<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Api\RateLimiter;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Push\Support\PushWorld;
use Baja\Tests\Support\AppContract;
use Baja\Url;

/**
 * The notifications' part of the app's API: what a visitor's phone may do,
 * who may send, and that every answer is as the contract
 * (docs/app-api.yaml) says.
 *
 * WHO IS WHO in the made-up event 96BR
 *
 *   manager    manages 96BR
 *   other      manages 96SU, another Baja event
 *   queue      runs a queue of 96BR only
 *   stranger   is logged in and has nothing
 *   (null)     a visitor, not logged in
 */
final class ApiTest extends PushDbTestCase
{
    /** @var array<string, mixed> */
    private array $cookies = [];
    private string|false $cookiePrefix = false;

    protected function setUp(): void
    {
        parent::setUp();
        $right = PushWorld::settings();
        PushWorld::env('PUSH_VAPID_PUBLIC_KEY', $right->publicKey);
        $this->cookies = $_COOKIE;
        $this->cookiePrefix = getenv('PHPBB_COOKIE_PREFIX');
        if ((string) $this->cookiePrefix === '') {
            putenv('PHPBB_COOKIE_PREFIX=fake');
        }
        $_COOKIE[getenv('PHPBB_COOKIE_PREFIX') . '_sid'] = md5('made-up-session-id');
        // An address of its own, so that the limits start from zero.
        // The first half is what counts (ClientAddress), so that is where each test differs.
        $_SERVER['REMOTE_ADDR'] = '2001:db8:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535)) . '::1';
        $this->giveDirectly($this->user('manager'), 'event_manager', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('other'), 'event_manager', ScopeNode::evento('96SU'));
        $this->giveDirectly($this->user('queue'), 'queue_manager', ScopeNode::fila('96BR', 1));
        $this->user('stranger');
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        unset($_SERVER['REMOTE_ADDR']);
        putenv($this->cookiePrefix === false ? 'PHPBB_COOKIE_PREFIX' : 'PHPBB_COOKIE_PREFIX=' . $this->cookiePrefix);
        Authorization::useServices(null);
        parent::tearDown();
    }

    /** One request, as $name. Checked against the contract, and for secrets, whatever the answer. */
    private function call(?string $name, string $method, string $address, ?array $body = null, array $server = []): Answer
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $caller = $name === null ? null : new Caller(9001, "zzrbac_$name", UserQuery::create()->findPk($this->user($name)));
        $dispatcher = new Dispatcher(Endpoints::all(), static fn(): ?Caller => $caller, new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]));
        [$path, $query] = explode('?', $address . '?', 3);
        $answer = $dispatcher->respond($server + [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $address,
            'QUERY_STRING' => $query,
            'CONTENT_TYPE' => 'application/json',
            // Every browser says which site a POST comes from. Without a login it must be there.
            'HTTP_ORIGIN' => rtrim(Url::subdomain('app'), '/'),
        ] + ($name === null ? [] : ['HTTP_X_CSRF_TOKEN' => SessionToken::current()]), $body === null ? '' : (string) json_encode($body));
        $json = (string) json_encode($answer->body, JSON_UNESCAPED_SLASHES);
        AppContract::assertAnswer($method, $path, $answer->status, $json);
        $this->assertStringNotContainsString('/send/', $json, "a phone's address is in no answer");
        return $answer;
    }

    /** What the browser sends after it subscribed. */
    private static function subscription(array $browser, ?string $event = '96BR', ?string $previous = null): array
    {
        return ['address' => $browser['address'], 'p256dh' => $browser['p256dh'], 'auth' => $browser['auth'], 'event' => $event, 'previous' => $previous];
    }

    private const DEVICE = '/api/app/notifications/device/';

    /** A visitor, without any login: turns on, follows, tests, turns off. Each answer is what is stored. */
    public function testAVisitorsPhone(): void
    {
        $page = $this->call(null, 'GET', '/api/app/notifications?evt=96BR')->body;
        $this->assertSame([PushWorld::settings()->publicKey, '96BR', [7, 12]], [$page['public_key'], $page['event']['id'], array_column($page['teams'], 'number')]);

        $browser = $this->phones->browser();
        $me = ['address' => $browser['address']];
        $this->assertSame(['device' => null], $this->call(null, 'POST', self::DEVICE . 'read', $me)->body);
        $on = $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($browser))->body['device'];
        $this->assertSame([['event' => '96BR', 'team' => null]], $on['follows']);
        $this->assertFalse($on['needs_renewal']);
        $this->assertFalse($on['receives_for_real'], 'PUSH_MODO says nothing');

        $this->call(null, 'POST', self::DEVICE . 'follow', $me + ['event' => '96BR', 'team' => 7, 'follows' => true]);
        $after = $this->call(null, 'POST', self::DEVICE . 'follow', $me + ['event' => '96BR', 'team' => null, 'follows' => false])->body['device'];
        $this->assertSame([['event' => '96BR', 'team' => 7]], $after['follows']);
        $this->assertSame($after, $this->call(null, 'POST', self::DEVICE . 'read', $me)->body['device']);

        $this->assertSame(200, $this->call(null, 'POST', self::DEVICE . 'send-test', $me)->status);
        $this->work();
        $this->assertSame(['Teste'], array_column($this->phones->received($browser['id']), 'title'));

        $this->assertSame(['device' => null], $this->call(null, 'POST', self::DEVICE . 'remove', $me)->body);
        $this->assertSame(['device' => null], $this->call(null, 'POST', self::DEVICE . 'read', $me)->body);
        $this->assertSame(['device' => null], $this->call(null, 'POST', self::DEVICE . 'send-test', $me)->body);
    }

    /** Somebody logged in is the same as a visitor here, and needs no token. */
    public function testALoginMakesNoDifferenceToAPhone(): void
    {
        $answer = $this->call('manager', 'POST', self::DEVICE . 'save', self::subscription($this->phones->browser()), ['HTTP_X_CSRF_TOKEN' => 'of-another-login']);
        $this->assertSame(200, $answer->status);
    }

    /** Another site cannot do it from a visitor's browser, nor with an ordinary form. */
    public function testAnotherSiteIsRefused(): void
    {
        $body = self::subscription($this->phones->browser());
        foreach ([['HTTP_ORIGIN' => 'https://stranger.invalid'], ['HTTP_ORIGIN' => null], ['HTTP_SEC_FETCH_SITE' => 'cross-site'], ['HTTP_SEC_FETCH_SITE' => 'same-site']] as $server) {
            $this->assertSame([403, 'foreign_origin'], [($answer = $this->call(null, 'POST', self::DEVICE . 'save', $body, $server))->status, $answer->body['code']]);
        }
        $this->assertSame(415, $this->call(null, 'POST', self::DEVICE . 'save', $body, ['CONTENT_TYPE' => 'text/plain'])->status);
        $this->assertSame([], $this->rows("SELECT id FROM push_aparelho WHERE servico = 'teste'"));
    }

    /** An address of a machine that is no push service, an event that is over, a value of the wrong kind. */
    public function testWhatCannotBeDoneIsExplained(): void
    {
        $browser = $this->phones->browser();
        $refused = $this->call(null, 'POST', self::DEVICE . 'save', ['address' => 'http://mysql:3306/'] + self::subscription($browser));
        $this->assertSame([422, 'refused'], [$refused->status, $refused->body['code']]);
        $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($browser));
        foreach ([['event' => 'XXXX', 'team' => null], ['event' => '96BR', 'team' => 8], ['event' => '96AR', 'team' => 7]] as $what) {
            $this->assertSame('refused', $this->call(null, 'POST', self::DEVICE . 'follow', $what + ['address' => $browser['address'], 'follows' => true])->body['code']);
        }
        foreach ([['team' => 0], ['team' => '7'], ['follows' => 'sim'], ['event' => null], ['address' => ['x']], ['address' => str_repeat('x', 1001)]] as $wrong) {
            $answer = $this->call(null, 'POST', self::DEVICE . 'follow', $wrong + ['address' => $browser['address'], 'event' => '96BR', 'team' => 7, 'follows' => true]);
            $this->assertSame('invalid_fields', $answer->body['code'], json_encode($wrong));
        }
    }

    /**
     * SITUATION: a program registers phone after phone from one place.
     * EXPECTED: after 300 it has to wait. The phones already there still
     * work, and a test can be asked three times a minute.
     */
    public function testTheLimits(): void
    {
        if (!RateLimiter::isAvailable()) {
            $this->markTestSkipped('needs Redis');
        }
        $browser = $this->phones->browser();
        $this->assertSame(200, $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($browser))->status);
        for ($i = 0; $i < 299; $i++) {
            RateLimiter::hit('push-new:' . RateLimiter::clientIdentifier($_SERVER), 300, 600);
        }
        $this->assertSame(429, $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($this->phones->browser()))->status);
        $this->assertSame(200, $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($browser))->status);
        $replaced = $this->phones->browser();
        $this->assertSame(200, $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($replaced, previous: $browser['address']))->status);

        $statuses = array_map(fn(): int => $this->call(null, 'POST', self::DEVICE . 'send-test', ['address' => $replaced['address']])->status, range(1, 4));
        $this->assertSame([200, 200, 200, 429], $statuses);
    }

    /** And two thousand in a day, however slowly. */
    public function testTheLimitOfADay(): void
    {
        if (!RateLimiter::isAvailable()) {
            $this->markTestSkipped('needs Redis');
        }
        for ($i = 0; $i < 1999; $i++) {
            RateLimiter::hit('push-new-day:' . RateLimiter::clientIdentifier($_SERVER), 2000, 86_400);
        }
        $statuses = array_map(fn(): int => $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($this->phones->browser()))->status, range(1, 2));
        $this->assertSame([200, 429], $statuses);
    }

    /** Writing, counting, sending, seeing the history, marking a test phone: only who may notify in THIS event. */
    public function testWhoMaySend(): void
    {
        $message = ['title' => 'T', 'text' => 'M', 'link' => '/', 'teams' => null];
        $doors = [
            ['GET', 'compose', null],
            ['POST', 'preview', $message],
            ['POST', 'send', $message + ['request' => '11111111-2222-3333-4444-555555555555']],
            ['GET', 'sent', null],
            ['POST', 'device/really', ['address' => 'x', 'really' => true]],
        ];
        foreach ($doors as [$method, $path, $body]) {
            $address = "/api/app/notifications/$path?evt=96BR";
            $this->assertSame(401, $this->call(null, $method, $address, $body)->status, $path);
            foreach (['other', 'queue', 'stranger'] as $name) {
                $this->assertSame(403, $this->call($name, $method, $address, $body)->status, "$name $path");
            }
        }
        $this->assertSame([], $this->rows("SELECT id FROM push_mensagem WHERE evento_id = '96BR'"));
        foreach ($doors as [$method, $path, $body]) {
            $this->assertSame(200, $this->call('manager', $method, "/api/app/notifications/$path?evt=96BR", $body)->status, $path);
        }
    }

    /** The whole way of a message: reviewed, sent once although asked twice, and in the history. */
    public function testSendingAndTheHistory(): void
    {
        $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $this->phones->phone($this->con, follows: [['96BR', 7], ['96BR', 12]]);
        $message = ['title' => ' Aviso ', 'text' => 'A prova mudou de lugar.', 'link' => '/resultados?evt=96BR', 'teams' => [7, 12]];
        $preview = $this->call('manager', 'POST', '/api/app/notifications/preview?evt=96BR', $message)->body;
        $this->assertSame(['Aviso', 2, true, Url::subdomain('app', '/resultados?evt=96BR')], [$preview['title'], $preview['devices'], $preview['capture'], $preview['link']]);
        $this->assertSame([], $this->rows("SELECT id FROM push_mensagem WHERE evento_id = '96BR'"), 'only looked at');

        $send = fn(): Answer => $this->call('manager', 'POST', '/api/app/notifications/send?evt=96BR', $message + ['request' => '11111111-2222-3333-4444-555555555555']);
        $this->assertSame($send()->body, $send()->body);
        $sent = fn(string $more = ''): array => $this->call('manager', 'GET', "/api/app/notifications/sent?evt=96BR$more")->body;
        $this->assertSame([1, 'waiting', 'zzrbac_manager', [7, 12]], [count($sent()['messages']), $sent()['messages'][0]['state'], $sent()['messages'][0]['author'], $sent()['messages'][0]['teams']]);

        $this->work(PushWorld::settings(\Baja\Push\Settings::CAPTURE));
        $line = $sent()['messages'][0];
        $this->assertSame(['finished', true, 2, 0, 2], [$line['state'], $line['captured_mode'], $line['devices'], $line['delivered'], $line['captured']]);
        $this->assertCount(1, $sent('&kind=general')['messages']);
        $this->assertSame([], $sent('&kind=score')['messages']);
        $this->assertSame([], $sent("&before={$line['id']}")['messages']);
    }

    /**
     * What is typed wrong, field by field. The "teams" are the review's old
     * case (BAJAAPP-115): "26BR_psa" once reached another event's people, and
     * 99, no team of this event, everybody's.
     */
    public function testWhatIsTypedWrong(): void
    {
        $answer = $this->call('manager', 'POST', '/api/app/notifications/preview?evt=96BR', ['title' => ' ', 'text' => str_repeat('a', 241), 'link' => 'https://stranger.invalid/', 'teams' => []]);
        $this->assertSame([422, ['title', 'text', 'link', 'teams']], [$answer->status, array_keys($answer->body['fields'])]);
        foreach ([['26BR_psa'], [99], [7, 99], ['7'], [0], 'todas', [[7]]] as $teams) {
            $answer = $this->call('manager', 'POST', '/api/app/notifications/send?evt=96BR', ['title' => 'T', 'text' => 'M', 'link' => '/', 'teams' => $teams, 'request' => '11111111-2222-3333-4444-555555555555']);
            $this->assertSame(['teams'], array_keys($answer->body['fields'] ?? []), json_encode($teams));
        }
        $this->assertSame([], $this->rows("SELECT id FROM push_mensagem WHERE evento_id = '96BR'"));
    }

    /** "Receber de verdade neste aparelho": while nothing is sent for real, and only then. */
    public function testATestPhone(): void
    {
        $browser = $this->phones->browser();
        $this->call(null, 'POST', self::DEVICE . 'save', self::subscription($browser));
        $mark = fn(bool $really): Answer => $this->call('manager', 'POST', self::DEVICE . 'really?evt=96BR', ['address' => $browser['address'], 'really' => $really]);
        $this->assertTrue($mark(true)->body['device']['receives_for_real']);
        $this->assertSame(1, $this->call('manager', 'GET', '/api/app/notifications/sent?evt=96BR')->body['test_devices']);
        $this->assertFalse($mark(false)->body['device']['receives_for_real']);
        PushWorld::env('PUSH_MODO', 'real');
        $this->assertSame('refused', $mark(true)->body['code']);
    }
}
