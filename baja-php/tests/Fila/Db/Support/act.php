<?php
/**
 * One person pressing one button, in a PHP process and with a database
 * connection of its own, as php-fpm would run it. TogetherTest starts many
 * and gives all of them the same instant to press at.
 *
 * Argument: a JSON object {action, args}. Once connected it prints "ready" and
 * waits; the line it then reads is the instant, in seconds since 1970.
 * Output after that: {"done": <result>} or {"refused": "<reason>"}.
 */
declare(strict_types=1);

use Baja\Auth\UserAccounts;
use Baja\Fila\Actor;
use Baja\Fila\Fila;
use Baja\Fila\QueueService;
use Baja\Fila\Refused;
use Baja\Fila\Status;
use Baja\Tests\Support\FakeForum;
use Baja\Tests\Support\WritableTestDatabase;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
require_once $root . '/tests/Support/WritableTestDatabase.php';
date_default_timezone_set('America/Sao_Paulo');

$press = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
    fwrite(STDERR, $why);
    exit(1);
}
$con = WritableTestDatabase::propel();
UserAccounts::useForum(new FakeForum(['zzrbac_newcomer' => 700001]));
// Connected and warm before the instant comes, so that all really collide.
$con->query('SELECT 1')->fetchAll();
$queues = new QueueService($con);
$a = $press['args'];
$who = new Actor(null, (string) ($a['who'] ?? 'someone'));

echo "ready\n";
$instant = (float) fgets(STDIN);
if (microtime(true) > $instant) {
    fwrite(STDERR, 'told too late to press together with the others');
    exit(1);
}
time_sleep_until($instant);

try {
    $done = match ($press['action']) {
        'take' => $queues->take('96BR', 1, $a['car'], [], $who),
        'swap' => $queues->swap('96BR', 1, $a['car'], $a['number'], $a['seen'], $who),
        'giveUp' => $queues->giveUp('96BR', 1, $a['car'], $a['number'], $a['seen'], $who),
        'next' => $queues->setStatus('96BR', 1, $a['number'], Status::AT_DOOR, $a['seen'], true, $who),
        'access' => Fila::addPermissaoFila('96BR', $a['queue'], $a['car'], $a['username']),
    };
    echo json_encode(['done' => $done]);
} catch (Refused $refused) {
    echo json_encode(['refused' => $refused->reason]);
}
