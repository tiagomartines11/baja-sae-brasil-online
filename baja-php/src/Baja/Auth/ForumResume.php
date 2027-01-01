<?php
declare(strict_types=1);

namespace Baja\Auth;

use Baja\Logger;
use Baja\Url;

/**
 * Keeps the judge area logged in for as long as the forum is.
 *
 * Two things went wrong before this existed (BAJAAPP-86):
 *
 *   - A judge who had ticked "remember me" on the forum was shown the judge
 *     area's login form once the forum session row expired, while the forum
 *     itself still showed them logged in. The forum resumes a session from the
 *     {prefix}_k cookie on its next page; the judge area only reads the
 *     session row, and could not. Now a page that needs a login and finds
 *     none, but sees that cookie, sends the browser once through the forum's
 *     /app.php/baja/resume, where phpBB resumes the session and bounces back
 *     to the same page (bounceIfPossible).
 *
 *   - A judge who only used the judge area was logged out of the forum after
 *     session_length, mid-event: nothing here updated the row's session_time,
 *     and our MySQL user may not. Now a juiz page whose session row is a few
 *     minutes old asks the forum's /app.php/baja/keepalive for it, from the
 *     browser, and phpBB writes it (keepAliveTag).
 *
 * The loop guard is a cookie, MARKER, set on the way out to the forum and
 * cleared on the first page that has a session again. If the browser comes
 * back with it and still no session, the page shows the login form as it
 * always has, instead of bouncing again. A cookie rather than a query
 * parameter so that the URL the judge lands on, and may bookmark, is the one
 * they asked for. A page the browser loads in the background before the
 * user asks for it never sets it (isBackgroundLoad).
 *
 * When does the bounce come back without a session? When the key was
 * revoked, expired or deleted on logout, phpBB answers with an anonymous
 * session and _u=1, so the next page would not bounce again anyway; the
 * marker is for the cases where phpBB cannot answer at all, or its cookies
 * do not stick: the forum down or behind a challenge the browser did not
 * pass, cookies blocked, a cookie_domain that does not cover this host.
 */
final class ForumResume
{
    /** The loop-guard cookie. Host-only: the forum never needs to see it. */
    public const MARKER = 'baja_resume';

    /**
     * Long enough for the round trip through the forum, including a
     * Cloudflare challenge on the forum host; short enough that a judge who
     * gives up on the login form gets the bounce again on their next visit.
     */
    private const MARKER_SECONDS = 120;

    /*
     * What bounceIfPossible() did, as written in its log line. Every page
     * that needs a login and finds none writes one, so "why did this judge
     * get the login form?" can be answered from `docker compose logs
     * baja-app` instead of guessed.
     */
    /** Sent to the forum's /baja/resume. */
    public const OUTCOME_TO_FORUM = 'ida_ao_forum';
    /** Same, for a background load: no loop guard (isBackgroundLoad). */
    public const OUTCOME_TO_FORUM_BACKGROUND = 'ida_ao_forum_em_segundo_plano';
    /** decideResume() said no: see the other fields for which input. */
    public const OUTCOME_LOGIN_FORM = 'formulario_de_login';
    /** The Host is not one of ours, so there is no address to come back to. */
    public const OUTCOME_FOREIGN_HOST = 'host_desconhecido';
    /** Something was printed before the session check, so no redirect. */
    public const OUTCOME_OUTPUT_STARTED = 'saida_ja_iniciada';

    /** The message of that log line, the same for every outcome. */
    public const LOG_MESSAGE = 'Retomada da sessão do fórum';

    /** Header values are cut to this length: enough to read, never a flood. */
    private const HEADER_MAX_LENGTH = 64;

    /**
     * For a page that needs a login and found none: send the browser to the
     * forum to resume the session, when that can work and was not just tried.
     * Returns without doing anything otherwise, and the caller shows the
     * login form. Before any output.
     */
    public static function bounceIfPossible(): void
    {
        $shim = $GLOBALS['user'] ?? null;
        if (!$shim instanceof PhpbbSessionShim) {
            return;
        }
        $alreadyTried = isset($_COOKIE[self::MARKER]);
        if (headers_sent()) {
            self::logDecision(self::OUTCOME_OUTPUT_STARTED, $shim, $alreadyTried);
            return;
        }
        $decision = $shim->resumeDecision($alreadyTried, self::isNavigation($_SERVER));
        if ($decision !== PhpbbSessionShim::RESUME) {
            self::logDecision(self::OUTCOME_LOGIN_FORM, $shim, $alreadyTried);
            return;
        }
        $here = self::currentUrl($_SERVER, Url::scheme(), Url::domain());
        if ($here === null) {
            self::logDecision(self::OUTCOME_FOREIGN_HOST, $shim, $alreadyTried);
            return;
        }
        // A page the browser loads in the background, before the user asks
        // for it, gets the redirect but not the loop guard. Chrome does that
        // while an address is being typed, and drops the background load at
        // the redirect to the forum (another host) without following it. A
        // guard set there made the real page load a second later, the one
        // the user asked for, conclude that the forum had just been tried
        // and failed, and show the login form. See isBackgroundLoad().
        if (self::isBackgroundLoad($_SERVER)) {
            self::logDecision(self::OUTCOME_TO_FORUM_BACKGROUND, $shim, $alreadyTried);
            header('Location: ' . self::resumeUrl($here));
            exit();
        }
        self::logDecision(self::OUTCOME_TO_FORUM, $shim, $alreadyTried);
        self::writeMarker('1', time() + self::MARKER_SECONDS);
        header('Location: ' . self::resumeUrl($here));
        exit();
    }

    /**
     * The same, for the app (GET /api/app/session?resume=1). The app asks in
     * the background, and such a request cannot follow a redirect to another
     * site. So it gets the address, and the page itself goes there, adding
     * ?redirect=<its own address>. Null when resuming cannot work or was just
     * tried. Same rules as bounceIfPossible(), loop guard included. Before
     * any output.
     */
    public static function offerToApp(): ?string
    {
        $shim = $GLOBALS['user'] ?? null;
        if (!$shim instanceof PhpbbSessionShim) {
            return null;
        }
        $alreadyTried = isset($_COOKIE[self::MARKER]);
        // "true": the request is not a navigation, but the page will make one.
        if ($shim->resumeDecision($alreadyTried, true) !== PhpbbSessionShim::RESUME) {
            self::logDecision(self::OUTCOME_LOGIN_FORM, $shim, $alreadyTried);
            return null;
        }
        if (self::isBackgroundLoad($_SERVER)) {
            self::logDecision(self::OUTCOME_TO_FORUM_BACKGROUND, $shim, $alreadyTried);
        } else {
            self::logDecision(self::OUTCOME_TO_FORUM, $shim, $alreadyTried);
            self::writeMarker('1', time() + self::MARKER_SECONDS);
        }
        return Url::forum('/app.php/baja/resume');
    }

    /**
     * The address a page of the app that is already open requests in the
     * background to get its ended session back, or null when that cannot work.
     *
     * Every address of the forum runs phpBB's session_begin(), which turns the
     * "remember me" key into a new session. The keep-alive's is the one that
     * shows nothing and that Cloudflare does not challenge.
     *
     * It neither sets nor looks at MARKER: that stops a page that would go to
     * the forum and back for ever, and here no page goes anywhere. The app
     * tries once each time a session ends (session.svelte.ts).
     */
    public static function backgroundResumeUrl(): ?string
    {
        $shim = $GLOBALS['user'] ?? null;
        // "true": not a navigation, but nothing is redirected either.
        if (!$shim instanceof PhpbbSessionShim || $shim->resumeDecision(false, true) !== PhpbbSessionShim::RESUME) {
            return null;
        }
        return Url::forum('/app.php/baja/keepalive');
    }

    /**
     * Clears the loop guard once there is a session again. Every page with a
     * session runs it (src/phpbb_login.php), so the next expiry gets its
     * bounce. Before any output.
     */
    public static function settle(PhpbbSessionShim $shim): void
    {
        if (isset($_COOKIE[self::MARKER]) && $shim->data['username'] !== '') {
            self::writeMarker('', 1);
        }
    }

    /**
     * The keep-alive for a juiz page's <head>: a request to the forum that
     * makes phpBB refresh the session row, or '' when it is fresh enough
     * (PhpbbSessionShim::KEEPALIVE_AFTER_SECONDS). Fire and forget: the
     * response cannot be read from here (another origin) and is not needed.
     */
    public static function keepAliveTag(): string
    {
        $address = self::keepAliveUrl();
        if ($address === null) {
            return '';
        }
        $url = json_encode($address, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        // credentials "include" sends the forum's cookies; mode "no-cors"
        // because the forum sends no CORS headers and nothing is read back.
        return '<script>if (window.fetch) { fetch(' . $url . ', {mode: "no-cors", credentials: "include", cache: "no-store", keepalive: true}).catch(function () {}); }</script>';
    }

    /**
     * The address the browser should request to keep the forum session alive,
     * or null when the session row is fresh enough or there is none.
     */
    public static function keepAliveUrl(): ?string
    {
        $shim = $GLOBALS['user'] ?? null;
        if (!$shim instanceof PhpbbSessionShim || !$shim->keepAliveNeeded(time())) {
            return null;
        }
        $shim->forgetCachedSession();
        return Url::forum('/app.php/baja/keepalive');
    }

    /**
     * Everything the resume decision looked at, for one log line. Pure.
     *
     * Holds no credential and no personal data: which phpBB cookies exist but
     * not their values, the fetch metadata the browser sent, and which page.
     * No IP address: nginx's access log already has it, next to the time.
     *
     * The headers are the ones that tell a real page load from everything
     * else that can look like one:
     *   - sec_fetch_mode / sec_fetch_dest: "navigate" / "document" when the
     *     browser opens a page;
     *   - sec_purpose: set when the browser loads a page in the background
     *     before the user asks for it (Chrome's "prefetch;prerender" when an
     *     address is being typed; older browsers send Purpose or X-Moz).
     *
     * @param array{tem_sid: bool, tem_chave: bool, usuario_no_cookie: string} $cookies
     *        PhpbbSessionShim::cookieSummary()
     * @param array<string, mixed> $server $_SERVER
     * @return array<string, string|bool>
     */
    public static function diagnosis(string $outcome, array $cookies, bool $alreadyTried, array $server): array
    {
        $header = static function (string $name) use ($server): string {
            $value = $server[$name] ?? '';
            return is_string($value) ? substr($value, 0, self::HEADER_MAX_LENGTH) : '';
        };
        $purpose = $header('HTTP_SEC_PURPOSE');
        if ($purpose === '') {
            $purpose = $header('HTTP_PURPOSE');
        }
        if ($purpose === '') {
            $purpose = $header('HTTP_X_MOZ');
        }

        return [
            'resultado'         => $outcome,
            'tem_sid'           => $cookies['tem_sid'],
            'tem_chave'         => $cookies['tem_chave'],
            'usuario_no_cookie' => $cookies['usuario_no_cookie'],
            'ja_tentou'         => $alreadyTried,
            'metodo'            => $header('REQUEST_METHOD'),
            'sec_fetch_mode'    => $header('HTTP_SEC_FETCH_MODE'),
            'sec_fetch_dest'    => $header('HTTP_SEC_FETCH_DEST'),
            'sec_purpose'       => $purpose,
            'host'              => $header('HTTP_HOST'),
            'pagina'            => $header('SCRIPT_NAME'),
        ];
    }

    /** Writes diagnosis() for this request. */
    private static function logDecision(string $outcome, PhpbbSessionShim $shim, bool $alreadyTried): void
    {
        Logger::info(self::LOG_MESSAGE, self::diagnosis($outcome, $shim->cookieSummary(), $alreadyTried, $_SERVER));
    }

    /** The forum address that resumes the session and comes back to $here. */
    public static function resumeUrl(string $here): string
    {
        return Url::forum('/app.php/baja/resume?redirect=' . rawurlencode($here));
    }

    /**
     * Whether the request is the browser opening a page. Pure.
     *
     * GET or HEAD, and not a script's request: jQuery marks its own with
     * X-Requested-With, and browsers mark every request with Sec-Fetch-Mode,
     * which is "navigate" only for opening a page. A browser too old to send
     * Sec-Fetch-Mode counts as navigating; a script's request through the
     * bounce fails no worse than the login page it would get otherwise.
     *
     * @param array<string, mixed> $server $_SERVER
     */
    public static function isNavigation(array $server): bool
    {
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }
        if (strtolower((string)($server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            return false;
        }
        $mode = strtolower((string)($server['HTTP_SEC_FETCH_MODE'] ?? ''));
        return $mode === '' || $mode === 'navigate';
    }

    /**
     * Whether the browser is loading this page in the background, before the
     * user asked for it. Pure.
     *
     * Browsers mark those requests: Sec-Purpose "prefetch" or
     * "prefetch;prerender" (the standard; Chrome sends the latter while an
     * address is being typed in the address bar), and before that Purpose:
     * prefetch (Chrome) or X-Moz: prefetch (Firefox). Pages the user really
     * opens never carry them.
     *
     * Why it matters here: such a load can be thrown away at any point.
     * Chrome drops it at a redirect to another host, which the trip to the
     * forum is, without following the redirect but after storing the cookies
     * the response set. So nothing set on its way out may change what the
     * real page load does next (bounceIfPossible).
     *
     * @param array<string, mixed> $server $_SERVER
     */
    public static function isBackgroundLoad(array $server): bool
    {
        foreach (['HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_MOZ'] as $name) {
            $value = $server[$name] ?? '';
            if (is_string($value) && stripos($value, 'prefetch') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The address of this request, to come back to; null when the Host is not
     * one of ours. Pure. The forum's validator refuses foreign hosts too, but
     * it would answer with its default page rather than this one.
     *
     * @param array<string, mixed> $server $_SERVER
     */
    public static function currentUrl(array $server, string $scheme, string $domain): ?string
    {
        $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
        $uri  = (string)($server['REQUEST_URI'] ?? '');
        $name = (string)preg_replace('/:\d+$/', '', $host);
        $ours = $domain !== '' && ($name === $domain || str_ends_with($name, '.' . $domain));
        if (!$ours || preg_match('/^[a-z0-9.:-]+$/', $host) !== 1 || !str_starts_with($uri, '/') || str_starts_with($uri, '//')) {
            return null;
        }
        return $scheme . '://' . $host . $uri;
    }

    private static function writeMarker(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::MARKER, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => Url::scheme() === 'https',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
