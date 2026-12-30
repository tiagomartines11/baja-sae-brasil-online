<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\SessionToken;
use Baja\Tests\Support\AppTestEndpoints;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Nobody can save something in another person's name.
 *
 * THE ATTACK
 *
 * A judge is logged in here, and in another tab opens some other site. That
 * site can make the judge's browser send requests to ours, and the browser
 * adds the judge's login cookie to them by itself. If the cookie were enough,
 * the other site could change scores with the judge's rights.
 *
 * So a request that saves must also prove that our own page sent it, in
 * several independent ways. Each test below sends a perfectly good request
 * with ONE thing wrong and expects a refusal, which shows that each rule
 * works on its own and is not covered for by another.
 */
final class SavingRulesTest extends AppApiTestCase
{
    /** First, the good request does save. Otherwise the refusals below would prove nothing. */
    #[DataProvider('savingMethods')]
    public function testAGoodRequestSaves(string $method): void
    {
        $answer = $this->save(method: $method);
        $this->assertSame(200, $answer->status);
        $this->assertSame(['value' => 7], $answer->body['saved']);
        $this->assertSame(1, AppTestEndpoints::$saved);
    }

    /** @return array<string, array{string}> */
    public static function savingMethods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    /** Opening an address (GET) never saves: a mere link or image could do that. */
    public function testReadingAnAddressThatSavesIsRefused(): void
    {
        $answer = $this->save(method: 'GET');
        $this->assertRefused(405, 'method_not_allowed', $answer);
        $this->assertSame('POST, PUT, PATCH, DELETE', $answer->headers['Allow']);
    }

    /**
     * Origin is where the browser says the request came from. Only the app's
     * exact address will do: not our other sites, nor a look-alike, nor the
     * same name without encryption or on another port.
     */
    #[DataProvider('foreignOrigins')]
    public function testAnotherOriginIsRefused(string $origin): void
    {
        $this->assertRefused(403, 'foreign_origin', $this->save(['HTTP_ORIGIN' => $origin]));
    }

    /** @return array<string, array{string}> */
    public static function foreignOrigins(): array
    {
        return [
            'another site' => ['https://example.com'],
            'our forum' => ['http://forum.baja.local'],
            'the judge area' => ['http://juiz.baja.local'],
            'a name that starts like ours' => ['http://app.baja.local.example.com'],
            'a name that ends like ours' => ['http://example-app.baja.local'],
            'the other protocol' => ['https://app.baja.local'],
            'another port' => ['http://app.baja.local:8080'],
            'hidden by the browser' => ['null'],
            'empty' => [''],
        ];
    }

    /** Sec-Fetch-Site is the browser's own word on who is asking. */
    #[DataProvider('foreignSites')]
    public function testARequestTheBrowserMarksAsForeignIsRefused(string $site): void
    {
        $this->assertRefused(403, 'foreign_origin', $this->save(['HTTP_SEC_FETCH_SITE' => $site]));
    }

    /** @return array<string, array{string}> */
    public static function foreignSites(): array
    {
        return [
            'another site' => ['cross-site'],
            'another of our own hosts' => ['same-site'],
            'typed in the address bar' => ['none'],
        ];
    }

    /** Old browsers send neither header. They can still save: the token decides. */
    public function testABrowserThatSendsNeitherHeaderCanSave(): void
    {
        $this->assertSame(200, $this->save(['HTTP_ORIGIN' => null, 'HTTP_SEC_FETCH_SITE' => null])->status);
    }

    /** The token is something only our own page could have read. */
    public function testWithoutATokenItIsRefused(): void
    {
        $this->assertRefused(403, 'csrf', $this->save(['HTTP_X_CSRF_TOKEN' => null]));
        $this->assertRefused(403, 'csrf', $this->save(['HTTP_X_CSRF_TOKEN' => '']));
        $this->assertRefused(403, 'csrf', $this->save(['HTTP_X_CSRF_TOKEN' => str_repeat('0', 64)]));
    }

    /** A token inside the body does not count: a form on another site could send one there. */
    public function testATokenInTheBodyDoesNotCount(): void
    {
        $body = (string) json_encode(['_csrf' => SessionToken::current()]);
        $this->assertRefused(403, 'csrf', $this->save(['HTTP_X_CSRF_TOKEN' => null], $body));
    }

    /**
     * The token belongs to one login. After logging in again the old one is
     * worthless, so the app has to ask for a new one.
     */
    public function testATokenFromAnotherLoginIsRefused(): void
    {
        $old = SessionToken::current();
        $_COOKIE['fake_sid'] = md5('the-session-of-a-later-login');
        $this->assertNotSame($old, SessionToken::current());
        $this->assertRefused(403, 'csrf', $this->save(['HTTP_X_CSRF_TOKEN' => $old]));
    }

    /** The judge area's token is for the judge area. */
    public function testTheJudgeAreasTokenIsRefused(): void
    {
        $this->assertRefused(403, 'csrf', $this->save(['HTTP_X_CSRF_TOKEN' => \Baja\Auth\Csrf::token()]));
    }

    /** The three kinds an ordinary form can send, from any site, plus none and a near miss. */
    #[DataProvider('otherContentTypes')]
    public function testABodyNotMarkedAsJsonIsRefused(?string $type): void
    {
        $this->assertRefused(415, 'json_required', $this->save(['CONTENT_TYPE' => $type]));
    }

    /** @return array<string, array{?string}> */
    public static function otherContentTypes(): array
    {
        return [
            'an ordinary form' => ['application/x-www-form-urlencoded'],
            'a form with files' => ['multipart/form-data; boundary=x'],
            'plain text' => ['text/plain'],
            'JSON hidden in plain text' => ['text/plain; application/json'],
            'nothing' => [null],
        ];
    }

    /** "application/json; charset=utf-8" is JSON too. */
    public function testJsonWithACharsetIsAccepted(): void
    {
        $this->assertSame(200, $this->save(['CONTENT_TYPE' => 'application/json; charset=utf-8'])->status);
    }

    /** The body must be one JSON object, {...}, which is what handlers expect. */
    #[DataProvider('badBodies')]
    public function testABodyThatIsNotAJsonObjectIsRefused(string $body): void
    {
        $this->assertRefused(400, 'invalid_json', $this->save(body: $body));
    }

    /** @return array<string, array{string}> */
    public static function badBodies(): array
    {
        return ['empty' => [''], 'cut short' => ['{"value":'], 'a list after a space' => [' [1,2]'], 'a list' => ['[1,2]'], 'a number' => ['7'], 'null' => ['null']];
    }

    /** An empty object is a good body: logging out sends one. */
    public function testAnEmptyObjectIsAccepted(): void
    {
        $this->assertSame([], $this->save(body: '{}')->body['saved']);
    }

    /** Spaces and line ends before the object are JSON too. */
    public function testSpaceBeforeTheObjectIsAccepted(): void
    {
        $this->assertSame(['value' => 7], $this->save(body: " \r\n\t{\"value\":7}")->body['saved']);
    }

    /** All of the above right, and still no: the person has no permission at that place. */
    public function testWithoutThePermissionItIsRefused(): void
    {
        $this->assertRefused(403, 'forbidden', $this->save(address: '/api/app/test/scores?evt=26BR&p=END'));
    }

    /**
     * What a visitor may save (Endpoint, withoutLogin: true) has no login, so no
     * token. The other rules still hold: another site cannot send it.
     */
    public function testAVisitorSavesWithoutATokenButOnlyFromOurPage(): void
    {
        $save = fn(array $changes = [], string $body = '{"value":7}'): \Baja\Api\App\Answer
            => $this->save(['HTTP_X_CSRF_TOKEN' => null] + $changes, $body, address: '/api/app/test/save-without-login');
        $this->assertRefused(403, 'foreign_origin', $save(['HTTP_ORIGIN' => 'https://example.com']));
        $this->assertRefused(403, 'foreign_origin', $save(['HTTP_SEC_FETCH_SITE' => 'cross-site']));
        $this->assertRefused(415, 'json_required', $save(['CONTENT_TYPE' => 'text/plain']));
        $this->assertRefused(400, 'invalid_json', $save(body: '[]'));
        $this->assertSame(200, $save()->status);
        $this->assertSame(1, AppTestEndpoints::$saved);
    }
}
