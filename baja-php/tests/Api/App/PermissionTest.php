<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Limits;
use Baja\Api\App\SessionToken;
use Baja\Model\UserQuery;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Rbac\Db\RbacDbTestCase;
use Baja\Tests\Support\AppContract;
use Baja\Tests\Support\AppTestEndpoints;

/**
 * An endpoint that asks for a permission asks for it AT A PLACE: a judge of
 * one prova saves there and nowhere else.
 *
 * The events, provas and people are made up (see RbacDbTestCase): event 96BR
 * has provas ZZA and ZZB. The endpoint is the tests' own "scores".
 */
final class PermissionTest extends RbacDbTestCase
{
    /** @var array<string, mixed> */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = $_COOKIE;
        $_COOKIE[getenv('PHPBB_COOKIE_PREFIX') . '_sid'] = md5('made-up-session-id');
        AppTestEndpoints::$saved = 0;
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        Authorization::useServices(null);
        parent::tearDown();
    }

    private function saveScoresAt(string $evento, string $prova, Caller $caller): Answer
    {
        $this->newRequest();
        Authorization::useServices($this->rbac);
        $dispatcher = new Dispatcher(AppTestEndpoints::all(), static fn(): Caller => $caller, new Limits(static fn(): array => ['allowed' => true, 'reset' => 0]));
        $query = "evt=$evento&p=$prova";
        return $dispatcher->respond([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => "/api/app/test/scores?$query",
            'QUERY_STRING' => $query,
            'HTTP_X_CSRF_TOKEN' => SessionToken::current(),
            'CONTENT_TYPE' => 'application/json',
        ], '{"score":10}');
    }

    private function judgeOfZza(): Caller
    {
        $id = $this->user('juiz');
        $this->giveDirectly($id, 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $user = UserQuery::create()->findPk($id);
        return new Caller(9001, (string) $user->getUsername(), $user);
    }

    /** At their own prova it works. */
    public function testAJudgeSavesAtTheirOwnProva(): void
    {
        $answer = $this->saveScoresAt('96BR', 'ZZA', $this->judgeOfZza());
        $this->assertSame(200, $answer->status);
        $this->assertSame(1, AppTestEndpoints::$saved);
    }

    /**
     * Another prova, another event, and places that do not exist: refused,
     * and with exactly the same words. If "no such prova" read differently
     * from "not yours", anybody could find out what exists by trying names.
     */
    public function testEverywhereElseTheAnswerIsTheSame(): void
    {
        $judge = $this->judgeOfZza();
        $answers = [];
        foreach ([['96BR', 'ZZB'], ['96SU', 'ZZA'], ['96BR', 'QQQ'], ['00XX', 'ZZA']] as [$evento, $prova]) {
            $answer = $this->saveScoresAt($evento, $prova, $judge);
            $this->assertSame(403, $answer->status, "$evento $prova");
            $answers[] = (string) json_encode($answer->body);
        }
        AppContract::assertError($answers[0]);
        $this->assertCount(1, array_unique($answers));
        $this->assertSame(0, AppTestEndpoints::$saved);
    }
}
