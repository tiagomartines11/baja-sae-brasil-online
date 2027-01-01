<?php
declare(strict_types=1);

/**
 * A push service for the tests.
 *
 * FOR SOMEONE NEW TO THIS
 *
 * A web page cannot be reached from outside, so each browser maker keeps a
 * "push service": our server gives it a message for one device, and it hands
 * the message to that device's browser. The maker must not be able to read
 * the message, so our server encrypts it with a key that only the browser can
 * undo. It also signs each request with its own key (VAPID), so that nobody
 * else can send to our visitors.
 *
 * This program does what the real services and the browser do, together: it
 * checks the signature, undoes the encryption, and keeps the message, for the
 * test to look at. It is written from the standards (RFC 8291, 8188, 8292),
 * and shares no code with what it tests. What a browser would throw away is
 * refused here too (BrowserDecryption.php), and the test sees no message.
 *
 *     PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8099 fake-push-service.php
 *
 *   POST /devices                 a test makes a device: {"id", "private", "auth"}
 *   POST /send/<how>/<id>         a message, as our worker sends it
 *   GET  /messages/<id>           what a device got: [{title, text, link, ...}]
 *   GET  /count                   how many messages arrived, for all
 *   POST /reset                   forgets everything
 *
 * <how> is the way the service behaves with that device:
 *
 *   ok        takes the message
 *   fast      takes it and only counts it, for the tests with thousands
 *   slow      takes 20 s to answer
 *   down      500, always
 *   flaky     500 the first time, then ok
 *   busy      429, "try again in 2 s", the first time, then ok
 *   gone      410: the person turned notifications off
 *   unknown   404
 *   forbidden 403
 *   bad       400
 *   redirect  sends the caller to another address
 */

use Baja\Tests\Push\Support\BrowserDecryption;

// Without Composer: this program runs alone.
require_once __DIR__ . '/BrowserDecryption.php';

$dir = sys_get_temp_dir() . '/push-teste-' . $_SERVER['SERVER_PORT'];
@mkdir($dir);

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$answer = static function (int $status, mixed $body = null): never {
    http_response_code($status);
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');  // the browser tests ask from the app's page
    exit($body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE));
};
$bytes = static fn(string $base64url): string => (string) base64_decode(strtr($base64url, '-_', '+/'));

if ($path === '/reset') {
    array_map(unlink(...), glob("$dir/*") ?: []);
    $answer(204);
}
if ($path === '/devices') {
    $device = json_decode((string) file_get_contents('php://input'), true);
    file_put_contents("$dir/{$device['id']}.device", json_encode($device));
    $answer(201);
}
if ($path === '/count') {
    clearstatcache();
    $answer(200, (int) @filesize("$dir/count"));
}
if (preg_match('~^/messages/([\w-]+)$~D', $path, $m) === 1) {
    $lines = @file("$dir/$m[1].messages", FILE_IGNORE_NEW_LINES) ?: [];
    $answer(200, array_map(static fn(string $line): mixed => json_decode($line, true), $lines));
}
if (preg_match('~^/send/([a-z]+)/([\w-]+)$~D', $path, $m) !== 1 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $answer(404);
}
[, $how, $id] = $m;

// Every request is counted, also the refused ones: one byte each.
file_put_contents("$dir/count", '.', FILE_APPEND | LOCK_EX);
if ($how === 'fast') {
    $answer(201);
}
file_put_contents("$dir/$id.tries", '.', FILE_APPEND | LOCK_EX);
clearstatcache();
$isFirst = filesize("$dir/$id.tries") === 1;
match (true) {
    $how === 'slow' => sleep(20),
    $how === 'down', $how === 'flaky' && $isFirst => $answer(500),
    $how === 'busy' && $isFirst => (static function () use ($answer): never {
        header('Retry-After: 2');
        $answer(429);
    })(),
    $how === 'gone' => $answer(410),
    $how === 'unknown' => $answer(404),
    $how === 'forbidden' => $answer(403, ['reason' => "refused http://127.0.0.1/send/forbidden/$id"]),
    $how === 'bad' => $answer(400),
    $how === 'redirect' => (static function () use ($answer, $id): never {
        header("Location: /send/ok/$id");
        $answer(307);
    })(),
    default => null,
};

try {
    // ---- Who sends? "Authorization: vapid t=<signed text>, k=<public key>" ----
    if (preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), ?k=([\w-]+)$/', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $a) !== 1) {
        throw new RuntimeException('no VAPID signature');
    }
    [, $head, $claims, $signature, $key] = $a;
    // OpenSSL wants the two halves of the signature as numbers in DER.
    $integer = static function (string $half): string {
        $half = ltrim($half, "\0");
        $half = ord($half[0]) > 127 ? "\0$half" : $half;
        return "\x02" . chr(strlen($half)) . $half;
    };
    $raw = $bytes($signature);
    $der = $integer(substr($raw, 0, 32)) . $integer(substr($raw, 32));
    if (openssl_verify("$head.$claims", "\x30" . chr(strlen($der)) . $der, BrowserDecryption::publicKey($bytes($key)), OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('the VAPID signature is wrong');
    }
    $claims = json_decode($bytes($claims), true);
    if ($claims['aud'] !== 'http://' . strtok($_SERVER['HTTP_HOST'], ':') || $claims['exp'] < time() || $claims['exp'] > time() + 86_400) {
        throw new RuntimeException('the VAPID signature is for another service, or its time is over');
    }

    // ---- What does it say? ----
    $device = json_decode((string) @file_get_contents("$dir/$id.device"), true) ?? throw new RuntimeException('no such device');
    if (($_SERVER['HTTP_CONTENT_ENCODING'] ?? '') !== 'aes128gcm') {
        throw new RuntimeException('not encrypted as it should');
    }
    $text = BrowserDecryption::open((string) file_get_contents('php://input'), $bytes($device['private']), $bytes($device['auth']));
    $message = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    file_put_contents("$dir/$id.messages", json_encode(['refused' => $error->getMessage()]) . "\n", FILE_APPEND | LOCK_EX);
    $answer(400, ['broken' => $error->getMessage()]);
}
$line = $message + [
    'key' => $key,
    'contact' => $claims['sub'],
    'ttl' => (int) ($_SERVER['HTTP_TTL'] ?? -1),
    'urgency' => $_SERVER['HTTP_URGENCY'] ?? '',
    'at' => (int) floor(microtime(true) * 1000),
];
file_put_contents("$dir/$id.messages", json_encode($line, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
$answer(201);
