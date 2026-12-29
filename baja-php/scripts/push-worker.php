<?php
declare(strict_types=1);

/**
 * Sends the phone notifications (docs/notificacoes.md). It is the main
 * program of the push-worker container, and does not end by itself.
 *
 * It starts two processes, "fila" and "geral" (Baja\Push\Worker explains
 * why), and starts each again when it ends. They end every 15 minutes on
 * purpose, so that new code and a new day never need a restart by hand.
 *
 * To stop it, send SIGTERM ("docker compose stop push-worker"): each finishes
 * what it has on its way, a few seconds at most. If it is killed instead,
 * nothing is lost: see Baja\Push\Outbox.
 *
 *     php scripts/push-worker.php            both processes
 *     php scripts/push-worker.php fila       only that one, for 15 minutes
 */

use Baja\Push\Heartbeat;
use Baja\Push\Kind;
use Baja\Push\Notifications;
use Baja\Push\Settings;
use Baja\Push\Wake;
use Baja\Push\Worker;
use Baja\Util\Env;
use Propel\Runtime\Propel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

const PROCESS_MINUTES = 15;

date_default_timezone_set('America/Sao_Paulo');

$name = $argv[1] ?? null;
$log = static function (string $line) use ($name): void {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' push-worker' . ($name === null ? '' : " $name") . ": $line\n");
};

if ($name === null) {
    // ---- The parent ----
    $children = [];
    $stops = false;
    pcntl_async_signals(true);
    $stop = static function () use (&$children, &$stops): void {
        $stops = true;
        foreach (array_keys($children) as $pid) {
            posix_kill($pid, SIGTERM);
        }
        // One that sleeps in Redis only sees the signal when it wakes up.
        (new Wake())->tap([Kind::QUEUE, Kind::GENERAL]);
    };
    // false: the signal must interrupt pcntl_wait() below, or it would wait on.
    pcntl_signal(SIGTERM, $stop, false);
    pcntl_signal(SIGINT, $stop, false);

    $start = static function (string $name) use (&$children, $log): void {
        $pid = pcntl_fork();
        if ($pid === -1) {
            $log("could not start \"$name\"");
            exit(1);
        }
        if ($pid === 0) {
            // Loads the code from the disk again, as it is now.
            pcntl_exec(PHP_BINARY, [__FILE__, $name]);
            exit(1);
        }
        $children[$pid] = $name;
    };
    $log('started');
    $start(Worker::QUEUES);
    $start(Worker::GENERAL);
    while ($children !== []) {
        $pid = pcntl_wait($status);
        if ($pid <= 0) {
            continue;  // a signal came
        }
        $ended = $children[$pid] ?? null;
        unset($children[$pid]);
        if ($ended === null || $stops) {
            continue;
        }
        if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
            $log("\"$ended\" ended with an error; starting it again in 5 s");
            sleep(5);  // MySQL may be starting: do not insist without pause
        }
        if (!$stops) {
            $start($ended);
        }
    }
    $log('stopped');
    exit(0);
}

// ---- One of the two processes ----
require __DIR__ . '/../src/config.php';

if (!in_array($name, [Worker::QUEUES, Worker::GENERAL], true)) {
    $log('there is no such process');
    exit(2);
}
if ($name === Worker::GENERAL) {
    // Both share a quarter of a core. When both have work, the kernel lets
    // "fila" go first.
    proc_nice(19);
}
try {
    $con = Propel::getWriteConnection('resultados');
} catch (\Propel\Runtime\Connection\Exception\ConnectionException) {
    $log('MySQL does not answer');
    exit(1);
}
// Each query sees what is there now, and locks only the rows it takes.
$con->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$settings = Settings::fromEnv();
foreach ($settings->problems() as $problem) {
    $log($problem);
}
$worker = new Worker(
    $name, $con, $settings, new Wake(), $log,
    $name === Worker::GENERAL ? new Heartbeat((string) Env::get('KUMA_PUSH_URL_PUSH', ''), $log) : null,
);
pcntl_async_signals(true);
pcntl_signal(SIGTERM, $worker->stop(...));
pcntl_signal(SIGINT, $worker->stop(...));
$worker->run(Notifications::nowMs() + PROCESS_MINUTES * 60_000);
