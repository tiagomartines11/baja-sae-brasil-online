<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db\Support;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Model\UserQuery;
use Baja\Tests\Support\AppContract;

/**
 * Calls the app's API (/api/app/) from a test of a JudgeWorldTestCase.
 *
 * The API's code runs as in production, with the real database. Only the
 * forum login is made up. Every answer is compared with the contract,
 * docs/app-api.yaml.
 */
trait AppApi
{
    /** @var array<string, string|false> */
    private array $environment = [];

    /** Another token than the session's, for a request that is not our page's. */
    protected ?string $otherToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['PHPBB_COOKIE_PREFIX' => 'fake', 'BAJA_DOMAIN' => 'baja.local', 'LISTEN_MODE' => 'listen-http', 'LOG_STDOUT' => 'false'] as $name => $value) {
            $this->environment[$name] = getenv($name);
            putenv("$name=$value");
        }
        $_COOKIE['fake_sid'] = md5('made-up-session-id');
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['fake_sid']);
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
        parent::tearDown();
    }

    protected function call(string $method, string $address, ?array $body = null, ?string $judge = null): Answer
    {
        $user = UserQuery::create()->findOneByUsername($judge ?? $this->world->judge);
        $dispatcher = new Dispatcher(
            Endpoints::all(),
            static fn(): Caller => new Caller(9001, (string)$user->getUsername(), $user),
            new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]),
        );
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $this->otherToken ?? SessionToken::current();
        $answer = JudgeWorld::asInARequest(fn(): Answer => $dispatcher->respond([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $address,
            'QUERY_STRING' => explode('?', $address, 2)[1] ?? '',
            'REMOTE_ADDR' => '192.0.2.1',
            'HTTP_ORIGIN' => 'http://app.baja.local',
            'HTTP_X_CSRF_TOKEN' => SessionToken::current(),
            'CONTENT_TYPE' => 'application/json',
        ], $body === null ? '' : (string)json_encode($body)));
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        AppContract::assertAnswer($method, explode('?', $address)[0], $answer->status, (string)json_encode($answer->body));
        // In production this runs when the judge already has the answer.
        foreach ($answer->afterwards as $work) {
            JudgeWorld::asInARequest($work);
        }
        return $answer;
    }

    /** @return array<string, mixed> the answer as the app reads it */
    protected static function json(Answer $answer): array
    {
        return json_decode((string)json_encode($answer->body), true);
    }
}
