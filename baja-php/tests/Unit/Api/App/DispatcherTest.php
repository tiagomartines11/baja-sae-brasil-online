<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Access;
use Baja\Api\App\Endpoint;
use Baja\Auth\SessionStoreException;
use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Place;
use Baja\Api\App\ReadingPosts;
use Baja\Api\App\SessionToken;
use Baja\Model\User;
use Baja\Rbac\Permission\Permission;
use Baja\Tests\Support\AppTestEndpoints;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What every endpoint of the app's API gets without writing it: login,
 * the order of the checks, and errors in one shape.
 */
final class DispatcherTest extends AppApiTestCase
{
    // ------------------------------------------------------------------
    // Who may call
    // ------------------------------------------------------------------

    /** An endpoint for anyone answers a visitor who is not logged in. */
    public function testAnyoneMeansAlsoVisitors(): void
    {
        $this->assertSame(200, $this->call('GET', '/api/app/test/open', null)->status);
    }

    /** One that needs login says so with 401, so the app can offer the login. */
    public function testAVisitorIsAskedToLogIn(): void
    {
        $this->assertRefused(401, 'not_logged_in', $this->call('GET', '/api/app/test/me', null));
        $this->assertRefused(401, 'not_logged_in', $this->call('POST', '/api/app/test/scores?evt=26BR&p=END', null));
    }

    /**
     * Volunteers sign in with a forum account and are not in our `user`
     * table. "Any forum account" must let them in and tell the endpoint who
     * they are on the forum, which is all the volunteer sign-up has to go by.
     */
    public function testAForumAccountWithoutARowHereIsEnough(): void
    {
        $answer = $this->call('GET', '/api/app/test/me', self::volunteer(9002));
        $this->assertSame(200, $answer->status);
        $this->assertSame(['forum_user_id' => 9002, 'username' => 'voluntario9002', 'has_account' => false], $answer->body);
    }

    /** They can save too, where the endpoint allows it: the token works for them. */
    public function testAForumAccountWithoutARowHereCanSave(): void
    {
        $answer = $this->save(caller: self::volunteer(9002));
        $this->assertSame(200, $answer->status);
        $this->assertSame(9002, $answer->body['by']);
    }

    /**
     * Forgetting to say who may call an endpoint must be impossible to miss.
     * PHP itself refuses to create one without it, because the parameter has
     * no default. This test fails if somebody ever gives it one.
     */
    public function testAnEndpointCannotForgetToSayWhoMayCallIt(): void
    {
        foreach ((new \ReflectionMethod(Endpoint::class, '__construct'))->getParameters() as $parameter) {
            if ($parameter->getName() === 'access') {
                $this->assertFalse($parameter->isOptional());
                $this->assertFalse($parameter->allowsNull());
                return;
            }
        }
        $this->fail('Endpoint has no "access" parameter any more');
    }

    /** "Needs this permission" is meaningless without "where", so that is refused at once too. */
    public function testAPermissionNeedsAPlace(): void
    {
        $this->expectException(\LogicException::class);
        new Endpoint('GET', '/api/app/test/x', Access::permission(Permission::EVENTO_MANAGE), static fn(): array => []);
    }

    /**
     * THE SAFE DEFAULT (BAJAAPP-155). Somebody writes a new endpoint that saves,
     * and opens it to voluntario.read by mistake: it cannot even be created. So
     * whoever only reads never changes anything because of a slip.
     */
    #[DataProvider('methodsThatSave')]
    public function testAnEndpointThatSavesIsNeverForWhoOnlyReads(string $method): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ReadingPosts');
        // Also when another permission is enough too.
        new Endpoint($method, '/api/app/test/x', Access::permission(Permission::VOLUNTARIO_DEMAND, Permission::VOLUNTARIO_READ), static fn(): array => [], Place::programa());
    }

    /** @return array<string, array{string}> */
    public static function methodsThatSave(): array
    {
        return array_combine(Endpoint::SAVING_METHODS, array_map(static fn(string $m): array => [$m], Endpoint::SAVING_METHODS));
    }

    /** Loading is always possible, and so are the few POSTs that only search and are on the short list. */
    public function testWhoOnlyReadsMayLoadAndSearch(): void
    {
        $read = static fn(string $method, string $path): Endpoint => new Endpoint($method, $path, Access::permission(Permission::VOLUNTARIO_READ), static fn(): array => [], Place::programa());
        $this->assertFalse($read('GET', '/api/app/test/x')->saves());
        foreach (ReadingPosts::LIST as $path) {
            $this->assertSame('permission:voluntario.read', $read('POST', $path)->access->name);
        }
    }

    /** Two permissions: either one is enough, and the contract names both. */
    public function testOneOfTwoPermissions(): void
    {
        $this->assertSame('permission:voluntario.demand|voluntario.read', Access::permission(Permission::VOLUNTARIO_DEMAND, Permission::VOLUNTARIO_READ)->name);
    }

    /**
     * Older code asks Baja\Session who the user is. When an endpoint uses such
     * code, both must mean the same person: the one of THIS request, never the
     * one before, and nobody when the person has no row here.
     */
    public function testOlderCodeSeesTheSamePerson(): void
    {
        $user = (new User())->setUsername('juiz_de_teste');
        $who = fn(?Caller $caller): ?string => $this->call('GET', '/api/app/test/old-current-user', $caller)->body['username'];

        $this->assertSame('juiz_de_teste', $who(new Caller(9003, 'juiz_de_teste', $user)));
        $this->assertNull($who(self::volunteer()));
        $this->assertNull($who(null));
    }

    // ------------------------------------------------------------------
    // Loading with the token of another login
    // ------------------------------------------------------------------

    /** The usual case: the page sends the token of the login it was opened with. */
    public function testLoadingWithTheTokenOfThisLoginWorks(): void
    {
        $answer = $this->call('GET', '/api/app/test/me', self::volunteer(), ['HTTP_X_CSRF_TOKEN' => SessionToken::current()]);
        $this->assertSame(200, $answer->status);
    }

    /** A page that has just opened has no token yet. It must still be able to load. */
    public function testLoadingWithoutATokenWorks(): void
    {
        $this->assertSame(200, $this->call('GET', '/api/app/test/me', self::volunteer())->status);
    }

    /**
     * Ana has a page open. Bia logs in on the same browser, so the browser now
     * sends Bia's cookie. Ana's page still holds the token of Ana's login: it
     * must get nothing, or it would show Bia's data under Ana's name.
     */
    public function testAPageOfAnEarlierLoginReceivesNobodysData(): void
    {
        $tokenOfAna = SessionToken::current();
        $_COOKIE['fake_sid'] = md5('the-session-of-bia');
        $answer = $this->call('GET', '/api/app/test/me', self::volunteer(9002), ['HTTP_X_CSRF_TOKEN' => $tokenOfAna]);
        $this->assertRefused(403, 'csrf', $answer);
        $this->assertStringNotContainsString('voluntario9002', (string) json_encode($answer->body));
    }

    // ------------------------------------------------------------------
    // The order of the checks
    // ------------------------------------------------------------------

    /**
     * Each request below has everything wrong from some point on. The answer
     * must be about the FIRST thing in the documented order. It matters: a
     * person without permission must not learn anything from the later checks,
     * and the app must know that the thing to do is to log in, not to fix the
     * form.
     */
    public function testTheChecksRunInTheDocumentedOrder(): void
    {
        $wrong = ['HTTP_ORIGIN' => 'https://example.com', 'CONTENT_TYPE' => 'text/plain'];
        $scores = '/api/app/test/scores';

        $this->assertRefused(404, 'not_found', $this->call('GET', '/api/app/test/nothing', null, $wrong));
        $this->assertRefused(405, 'method_not_allowed', $this->call('GET', $scores, null, $wrong));
        $this->assertRefused(401, 'not_logged_in', $this->call('POST', $scores, null, $wrong));
        $this->assertRefused(400, 'missing_parameter', $this->call('POST', $scores, self::volunteer(), $wrong));
        $this->assertRefused(403, 'forbidden', $this->call('POST', "$scores?evt=26BR&p=END", self::volunteer(), $wrong));
        $this->assertRefused(403, 'foreign_origin', $this->call('POST', '/api/app/test/save', self::volunteer(), $wrong));
        $this->assertRefused(403, 'csrf', $this->call('POST', '/api/app/test/save', self::volunteer(), ['CONTENT_TYPE' => 'text/plain']));
        $this->assertRefused(415, 'json_required', $this->save(['CONTENT_TYPE' => 'text/plain'], 'not json'));
        $this->assertRefused(400, 'invalid_json', $this->save(body: 'not json'));
    }

    /** The address is read as strictly as on the results API. */
    public function testTheAddressIsReadStrictly(): void
    {
        $this->assertRefused(400, 'unknown_parameter', $this->call('GET', '/api/app/test/open?x=1', null));
        $this->assertRefused(400, 'invalid_parameter', $this->save(address: '/api/app/test/scores?evt=26BR%27&p=END'));
    }

    // ------------------------------------------------------------------
    // Errors
    // ------------------------------------------------------------------

    /** Wrong values in a form come back by field, so the app can mark each one. */
    public function testWrongFormValuesAreNamedByField(): void
    {
        $answer = $this->save(address: '/api/app/test/form');
        $this->assertSame(422, $answer->status);
        $this->assertSame(['name' => 'Informe o nome.'], $answer->body['fields']);
    }

    /** An unexpected failure says so, and nothing about our insides. */
    public function testAnInternalErrorRevealsNothing(): void
    {
        $answer = $this->call('GET', '/api/app/test/throws', self::volunteer());
        $this->assertSame(500, $answer->status);
        $this->assertStringNotContainsString('SELECT', (string) json_encode($answer->body));
    }

    /**
     * The forum's database is down, so nobody can tell who is logged in.
     * Saying "you are not logged in" would send a judge to a login form that
     * cannot work either. The answer is "unavailable, try again".
     */
    public function testAnUnreachableForumIsNotTheSameAsLoggedOut(): void
    {
        $dispatcher = new Dispatcher(
            \Baja\Tests\Support\AppTestEndpoints::all(),
            static fn() => throw new SessionStoreException('down'),
            self::noLimits()
        );
        $answer = $dispatcher->respond(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/app/test/open']);
        $this->assertSame([503, 'unavailable'], [$answer->status, $answer->body['code']]);
    }

    /**
     * Working out a prova's points takes a while, and the judge should not
     * wait for it. An endpoint can leave work for after its answer: when the
     * answer is ready the work has not run yet. serve() sends one and then
     * does the other.
     */
    public function testWorkCanBeLeftForAfterTheAnswer(): void
    {
        $answer = $this->save(address: '/api/app/test/later');

        $this->assertSame(200, $answer->status);
        $this->assertSame(0, AppTestEndpoints::$saved, 'the answer did not wait for it');
        foreach ($answer->afterwards as $work) {
            $work();
        }
        $this->assertSame(1, AppTestEndpoints::$saved);
    }

    /**
     * An answer is JSON or a file (a person's photo), and either may leave
     * work for later. The four together, because the two came from different
     * people: a file whose work was forgotten would look right on the screen,
     * and the work would silently never happen.
     */
    #[DataProvider('kindsOfAnswer')]
    public function testAFileOrABodyWithOrWithoutWorkForLater(string $method, string $address, bool $isFile, int $worksLeft): void
    {
        $answer = $method === 'POST' ? $this->save(address: $address) : $this->call($method, $address, self::volunteer());
        $this->assertSame(200, $answer->status);
        $this->assertSame($isFile ? 'the bytes' : null, $answer->content?->bytes);
        $this->assertSame($isFile, $answer->body === [], 'a file has no body beside it');
        $this->assertCount($worksLeft, $answer->afterwards);
    }

    /** @return array<string, array{string, string, bool, int}> method, address, is it a file, pieces of work left */
    public static function kindsOfAnswer(): array
    {
        return [
            'a body' => ['GET', '/api/app/test/me', false, 0],
            'a body, and work for later' => ['POST', '/api/app/test/later', false, 1],
            'a file' => ['GET', '/api/app/test/file', true, 0],
            'a file, and work for later' => ['GET', '/api/app/test/file-later', true, 1],
        ];
    }
}
