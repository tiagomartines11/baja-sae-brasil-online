<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Db;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What is the same for every page of the judges' site, asked for through the
 * REAL web server (HttpAccessTest says why): nobody may keep a copy of a
 * page made for somebody, and a session is only the one the forum gave.
 *
 * "Cache-Control" is the header that says who may keep a copy of an answer.
 * "private, no-store" is: nobody, neither the browser nor anything between it
 * and the server. src/bootstrap.php sends it for every page that knows who is
 * logged in, before the page itself runs.
 *
 * Needs the dev stack running: run with BAJA_TEST_DB=1 (see DbTestCase).
 */
final class HttpJudgeSiteTest extends ReviewDbTestCase
{
    use HttpBrowser;

    /** The uploads never look at who is logged in (UploadOverHttpTest). */
    private const NO_SESSION = ['contagem_sync.php'];

    private const ADMIN = self::USER_PREFIX . 'admin';

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        $pages = [];
        foreach (glob(dirname(__DIR__, 3) . '/juiz/*.php') as $file) {
            if (!in_array(basename($file), self::NO_SESSION, true)) {
                $pages[basename($file)] = [basename($file)];
            }
        }
        return $pages;
    }

    /**
     * SITUATION: an administrator opens a page of the judges' site, and then
     * somebody who is not logged in opens the same one.
     * EXPECTED: whatever the page answers (itself, a redirect, a refusal), it
     * says once that nobody may keep the answer.
     */
    #[DataProvider('pages')]
    public function testNobodyMayKeepAPage(string $page): void
    {
        $this->createUser(self::ADMIN, ['index', 'admin']);
        $path = '/' . self::EVENTO_ID . '/' . $page . '?p=' . self::PROVA_ID;

        foreach (['an administrator' => $this->sessionOf(self::ADMIN), 'a visitor' => []] as $who => $cookies) {
            $answer = $this->get($path, $cookies);
            $this->assertLessThan(500, $answer['status'], "$page, $who");
            $this->assertSame(['private, no-store'], $answer['cacheControl'], "$page, $who");
        }
    }

    /**
     * SITUATION: the session cookie as the forum gave it, and then the same
     * one written in another way.
     * EXPECTED: only the first is a session. With any other the browser is
     * sent to the login.
     */
    public function testASessionIsOnlyTheOneTheForumGave(): void
    {
        $this->createUser(self::ADMIN, ['index', 'admin']);
        $cookies = $this->sessionOf(self::ADMIN);
        $sidCookie = getenv('PHPBB_COOKIE_PREFIX') . '_sid';
        $sid = $cookies[$sidCookie];

        $this->assertSame(200, $this->get('/admin_provas.php', $cookies)['status']);
        foreach ([strtoupper($sid), $sid . '%20', '%20' . $sid, $sid . '%00', $sid . '0', substr($sid, 1), ''] as $other) {
            $answer = $this->get('/admin_provas.php', [$sidCookie => $other] + $cookies);
            $this->assertSame(302, $answer['status'], "\"$other\"");
            $this->assertStringContainsString('login.php', $answer['location'], "\"$other\"");
        }
    }
}
