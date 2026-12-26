<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Auth\StaffCookie;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST /api/app/logout, then the forum's logout: two steps, because the
 * session belongs to the forum but we keep a copy of it for ten minutes.
 *
 * It is also the only real endpoint that changes something so far, so here
 * the rules for saving are tried through the real web server as well.
 */
final class LogoutTest extends AppHttpTestCase
{
    /** On a shared computer, "Sair" has to mean it: even somebody who kept the cookies is out. */
    public function testAfterLoggingOutTheOldCookiesAreWorthless(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $headers = $this->savingHeaders($this->browser);
        $kept = $this->browser->allCookies();

        $answer = $this->api($this->browser, 'POST', self::LOGOUT, '{}', array_values($headers));
        $this->assertSame(200, $answer['status']);
        $this->assertSame('', $answer['setCookies'][StaffCookie::NAME] ?? null, 'the results cookie is taken away');

        $response = $this->browser->request('GET', $answer['json']['logout_url']);
        $this->assertSame(self::APP . '/', $response['location'], 'the forum sends the browser back to the app');
        $this->assertFalse($this->session($this->browser)['logged_in']);

        $this->browser->replaceCookies($kept);
        $this->assertFalse($this->session($this->browser)['logged_in'], 'the old cookies still work');
    }

    /** When our half fails, the app goes to the forum's logout all the same, with the address it already has. */
    public function testTheForumsLogoutWorksWithoutOurHalf(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->browser->request('GET', $this->session($this->browser)['logout_url']);
        $this->assertFalse($this->session($this->browser)['logged_in']);
    }

    /** Volunteers can log out too, though they have no row in our table. */
    public function testAVolunteerCanLogOut(): void
    {
        $this->logInToTheApp($this->browser, self::VOLUNTEER);
        $answer = $this->api($this->browser, 'POST', self::LOGOUT, '{}', array_values($this->savingHeaders($this->browser)));
        $this->assertSame(200, $answer['status']);
    }

    /**
     * The good request with one thing wrong, for each rule. The person must
     * still be logged in afterwards: the refusal came before anything was done.
     *
     * @param array<string, ?string> $change header to replace, or take away with null
     */
    #[DataProvider('spoiledRequests')]
    public function testEachRuleRefusesOnItsOwn(array $change, string $body, int $status, string $code): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $headers = array_filter($change + $this->savingHeaders($this->browser), static fn(?string $header): bool => $header !== null);
        $answer = $this->api($this->browser, 'POST', self::LOGOUT, $body, array_values($headers));
        $this->assertSame([$status, $code], [$answer['status'], $answer['json']['code']]);
        $this->assertTrue($this->session($this->browser)['logged_in']);
    }

    /** @return array<string, array{array<string, ?string>, string, int, string}> */
    public static function spoiledRequests(): array
    {
        return [
            'sent by another site' => [['origin' => 'Origin: https://example.com'], '{}', 403, 'foreign_origin'],
            'marked as foreign by the browser' => [['site' => 'Sec-Fetch-Site: cross-site'], '{}', 403, 'foreign_origin'],
            'no token' => [['token' => null], '{}', 403, 'csrf'],
            'an ordinary form' => [['type' => 'Content-Type: application/x-www-form-urlencoded'], 'a=1', 415, 'json_required'],
            'broken JSON' => [[], '{', 400, 'invalid_json'],
        ];
    }

    /** A visitor has nothing to log out of. */
    public function testAVisitorIsToldTheyAreNotLoggedIn(): void
    {
        $answer = $this->api($this->browser, 'POST', self::LOGOUT, '{}', ['Content-Type: application/json']);
        $this->assertSame([401, 'not_logged_in'], [$answer['status'], $answer['json']['code']]);
    }
}
