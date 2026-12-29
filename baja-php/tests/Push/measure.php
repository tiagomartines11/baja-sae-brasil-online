<?php
declare(strict_types=1);

/**
 * Measures the worker: how long a message to many devices takes, and how long
 * a car's call takes to leave meanwhile. For the tests' own stack only
 * (baja-infra/tests/app-stack), whose push service is made up. It writes
 * devices into the database and deletes them at the end.
 *
 *     php tests/Push/measure.php 5000
 *
 * docs/notificacoes.md has the results, and how CPU and memory were read.
 */

use Baja\Push\Audience;
use Baja\Push\Kind;
use Baja\Push\Notifications;
use Baja\Tests\Push\Support\PushWorld;
use Baja\Util\Env;
use Propel\Runtime\Propel;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../src/config.php';

$fake = (string) Env::get('PUSH_FAKE_SERVICE', '');
if (getenv('BAJA_TEST_DB') !== '1' || $fake === '' || !Env::isDevelopment()) {
    exit("Only in the tests' stack, with BAJA_TEST_DB=1.\n");
}
const EVENT = '98NB';
$count = (int) ($argv[1] ?? 1000);
$con = Propel::getWriteConnection('resultados');
$pair = PushWorld::settings()->pair();
$ask = static fn(string $path, ?array $body = null): mixed => json_decode((string) file_get_contents($fake . $path, false, stream_context_create(
    $body === null ? [] : ['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode($body)]]
)), true);
$add = static function (string $how, int $team) use ($con, $fake, $pair, $ask): string {
    static $private = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAM';
    static $public = null;
    $public ??= PushWorld::publicKeyOf($private);
    $id = bin2hex(random_bytes(8));
    $auth = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    if ($how === 'ok') {
        $ask('/devices', ['id' => $id, 'private' => $private, 'auth' => $auth]);
    }
    $con->prepare("INSERT INTO push_aparelho (programa_id, endereco_hash, endereco, p256dh, auth, servico, par, criado_em, visto_em) VALUES ('BAJA', ?, ?, ?, ?, 'teste', ?, 1, ?)")
        ->execute([hash('sha256', "$fake/send/$how/$id", true), "$fake/send/$how/$id", $public, $auth, $pair, Notifications::nowMs()]);
    $con->prepare('INSERT INTO push_segue (evento_id, equipe_id, aparelho_id) VALUES (?, ?, ?)')->execute([EVENT, $team, $con->lastInsertId()]);
    return $id;
};

$con->beginTransaction();
for ($i = 0; $i < $count; $i++) {
    $add('fast', 0);
}
$con->commit();
$team = $add('ok', 7);

$push = Notifications::forRequest();
$start = microtime(true);
$general = $push->send(Audience::event(EVENT), 'Medida', 'Uma mensagem de tamanho comum, como as da organização.', '/evento?evt=' . EVENT, Kind::GENERAL);
Notifications::tellWorker();

// A car is called every 300 ms while the long message goes out.
$calledAt = [];
$state = static fn(): array => $con->query("SELECT estado, entregues, falharam FROM push_mensagem WHERE id = $general")->fetchAll(PDO::FETCH_ASSOC)[0];
while ($state()['estado'] !== 'terminada' && microtime(true) - $start < 120) {
    if (count($calledAt) < 40) {
        $title = 'Chamada ' . count($calledAt);
        $calledAt[$title] = Notifications::nowMs();
        $push->send(Audience::teams(EVENT, [7]), $title, 'É a sua vez.', '/filas', Kind::QUEUE);
        Notifications::tellWorker();
    }
    usleep(300_000);
}
$seconds = microtime(true) - $start;
usleep(1_000_000);

$waits = [];
foreach ($ask("/messages/$team") as $message) {
    $waits[] = $message['at'] - $calledAt[$message['title']];
}
sort($waits);
printf("%d devices: %.1f s, %s\n", $count, $seconds, json_encode($state()));
printf("%d calls meanwhile, %d arrived: median %d ms, slowest %d ms\n", count($calledAt), count($waits), $waits[intdiv(count($waits), 2)] ?? -1, end($waits));
$con->exec("DELETE FROM push_aparelho WHERE id IN (SELECT aparelho_id FROM push_segue WHERE evento_id = '" . EVENT . "')");
$con->exec("DELETE FROM push_mensagem WHERE evento_id = '" . EVENT . "'");
