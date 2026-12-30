<?php
/**
 * Finishes the recalculations of points that were interrupted
 * (BAJAAPP-136, docs/notas.md): the server restarted, or PHP was killed,
 * after a judge's score was stored and before the points were worked out.
 *
 * From the server's crontab, once a minute:
 *
 *   docker compose ... exec -T baja-app php scripts/notas-recalculo.php
 *
 * It looks for provas whose mark "points outdated" (table recalculo) is
 * older than 10 seconds and has nobody working on it. Almost always there is
 * none, and it prints nothing. It never waits: a prova somebody is working
 * on is left to them, so two runs at the same time do no harm.
 *
 * What it finds is printed, one line per prova, and written to the log that
 * juiz/prova_log.php shows. Exit status 1 when a prova could not be worked
 * out; its mark stays, and the next run tries again.
 *
 * An event that has ended is left alone: nothing in it changes any more
 * (docs/evento.md, "Depois do fim"). If somebody opens it again and it still
 * has a mark, the next run works that prova out.
 *
 * It also deletes the app's saves of more than 30 days ago from nota_envio
 * (Baja\Notas\SentSaves), without printing anything.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/config.php';

use Baja\Notas\Recalculations;
use Baja\Notas\SentSaves;

const BY = 'verificação';
const LEFT_TO_OTHERS = 3;

date_default_timezone_set('America/Sao_Paulo');
// The class writes the same to PHP's error log for the web requests; here
// that is the terminal, and each line would appear twice.
ini_set('error_log', '/dev/null');

// One prova, in a process of its own (started below).
if ($argc === 3) {
    exit(Recalculations::finish($argv[1], $argv[2], BY) ? 0 : LEFT_TO_OTHERS);
}

$failed = false;
foreach (Recalculations::interrupted() as [$event, $prova]) {
    // A formula can kill PHP itself (docs/results-config-check.md). In a
    // process of its own it takes no other prova down with it.
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0', __FILE__, $event, $prova],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes
    );
    $printed = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    $status = proc_close($process);

    $now = date('Y-m-d H:i:s');
    if ($status === LEFT_TO_OTHERS) {
        continue;
    }
    // Pending even so: it failed. If not, what failed is a prova this one
    // feeds: that one has a mark of its own, and the next run finds it.
    if ($status !== 0 && in_array([$event, $prova], Recalculations::interrupted($event), true)) {
        $failed = true;
        $why = strtok($printed, "\n") ?: "o PHP terminou com o código $status";
        Recalculations::couldNotFinish($event, $prova, BY, $why);
        echo "$now $event/$prova: ERRO, os pontos continuam desatualizados: $why\n";
        continue;
    }
    echo "$now $event/$prova: um recálculo não tinha terminado; foi feito agora\n";
}
SentSaves::forgetOld();
exit($failed ? 1 : 0);
