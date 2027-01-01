<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Auth\ForumResume;

/**
 * "Lembrar-me": the forum's session ran out, but the browser holds a key that
 * gets a new one. Only the forum can exchange it, so the page has to go there
 * once and come back. The API tells the page when that is worth doing.
 *
 * The trip must never repeat by itself: a page that keeps jumping to the
 * forum and back can never be used. The same rules as the judge area's
 * (tests/Auth/Http/ResumeTest.php).
 */
final class ResumeTest extends AppHttpTestCase
{
    /** The whole trip: session gone, there and back, logged in again. */
    public function testTheTripBringsTheSessionBack(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->expireSession();

        $session = $this->session($this->browser, '?resume=1');
        $this->assertFalse($session['logged_in']);
        $this->assertSame(self::FORUM . '/app.php/baja/resume', $session['login']['resume_url']);

        $back = self::APP . '/resultados?evt=26BR';
        $response = $this->browser->request('GET', $session['login']['resume_url'] . '?redirect=' . rawurlencode($back));
        $this->assertSame($back, $response['location'], 'the forum sends the page back to where it was');
        $this->assertSame('juiz1', $this->session($this->browser, '?resume=1')['user']['username']);
        $this->assertNull($this->browser->cookie(ForumResume::MARKER, 'app.baja.local'), 'ready for the next time');
    }

    /** The trip was made and did not help: the second time the answer is the login form, not another trip. */
    public function testTheTripIsOfferedOnlyOnce(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->expireSession();
        $this->assertNotNull($this->session($this->browser, '?resume=1')['login']['resume_url']);
        $this->assertNull($this->session($this->browser, '?resume=1')['login']['resume_url']);
    }

    /**
     * Someone is filling in a form when the session ends. Leaving the page
     * would throw away what they typed, so that page asks without "resume",
     * is not offered the trip, and does not use up the one try either.
     */
    public function testAPageThatCannotLeaveIsNotOfferedTheTrip(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->expireSession();
        $this->assertNull($this->session($this->browser)['login']['resume_url']);
        $this->assertNotNull($this->session($this->browser, '?resume=1')['login']['resume_url']);
    }

    /**
     * While somebody types an address, Chrome may load the page in advance
     * and then throw it away. That must not use up the one try, or the real
     * page a second later would show a login form for no reason.
     */
    public function testAPageLoadedInAdvanceDoesNotUseUpTheTry(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->expireSession();
        $this->api($this->browser, 'GET', self::SESSION . '?resume=1', null, ['Sec-Purpose: prefetch;prerender']);
        $this->assertNull($this->browser->cookie(ForumResume::MARKER, 'app.baja.local'));
        $this->assertNotNull($this->session($this->browser, '?resume=1')['login']['resume_url']);
    }

    /** Without "Lembrar-me" there is no key, and the trip would be for nothing. */
    public function testWithoutTheKeyThereIsNoTrip(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->expireSession();
        $login = $this->session($this->browser, '?resume=1')['login'];
        $this->assertNull($login['resume_url']);
        $this->assertNull($login['background_resume_url']);
    }

    /**
     * SITUATION: somebody is filling in a form, with "Lembrar-me", when the
     * session ends. The page cannot make the trip.
     * EXPECTED: it gets an address to request in the background. After that
     * the same person is logged in, and the forum has given the browser a new
     * key, for the next time.
     */
    public function testAnOpenPageGetsTheSessionBackWithoutLeaving(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->assertNull($this->session($this->browser)['login']['background_resume_url'], 'nothing to bring back yet');
        $key = (string) $this->cookie('_k');
        $this->expireSession();

        $address = $this->session($this->browser)['login']['background_resume_url'];
        $this->assertSame(self::FORUM . '/app.php/baja/keepalive', $address);
        $answer = $this->browser->request('GET', $address);
        $this->assertSame([204, ''], [$answer['status'], $answer['location']], 'an answer that shows nothing and leads nowhere');

        $this->assertSame('juiz1', $this->session($this->browser)['user']['username']);
        $this->assertNotContains((string) $this->cookie('_k'), ['', $key], 'phpBB changes the key when it uses it');
        $this->assertFalse($this->keyExists($key));
    }

    /**
     * The two ways do not get in each other's way: asking for the address in
     * the background does not use up the one trip of a page that is opening,
     * and it is still given after that trip was offered.
     */
    public function testTheBackgroundWayDoesNotUseUpTheTrip(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->expireSession();
        $this->assertNotNull($this->session($this->browser)['login']['background_resume_url']);
        $this->assertNull($this->browser->cookie(ForumResume::MARKER, 'app.baja.local'));
        $this->assertNotNull($this->session($this->browser, '?resume=1')['login']['resume_url']);
        $this->assertNotNull($this->session($this->browser)['login']['background_resume_url']);
    }

    /** Whoever logged out is not brought back: the forum deletes the key. */
    public function testWhoLoggedOutIsNotBroughtBack(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1', rememberMe: true);
        $this->browser->request('GET', $this->session($this->browser)['logout_url']);
        $session = $this->session($this->browser);
        $this->assertFalse($session['logged_in']);
        $this->assertNull($session['login']['background_resume_url']);
    }
}
