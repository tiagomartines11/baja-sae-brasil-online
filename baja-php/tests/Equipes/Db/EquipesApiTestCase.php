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

/**
 * Base of the tests that go through the app's API, with people of every kind.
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
abstract class EquipesApiTestCase extends EquipesDbTestCase
{
    /** @var array<string, mixed> */
    private array $cookies = [];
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
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('baja'), 'program_manager', ScopeNode::programa('BAJA'));
        $this->giveDirectly($this->user('sul'), 'program_manager', ScopeNode::programa('BAJA_SU'));
        $this->giveDirectly($this->user('aero'), 'program_manager', ScopeNode::programa('AERO'));
        $this->giveDirectly($this->user('eventManager'), 'event_manager', ScopeNode::evento('96BR'));
        $this->user('stranger');
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        putenv($this->cookiePrefix === false ? 'PHPBB_COOKIE_PREFIX' : 'PHPBB_COOKIE_PREFIX=' . $this->cookiePrefix);
        Authorization::useServices(null);
        parent::tearDown();
    }

    /** One request, as $name. Checked against the contract, whatever the answer. */
    protected function call(string $name, string $method, string $address, ?array $body = null): Answer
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
}
