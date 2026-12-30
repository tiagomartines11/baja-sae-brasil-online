<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App;

use Baja\Tests\Auth\Http\Browser;
use Baja\Tests\Support\WritableTestDatabase;

/**
 * GET /api/app/session: "who am I?", the first thing every page of the app
 * asks. Everything the person sees next depends on it: their name in the
 * header or the "Entrar" link, which menus exist, and whether saving works.
 */
final class SessionTest extends AppHttpTestCase
{
    /** Not logged in is a normal answer, with all that the login form needs. */
    public function testAVisitorGetsWhatTheLoginFormNeeds(): void
    {
        $session = $this->session($this->browser);
        $this->assertFalse($session['logged_in']);
        $this->assertSame(self::FORUM . '/app.php/baja/login?redirect=' . rawurlencode(self::APP . '/entrar/retorno'), $session['login']['action']);
        // The forum accepts the form only when this value is also in a cookie.
        $this->assertSame($session['login']['csrf_token'], $this->browser->cookie('baja_csrf', 'forum.baja.local'));
        $this->assertNull($session['login']['resume_url']);
    }

    /** The links under the login form lead to real pages of the forum. */
    public function testTheForumLinksOfTheLoginFormWork(): void
    {
        $login = $this->session($this->browser)['login'];
        foreach (['register_url', 'forgot_password_url', 'forum_login_url'] as $link) {
            $stops = $this->browser->open($login[$link]);
            $this->assertSame(200, end($stops)['status'], $link);
        }
    }

    /** A judge logs in: their name, what they may do, and the token for saving. */
    public function testAJudgeIsRecognised(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $session = $this->session($this->browser);
        $this->assertTrue($session['logged_in']);
        $this->assertMatchesRegularExpression('/^\d+$/', $session['user']['code'], 'a number, and nothing about who it is');
        $this->assertSame(['username' => 'juiz1', 'has_account' => true, 'has_roles' => true, 'leads_activity' => false], array_diff_key($session['user'], ['code' => 0]));
        $this->assertContains('prova.enter_scores', $session['permissions']);
        $this->assertNotContains('role.manage', $session['permissions'], 'a judge does not manage roles');
    }

    /**
     * A volunteer: a forum account and nothing here. It is an ordinary
     * logged-in answer, with no roles, and with a token, because the
     * volunteer sign-up form will save.
     *
     * And looking must not create a `user` row for them: that row is what
     * lets a person into the judge area.
     */
    public function testAForumAccountWithoutARowIsLoggedInWithoutRoles(): void
    {
        $this->logInToTheApp($this->browser, self::VOLUNTEER);
        $session = $this->session($this->browser);
        $this->assertTrue($session['logged_in']);
        $this->assertSame(['username' => self::VOLUNTEER, 'code' => null, 'has_account' => false, 'has_roles' => false, 'leads_activity' => false], $session['user']);
        $this->assertSame([], $session['permissions']);
        $this->assertNotSame('', $session['csrf_token']);

        $this->assertNull(WritableTestDatabase::whyUnavailable());
        $rows = WritableTestDatabase::separatePdo()->prepare('SELECT COUNT(*) FROM user WHERE username = ?');
        $rows->execute([self::VOLUNTEER]);
        $this->assertSame(0, (int) $rows->fetchColumn(), 'a `user` row was created');
    }

    /**
     * SITUATION: juiz2 changes their name on the forum, and a volunteer takes
     * the name "juiz2".
     * EXPECTED: the judge has the same roles, under the name that our logs
     * know. The volunteer is still somebody without a row or a role.
     */
    public function testRolesFollowTheAccountAndNotTheName(): void
    {
        [$judge, $volunteer] = [$this->forumUserId('juiz2'), $this->forumUserId(self::VOLUNTEER)];
        $rename = fn(int $id, string $name): bool => $this->forumDb()->prepare('UPDATE phpbb_users SET username = ?, username_clean = ? WHERE user_id = ?')->execute([$name, $name, $id]);
        $newcomer = new Browser();
        try {
            $rename($judge, 'juiz2renomeado');
            $rename($volunteer, 'juiz2');
            $this->logInToTheApp($this->browser, 'juiz2renomeado');
            $this->logInToTheApp($newcomer, 'juiz2');
            $this->assertSame(['juiz2', true, true], array_values(array_intersect_key($this->session($this->browser)['user'], ['username' => 0, 'has_account' => 0, 'has_roles' => 0])));
            $theirs = $this->session($newcomer);
            $this->assertSame(['juiz2', null, false, false], [$theirs['user']['username'], $theirs['user']['code'], $theirs['user']['has_account'], $theirs['user']['has_roles']]);
            $this->assertSame([], $theirs['permissions']);
        } finally {
            $this->forumDb()->exec("DELETE FROM phpbb_sessions WHERE session_user_id IN ($judge, $volunteer)");
            $rename($volunteer, self::VOLUNTEER);
            $rename($judge, 'juiz2');
        }
    }

    /**
     * Two judges and a volunteer use the app at the same time, behind the
     * same address, their requests mixed. Each must get only their own
     * answer. A shared cache or a variable left over from the previous
     * request would show up here as somebody else's name.
     */
    public function testNobodyReceivesAnothersAnswer(): void
    {
        $browsers = [];
        foreach (['juiz1', 'juiz2', self::VOLUNTEER] as $username) {
            $browsers[$username] = new Browser();
            $this->logInToTheApp($browsers[$username], $username);
        }
        $tokens = [];
        for ($round = 0; $round < 10; $round++) {
            foreach ($browsers as $username => $browser) {
                $session = $this->session($browser);
                $this->assertSame($username, $session['user']['username']);
                $tokens[$username][] = $session['csrf_token'];
            }
            $this->assertFalse($this->session(new Browser())['logged_in'], 'a visitor in between is nobody');
        }
        foreach ($tokens as $username => $received) {
            $this->assertCount(1, array_unique($received), "$username's token must not change by itself");
        }
        $this->assertCount(3, array_unique(array_column($tokens, 0)), 'each has a token of their own');
    }

    /**
     * juiz2 logged in on the computer where juiz1 had a form open. juiz1 can
     * log in over them, without juiz2 logging out first: what the login form
     * needs is there for who is logged in too. The token for saving changes
     * with the person, so the two can never save in each other's name.
     */
    public function testSomebodyElseCanLogInOverAnOpenSession(): void
    {
        $this->logInToTheApp($this->browser, 'juiz2');
        $before = $this->session($this->browser);
        $this->logInToTheApp($this->browser, 'juiz1');
        $after = $this->session($this->browser);
        $this->assertSame(['juiz2', 'juiz1'], [$before['user']['username'], $after['user']['username']]);
        $this->assertNotSame($before['csrf_token'], $after['csrf_token']);
    }

    /** One person's token cannot save in another's session. */
    public function testAnothersTokenIsRefused(): void
    {
        $other = new Browser();
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->logInToTheApp($other, 'juiz2');
        $headers = ['token' => $this->savingHeaders($other)['token']] + $this->savingHeaders($this->browser);
        $answer = $this->api($this->browser, 'POST', self::LOGOUT, '{}', array_values($headers));
        $this->assertSame([403, 'csrf'], [$answer['status'], $answer['json']['code']]);
    }

    /** The same for loading, with real logins: juiz1's open page gets nothing of juiz2's. */
    public function testAnOpenPageLoadsNothingOfTheNextPersons(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $token = 'X-CSRF-Token: ' . $this->session($this->browser)['csrf_token'];
        $this->assertSame(200, $this->api($this->browser, 'GET', '/api/app/home', headers: [$token])['status']);

        $this->logInToTheApp($this->browser, 'juiz2');
        $answer = $this->api($this->browser, 'GET', '/api/app/home', headers: [$token]);
        $this->assertSame([403, 'csrf'], [$answer['status'], $answer['json']['code']]);
    }

    /** Made-up session cookies are nobody, not an error. */
    public function testAMadeUpSessionIsNobody(): void
    {
        $this->browser->setCookie($this->prefix . '_sid', str_repeat('a', 32), 'baja.local');
        $this->browser->setCookie($this->prefix . '_u', '2', 'baja.local');
        $this->assertFalse($this->session($this->browser)['logged_in']);
    }

    /**
     * The forum ends a session after an hour without a visit to the FORUM. A
     * judge working in the app all morning never goes there, so after a few
     * minutes the answer includes an address that tells the forum the person
     * is still around. Requested once, it is not asked for again right away.
     */
    public function testTheForumSessionIsKeptAlive(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->assertNull($this->session($this->browser)['keep_alive_url'], 'a fresh session needs nothing');

        $this->ageSession(20 * 60);
        $address = $this->session($this->browser)['keep_alive_url'];
        $this->assertSame(self::FORUM . '/app.php/baja/keepalive', $address);

        $this->browser->request('GET', $address);
        $this->assertLessThan(60, time() - $this->sessionRow((string) $this->sid())['session_time'], 'the forum did not refresh the session');
        $this->assertNull($this->session($this->browser)['keep_alive_url']);
    }

    /** Judges skip the cache of the public results; the cookie for it is set on logging in here too. */
    public function testStaffGetTheirResultsCookieAndVolunteersDoNot(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $this->assertNotSame('', $this->api($this->browser, 'GET', self::SESSION)['setCookies'][\Baja\Auth\StaffCookie::NAME] ?? '');
        $volunteer = new Browser();
        $this->logInToTheApp($volunteer, self::VOLUNTEER);
        $this->assertSame('', $this->api($volunteer, 'GET', self::SESSION)['setCookies'][\Baja\Auth\StaffCookie::NAME] ?? '');
    }
}
