<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Auth;

use Baja\Auth\ForumResume;
use PHPUnit\Framework\TestCase;

/**
 * The two facts about a request that the bounce to the forum depends on
 * (BAJAAPP-86; PhpbbSessionShimTest explains the bounce itself):
 *
 *   - is the browser opening a page? Only then can it be sent to the forum
 *     and back; a form's POST or a script's request would break on the way;
 *   - which address to come back to? The page the judge asked for, and only
 *     on one of our own hosts.
 */
final class ForumResumeTest extends TestCase
{
    // --- isNavigation ---------------------------------------------------------

    public function testOpeningAPageIsANavigation(): void
    {
        $this->assertTrue(ForumResume::isNavigation(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'navigate']));
    }

    /** A browser too old to send Sec-Fetch-Mode is assumed to be opening a page. */
    public function testAGetWithoutFetchMetadataIsANavigation(): void
    {
        $this->assertTrue(ForumResume::isNavigation(['REQUEST_METHOD' => 'GET']));
    }

    public function testAPostIsNot(): void
    {
        $this->assertFalse(ForumResume::isNavigation(['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_MODE' => 'navigate']));
    }

    public function testAScriptsRequestIsNot(): void
    {
        $this->assertFalse(ForumResume::isNavigation(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'cors']));
        $this->assertFalse(ForumResume::isNavigation(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'same-origin']));
        $this->assertFalse(ForumResume::isNavigation(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));
    }

    // --- isBackgroundLoad ---------------------------------------------------------
    //
    // THE BUG THESE TESTS ARE ABOUT
    //
    // A judge typing the judge area's address on Chrome got the login form
    // every time their forum session had expired, even with "remember me".
    // While the address was still being typed, Chrome loaded the page in the
    // background. That load was sent towards the forum and set the "already
    // tried" cookie (the loop guard), then Chrome threw it away without
    // visiting the forum. A second later the judge pressed Enter; the real
    // load saw the loop guard and gave up. Background loads are now told
    // apart by the header the browser adds to them, and set no loop guard.

    /** What Chrome sends while an address is being typed. */
    public function testChromesAddressBarPreloadIsABackgroundLoad(): void
    {
        $this->assertTrue(ForumResume::isBackgroundLoad(['HTTP_SEC_PURPOSE' => 'prefetch;prerender']));
    }

    /** A plain prefetch (a page asked for "just in case") counts too. */
    public function testAPrefetchIsABackgroundLoad(): void
    {
        $this->assertTrue(ForumResume::isBackgroundLoad(['HTTP_SEC_PURPOSE' => 'prefetch']));
    }

    /** The older names of the same header: Chrome's Purpose and Firefox's X-Moz. */
    public function testTheOlderHeadersCountToo(): void
    {
        $this->assertTrue(ForumResume::isBackgroundLoad(['HTTP_PURPOSE' => 'prefetch']));
        $this->assertTrue(ForumResume::isBackgroundLoad(['HTTP_X_MOZ' => 'prefetch']));
    }

    /** Opening a page normally sends none of them: not a background load. */
    public function testAnOrdinaryPageLoadIsNot(): void
    {
        $this->assertFalse(ForumResume::isBackgroundLoad(['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_MODE' => 'navigate']));
        $this->assertFalse(ForumResume::isBackgroundLoad([]));
    }

    /** A header with some other purpose, or not even text, is not one either. */
    public function testOtherValuesAreNot(): void
    {
        $this->assertFalse(ForumResume::isBackgroundLoad(['HTTP_SEC_PURPOSE' => 'something-else']));
        $this->assertFalse(ForumResume::isBackgroundLoad(['HTTP_SEC_PURPOSE' => ['prefetch']]));
    }

    // --- currentUrl -------------------------------------------------------------

    public function testThePageAskedForIsWhereTheBrowserComesBack(): void
    {
        $this->assertSame(
            'https://juiz.bajasaebrasil.net/26BR/prova.php?p=END&x=1',
            ForumResume::currentUrl(
                ['HTTP_HOST' => 'juiz.bajasaebrasil.net', 'REQUEST_URI' => '/26BR/prova.php?p=END&x=1'],
                'https',
                'bajasaebrasil.net'
            )
        );
    }

    /** A port, as on a dev machine running two stacks side by side, is kept. */
    public function testAPortIsKept(): void
    {
        $this->assertSame(
            'http://juiz.baja.local:8086/index.php',
            ForumResume::currentUrl(['HTTP_HOST' => 'juiz.baja.local:8086', 'REQUEST_URI' => '/index.php'], 'http', 'baja.local')
        );
    }

    /** A Host header naming somebody else's site: no bounce at all. */
    public function testAForeignHostIsRefused(): void
    {
        foreach (['evil.example', 'baja.local.evil.example', 'evilbaja.local', 'juiz.baja.local@evil.example', ''] as $host) {
            $this->assertNull(
                ForumResume::currentUrl(['HTTP_HOST' => $host, 'REQUEST_URI' => '/index.php'], 'http', 'baja.local'),
                $host
            );
        }
    }

    public function testAPathThatIsNotOneIsRefused(): void
    {
        foreach (['', 'index.php', '//evil.example/'] as $uri) {
            $this->assertNull(
                ForumResume::currentUrl(['HTTP_HOST' => 'juiz.baja.local', 'REQUEST_URI' => $uri], 'http', 'baja.local'),
                $uri
            );
        }
    }

    /** The address back travels as one parameter, whatever it contains. */
    public function testTheResumeAddressCarriesTheWholePage(): void
    {
        $url = ForumResume::resumeUrl('http://juiz.baja.local/prova.php?p=END&x=1');
        $this->assertStringEndsWith('/app.php/baja/resume?redirect=http%3A%2F%2Fjuiz.baja.local%2Fprova.php%3Fp%3DEND%26x%3D1', $url);
        $this->assertStringStartsWith('http://forum.', $url);
    }
    // --- diagnosis: the log line written for every page that needs a login
    // and finds none ------------------------------------------------------------
    //
    // WHY THIS EXISTS
    //
    // A judge reported "I have to log in again after a day away, but the forum
    // remembers me". The logs could not say why, because nothing was written
    // when the judge area decided to show the login form instead of fetching
    // the session back from the forum. Now that decision writes one line,
    // built by ForumResume::diagnosis(). These tests pin what goes into it.
    //
    // HOW TO READ THEM
    //
    // diagnosis() takes plain values (no real request, no real cookies), so
    // each test builds a pretend request as an array shaped like PHP's
    // $_SERVER, calls diagnosis(), and checks one field of the answer.

    /** A typical pretend request: Chrome opening a judge page by itself. */
    private const CHROME_OPENING_A_PAGE = [
        'REQUEST_METHOD'      => 'GET',
        'HTTP_SEC_FETCH_MODE' => 'navigate',
        'HTTP_SEC_FETCH_DEST' => 'document',
        'HTTP_HOST'           => 'juiz.bajasaebrasil.net',
        'SCRIPT_NAME'         => '/index.php',
    ];

    /** What PhpbbSessionShim::cookieSummary() says for a judge with "remember me". */
    private const REMEMBERED_JUDGE = ['tem_sid' => true, 'tem_chave' => true, 'usuario_no_cookie' => 'usuario'];

    /** Every field the log line promises, so a missing one fails loudly. */
    public function testTheLineHasEveryField(): void
    {
        $line = ForumResume::diagnosis(ForumResume::OUTCOME_TO_FORUM, self::REMEMBERED_JUDGE, false, self::CHROME_OPENING_A_PAGE);

        $this->assertSame(
            ['resultado', 'tem_sid', 'tem_chave', 'usuario_no_cookie', 'ja_tentou', 'metodo',
             'sec_fetch_mode', 'sec_fetch_dest', 'sec_purpose', 'host', 'pagina'],
            array_keys($line)
        );
    }

    /** The outcome and the cookie summary are copied as they were given. */
    public function testTheOutcomeAndCookiesAreCopied(): void
    {
        $line = ForumResume::diagnosis(ForumResume::OUTCOME_LOGIN_FORM, self::REMEMBERED_JUDGE, true, self::CHROME_OPENING_A_PAGE);

        $this->assertSame('formulario_de_login', $line['resultado']);
        $this->assertTrue($line['tem_sid']);
        $this->assertTrue($line['tem_chave']);
        $this->assertSame('usuario', $line['usuario_no_cookie']);
        // ja_tentou is the loop-guard cookie: true means "the browser came
        // back from the forum a moment ago and still had no session".
        $this->assertTrue($line['ja_tentou']);
    }

    /** The headers that tell a real page load apart are recorded. */
    public function testTheFetchMetadataIsRecorded(): void
    {
        $line = ForumResume::diagnosis(ForumResume::OUTCOME_TO_FORUM, self::REMEMBERED_JUDGE, false, self::CHROME_OPENING_A_PAGE);

        $this->assertSame('GET', $line['metodo']);
        $this->assertSame('navigate', $line['sec_fetch_mode']);
        $this->assertSame('document', $line['sec_fetch_dest']);
        $this->assertSame('juiz.bajasaebrasil.net', $line['host']);
        $this->assertSame('/index.php', $line['pagina']);
        // An ordinary page load is not a background one: no purpose.
        $this->assertSame('', $line['sec_purpose']);
    }

    /**
     * Chrome loads a page in the background while an address is still being
     * typed, and marks that request with Sec-Purpose. This is the suspect in
     * the "login again after a day" report, so it must show in the log.
     */
    public function testABackgroundLoadIsRecognisable(): void
    {
        $server = self::CHROME_OPENING_A_PAGE + ['HTTP_SEC_PURPOSE' => 'prefetch;prerender'];

        $line = ForumResume::diagnosis(ForumResume::OUTCOME_TO_FORUM, self::REMEMBERED_JUDGE, false, $server);

        $this->assertSame('prefetch;prerender', $line['sec_purpose']);
    }

    /** Older browsers say the same with "Purpose" or "X-Moz"; those count too. */
    public function testOlderBackgroundLoadHeadersAreRecognisable(): void
    {
        $purpose = ForumResume::diagnosis('x', self::REMEMBERED_JUDGE, false, ['HTTP_PURPOSE' => 'prefetch']);
        $mozilla = ForumResume::diagnosis('x', self::REMEMBERED_JUDGE, false, ['HTTP_X_MOZ' => 'prefetch']);

        $this->assertSame('prefetch', $purpose['sec_purpose']);
        $this->assertSame('prefetch', $mozilla['sec_purpose']);
    }

    /** A request with none of these headers gives empty strings, not errors. */
    public function testMissingHeadersAreEmpty(): void
    {
        $line = ForumResume::diagnosis('x', self::REMEMBERED_JUDGE, false, []);

        foreach (['metodo', 'sec_fetch_mode', 'sec_fetch_dest', 'sec_purpose', 'host', 'pagina'] as $field) {
            $this->assertSame('', $line[$field], $field);
        }
    }

    /** A huge header cannot flood the log: every value is cut to 64 characters. */
    public function testLongHeadersAreCut(): void
    {
        $line = ForumResume::diagnosis('x', self::REMEMBERED_JUDGE, false, ['HTTP_HOST' => str_repeat('a', 500)]);

        $this->assertSame(64, strlen($line['host']));
    }

    /**
     * The line is for reading in `docker compose logs`, so it must never carry
     * the session id or the "remember me" key: anyone holding those is logged
     * in as the judge. diagnosis() is not even given the cookie values, only
     * the summary; this checks that no field sneaks a value in through $server.
     */
    public function testNoCookieValueReachesTheLine(): void
    {
        $server = self::CHROME_OPENING_A_PAGE + ['HTTP_COOKIE' => 'phpbb3_x_sid=SEGREDO; phpbb3_x_k=CHAVE'];

        $line = ForumResume::diagnosis(ForumResume::OUTCOME_TO_FORUM, self::REMEMBERED_JUDGE, false, $server);

        $encoded = (string)json_encode($line);
        $this->assertStringNotContainsString('SEGREDO', $encoded);
        $this->assertStringNotContainsString('CHAVE', $encoded);
    }
}
