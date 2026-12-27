<?php
// Error display is decided twice, and the two decisions must agree: once here,
// before the autoloader, so that a failure inside vendor/autoload.php or
// config.php cannot leak a stack trace, and again below once Baja\Util\Env is
// loadable. Only the second can use Env, hence the raw getenv() here.
//
// Deliberately keyed on ENV alone, not on SKIP_AUTH. Those are unrelated
// questions — SKIP_AUTH says "this endpoint has no phpBB session", not "this
// endpoint is safe to print filesystem paths to". Tying them together is what
// left display_errors on in production for every vhost except the one
// resultados location that happens to set the flag.
ini_set('log_errors', '1');
if (getenv('ENV') === 'prod') {
    ini_set('display_errors', 'Off');
}

// The site's clock is São Paulo's, and it must be set before ANYTHING
// reads the database or makes a date. The grants' dates (user_role
// .valid_until) are stored as São Paulo wall-clock time; the first page
// code that loads them runs inside the session setup below (the staff
// cookie asks whether the user holds any grant). With this line further
// down, as it used to be, those grants were read as UTC and every limit
// and end came out three hours early ("until 20:59:59" for a grant that
// ends at 23:59:59). tests/Unit/Rbac/TimezoneOrderTest.php keeps it here.
date_default_timezone_set('America/Sao_Paulo');

$_REQUEST = array_merge($_GET, $_POST);
require_once(__DIR__ . "/../vendor/autoload.php");
require_once(__DIR__ . "/config.php");

// error_reporting stays at E_ALL in every environment: production still needs
// notices in the log, it just must not render them into the response. In dev
// they render, which is the point of dev.
error_reporting(E_ALL);
// The app's API (app-api/, set by its nginx location) answers JSON only, so
// it never displays errors, in development either.
$isAppApi = !empty($_SERVER['BAJA_APP_API']);
ini_set('display_errors', \Baja\Util\Env::isProduction() || $isAppApi ? 'Off' : 'On');

// Rate-limit API endpoints. Deliberately ahead of phpbb_login.php so a
// throttled request is rejected before paying for session setup.
// BAJA_API_VHOST is set by the API vhost (baja-infra/nginx/conf.d*/baja-app-api.conf).
// It is needed because on that vhost the URI carries no /api/ prefix to detect —
// api.example/auth/login.php, not example/api/auth/login.php.
$isApiVhost = !empty($_SERVER['BAJA_API_VHOST']);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

// The app's API counts its own requests, per person (Baja\Api\App\Limits).
if (!$isAppApi && ($isApiVhost || strpos($requestPath, '/api/') === 0)) {
    // Who the request counts against: the IP today (REMOTE_ADDR, never a
    // header), an API key one day. Decided in one place; see there.
    $clientId = \Baja\Api\RateLimiter::clientIdentifier($_SERVER);

    // Canonicalise to a /api/... path before handing it over. RateLimiter
    // picks the limit by pattern-matching the endpoint (/api/auth/login.php
    // gets 3/min, /api/auth/ 5/min), so on the API vhost an unprefixed path
    // would silently fall through to the generic read/write limits and give
    // the login endpoint 30/min.
    $endpoint = $isApiVhost ? '/api' . $requestPath : $requestPath;

    // Enforce rate limits (returns 429 and exits if exceeded)
    \Baja\Api\RateLimiter::enforce(
        $clientId,
        $endpoint,
        $_SERVER['REQUEST_METHOD'] ?? 'GET'
    );
}

if (!getenv('SKIP_AUTH')) {
    require_once(__DIR__ . "/phpbb_login.php");
    $_DEV_MODE = $user->data["username"] == "Tiago" || $user->data["username"] == "jbresolin";

    // The cookie that lets a judge skip the results cache (docs/results-caching.md):
    // set for users with judge permissions, cleared for everybody else. Every
    // page with a session does it, so a judge gets it on the page the login
    // lands on, and a new value from .env on their next page. Not on the API
    // vhost, which serves programs, not judges' browsers.
    if (!$isApiVhost) {
        \Baja\Auth\StaffCookie::sync(\Baja\Session::getCurrentUserOrNull());
    }
} else {
    // No error-reporting changes here on purpose. Whether a request renders
    // errors is decided at the top of this file, from ENV alone; a SKIP_AUTH
    // endpoint in dev should behave like every other dev endpoint.
    $_DEV_MODE = false;
}
// Ajuste para que solveFormula não gere erro com php > 7
define('Pos', 'Pos'); define('EquipeNum', 'EquipeNum'); define('Equipe', 'Equipe');

use Baja\Model\EventoQuery;

// Lógica para seleção de evento se não houver request de um eveno específico (substituição ao setup manual em .htaccess)
// Não vale para a API do app: lá o evento vem sempre no endereço.
if (!$isAppApi && empty($_SERVER['REDIRECT_EVENT'])) {
    try {
        // Tenatativa 1: Evento marcado como "em andamento"
        $event = EventoQuery::create()
            ->filterByEmAndamento(true)
            ->orderByAno('desc')
            ->orderByTipo('asc')
            ->findOne();

        // Tenatativa 2: Baja Nacional (tipo=0) com maior ano
        if (!$event) {
            $event = EventoQuery::create()
                ->filterByTipo(0)
                ->orderByAno('desc')
                ->findOne();
        }

        // Fallback: primeiro nacional com registro
        if ($event) {
            $_SERVER['REDIRECT_EVENT'] = $event->getEventoId();
        } else {
            $_SERVER['REDIRECT_EVENT'] = '11BR';
        }

    } catch (Exception $e) {
        // Fallback para catástrofes
        $_SERVER['REDIRECT_EVENT'] = '11BR';
    }
}