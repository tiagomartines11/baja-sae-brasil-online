<?php
/**
 * Runs ONE page for a database test, the way php-fpm runs it behind
 * nginx, minus the web server and the forum login (JuizPages starts it).
 *
 * Why not a real HTTP request: CI has MySQL but no nginx, no forum and no
 * Redis, and a test that needs them is skipped there, i.e. never runs. The
 * page code is the same either way; what nginx and the forum add is done
 * here by hand:
 *
 *   the event in the URL (/03SE/...)  $_SERVER['REDIRECT_EVENT']
 *   the forum login                   Session::setForcedSession($username)
 *   the forum session cookie          $_COOKIE[<prefix>_sid], a fixed made-up
 *                                     id: the form token (Csrf) is derived
 *                                     from it, so a token the page printed
 *                                     is accepted when posted back
 *   the request                       $_GET, $_POST, $_REQUEST, $_SERVER
 *
 * The PHP command line keeps the status code (http_response_code()) but
 * not the headers. The juiz pages are written in the namespace Baja\Juiz,
 * and PHP looks an unqualified header() up there first, so the header()
 * defined below sees every header the page sets (and passes it on to PHP's
 * own). That is how the test reads where a page redirects to.
 *
 * Argument: a JSON object {page, username, event, get, post}, and
 * optionally:
 *   dir   "juiz" (the default), or "resultados" for a public results page
 *         (its redirects are not recorded: it is in no namespace, so
 *         header() there is PHP's own);
 *   session  {user_id, username} of the forum account that is logged in, in
 *         place of username: the page finds the row by itself, as on the site;
 *   forum the accounts of the forum the page asks, number by name, or
 *         "silent" for one that does not answer. Without it, nobody has one;
 *   site  the program nginx says the address is about (SITE_PROGRAMA);
 *         left out, nothing is passed, as in any script;
 *   server  more $_SERVER values, such as a request header;
 *   input  the body of a request that is not a form, which a page of the
 *         judge area reads from php://input (the same trick as header()).
 * An empty event stands for an address that names none (/index.php), and an
 * empty username for a visitor who is not logged in.
 * Output: one JSON object {status, location, body, logged} on the standard
 * output, written when the page ends, however it ends (normally, exit or
 * die). "logged" is what the page wrote with error_log(), its own log
 * lines, kept apart. PHP's warnings and errors go to the standard error,
 * which JuizPages checks is empty.
 */

namespace Baja\Juiz {
    /** Records the headers the page sets; see above. */
    function header(string $header, bool $replace = true, int $responseCode = 0): void
    {
        $GLOBALS['__juizPageHeaders'][] = $header;
        \header($header, $replace, $responseCode);
    }

    /** The command line has no php://input; see above. */
    function file_get_contents(string $filename): string|false
    {
        return $filename === 'php://input' ? (string) ($GLOBALS['request']['input'] ?? '') : \file_get_contents($filename);
    }
}

namespace {
    $request = json_decode($argv[1] ?? '', true);
    $projectRoot = dirname(__DIR__, 4);
    $dir = (string)($request['dir'] ?? 'juiz');
    if (!in_array($dir, ['juiz', 'resultados'], true)) {
        fwrite(STDERR, "Pasta desconhecida: $dir\n");
        exit(2);
    }
    $juiz = $projectRoot . '/' . $dir;
    $page = (string)($request['page'] ?? '');
    if (preg_match('/^[a-z_]+\.php$/', $page) !== 1 || !is_file($juiz . '/' . $page)) {
        fwrite(STDERR, "Página desconhecida: $page\n");
        exit(2);
    }

    // The forum's cookie names start with this prefix (set in the stack's .env).
    if ((string)getenv('PHPBB_COOKIE_PREFIX') === '') {
        putenv('PHPBB_COOKIE_PREFIX=juizpagetest');
    }
    $_COOKIE = [getenv('PHPBB_COOKIE_PREFIX') . '_sid' => md5('juiz-page-test-session')];

    $_GET = (array)($request['get'] ?? []);
    $_POST = (array)($request['post'] ?? []);
    $_REQUEST = array_merge($_GET, $_POST);
    $query = http_build_query($_GET);
    $_SERVER['REDIRECT_EVENT'] = (string)$request['event'];
    if (isset($request['site'])) {
        $_SERVER['SITE_PROGRAMA'] = (string)$request['site'];
    }
    $_SERVER['SCRIPT_NAME'] = '/' . $page;
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['REQUEST_URI'] = '/' . ($request['event'] === '' ? '' : $request['event'] . '/') . $page . ($query === '' ? '' : '?' . $query);
    $_SERVER['REQUEST_METHOD'] = $_POST === [] && !isset($request['input']) ? 'GET' : 'POST';
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    $_SERVER = (array)($request['server'] ?? []) + $_SERVER;

    // Baja\Logger writes its JSON records to the real standard output,
    // past the output buffer below, which would break the answer this
    // script prints. The pages' log records are not what these tests check.
    putenv('LOG_STDOUT=false');

    // What src/bootstrap.php does for a page, without the forum login.
    require_once $projectRoot . '/vendor/autoload.php';
    require_once $projectRoot . '/src/config.php';
    date_default_timezone_set('America/Sao_Paulo');
    define('Pos', 'Pos'); define('EquipeNum', 'EquipeNum'); define('Equipe', 'Equipe');

    if (isset($request['session'])) {
        // Logged in to the forum as this account, {user_id, username}: the page finds the row by itself.
        $GLOBALS['user'] = (object)['data' => $request['session']];
    } elseif ((string)$request['username'] !== '') {
        \Baja\Session::setForcedSession((string)$request['username']);
    }
    // The page asks this forum, not the real one: nobody has an account but
    // those the test names (FakeForum), and "silent" does not answer.
    $forum = $request['forum'] ?? [];
    $fakeForum = new \Baja\Tests\Support\FakeForum(is_array($forum) ? $forum : []);
    $fakeForum->answers = $forum !== 'silent';
    \Baja\Auth\UserAccounts::useForum($fakeForum);
    if ($dir === 'resultados' && isset($request['session'])) {
        $GLOBALS['_DEV_MODE'] = \Baja\Session::isDeveloper();
    } elseif ($dir === 'resultados') {
        // The public path: no forum session (baja-app-resultados.conf.template).
        putenv('SKIP_AUTH=1');
    }

    // The page's own error_log() lines, kept apart from PHP's warnings.
    $GLOBALS['__juizPageLog'] = (string) tempnam(sys_get_temp_dir(), 'juizpage');
    ini_set('error_log', $GLOBALS['__juizPageLog']);

    $GLOBALS['__juizPageHeaders'] = [];
    ob_start();
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) {
            $body = ob_get_clean() . $body;
        }
        $location = '';
        foreach ($GLOBALS['__juizPageHeaders'] as $header) {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }
        $status = http_response_code();
        $logged = (string) @file_get_contents($GLOBALS['__juizPageLog']);
        @unlink($GLOBALS['__juizPageLog']);
        echo json_encode([
            // header('Location: ...') makes it a 302, as php-fpm would answer.
            'status' => $status === false ? 200 : $status,
            'location' => $location,
            'body' => $body,
            'logged' => $logged,
        ], JSON_INVALID_UTF8_SUBSTITUTE);
    });

    // The last step of src/bootstrap.php. An event that does not exist ends
    // the request here, with a 404.
    \Baja\Evento\EventoDoPedido::definir();

    // php-fpm runs a script from its own folder; the pages count on it.
    chdir($juiz);
    require $juiz . '/' . $page;
}
