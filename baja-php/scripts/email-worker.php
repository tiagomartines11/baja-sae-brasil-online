<?php
declare(strict_types=1);

/**
 * Sends the volunteer e-mails within seconds (docs/voluntarios.md,
 * BAJAAPP-158). It is the main program of the email-worker container, and
 * does not end by itself. Made the same way as push-worker.php.
 *
 * It starts one process, which does the work (Baja\Voluntario\Email\Expedidor),
 * and starts it again when it ends. That one ends every 15 minutes on
 * purpose, so that new code never needs a restart by hand; and when the
 * database goes away, to come back with a new connection.
 *
 * To stop it, send SIGTERM ("docker compose stop email-worker"): it finishes
 * the message that is on its way. If it is killed instead, that message
 * becomes "incerto": see Baja\Voluntario\Email\Despacho.
 *
 *     php scripts/email-worker.php             goes on forever
 *     php scripts/email-worker.php enviar      only the process that sends, for 15 minutes
 */

use Baja\Util\Env;
use Baja\Voluntario\Email\AjustesServico;
use Baja\Voluntario\Email\CarteiroSmtp;
use Baja\Voluntario\Email\Expedidor;
use Baja\Voluntario\Email\Permitidos;
use Baja\Voluntario\Email\SinalDeVida;
use Baja\Voluntario\Servicos;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

const PROCESS_SECONDS = 15 * 60;

date_default_timezone_set('America/Sao_Paulo');

$log = static function (string $line): void {
    fwrite(STDERR, date('Y-m-d H:i:s') . " email-worker: $line\n");
};

if (($argv[1] ?? null) === null) {
    // ---- The parent ----
    $child = 0;
    $stops = false;
    pcntl_async_signals(true);
    $stop = static function () use (&$child, &$stops): void {
        $stops = true;
        if ($child > 0) {
            posix_kill($child, SIGTERM);
        }
    };
    // false: the signal must interrupt pcntl_wait() below, or it would wait on.
    pcntl_signal(SIGTERM, $stop, false);
    pcntl_signal(SIGINT, $stop, false);

    $log('started');
    $log('who may receive: ' . Permitidos::descricao());
    while (!$stops) {
        $child = pcntl_fork();
        if ($child === -1) {
            $log('could not start the process that sends');
            exit(1);
        }
        if ($child === 0) {
            // Loads the code from the disk again, as it is now.
            pcntl_exec(PHP_BINARY, [__FILE__, 'enviar']);
            exit(1);
        }
        if ($stops) {
            posix_kill($child, SIGTERM); // The signal came between the two lines above.
        }
        while (pcntl_waitpid($child, $status) !== $child) {
            // A signal came: wait on, until the process has finished its message.
        }
        $child = 0;
        if (!$stops && (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0)) {
            $log('ended with an error; starting it again in 5 s');
            sleep(5); // MySQL may be starting: do not insist without pause.
        }
    }
    $log('stopped');
    exit(0);
}

// ---- The process that sends ----
if ($argv[1] !== 'enviar') {
    $log('there is no such process');
    exit(2);
}
require __DIR__ . '/../src/config.php';

try {
    $services = Servicos::daAplicacao();
    $worker = new Expedidor(
        $services->despacho,
        $services->estadoEmails,
        $services->fila,
        new CarteiroSmtp(),
        AjustesServico::doAmbiente(),
        new SinalDeVida((string) Env::get('KUMA_PUSH_URL_EMAIL', ''), $log),
        $log,
        tempo: static fn(): float => hrtime(true) / 1e9,
        dormir: static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000)); // A signal wakes it up.
        },
    );
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, $worker->parar(...));
    pcntl_signal(SIGINT, $worker->parar(...));
    $worker->rodar(PROCESS_SECONDS);
} catch (Throwable $e) {
    // Only what kind of error it was: its text may quote what was being sent.
    $log($e instanceof Baja\Pessoa\Recusado ? $e->getMessage() : $e::class . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    exit(1);
}
