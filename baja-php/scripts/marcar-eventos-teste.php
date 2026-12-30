<?php
declare(strict_types=1);

/**
 * Marks events that were made before "Evento de teste" existed as test events
 * (BAJAAPP-160, docs/evento.md). To be run once: a new event is marked when it
 * is created, and the mark is never taken off.
 *
 * From baja-infra/, first to see what it would do, then to do it:
 *
 *   docker compose exec baja-app php scripts/marcar-eventos-teste.php 24ZZ 25TT
 *   docker compose exec baja-app php scripts/marcar-eventos-teste.php --apply 24ZZ 25TT
 *
 * All of them or none: with one code that cannot be marked, nothing is done.
 *
 * Exit code: 0 done, 1 one of them cannot be marked, 2 wrong use.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/config.php';

use Baja\Model\EventoQuery;
use Propel\Runtime\Propel;

$codes = array_values(array_unique(array_diff(array_slice($argv, 1), ['--apply'])));
$apply = in_array('--apply', $argv, true);
if ($codes === [] || preg_grep('/^-/', $codes) !== []) {
    fwrite(STDERR, "Usage: php scripts/marcar-eventos-teste.php [--apply] CODE...\n");
    exit(2);
}
echo $apply ? "Marking.\n" : "Trial: nothing is written. Use --apply to mark.\n";

$con = Propel::getWriteConnection('resultados');
$con->beginTransaction();
$refused = false;
foreach ($codes as $code) {
    $con->prepare('SELECT 1 FROM evento WHERE evento_id = ? FOR UPDATE')->execute([$code]);
    $event = EventoQuery::create()->findPk($code);
    $why = match (true) {
        $event === null || $event->getEventoId() !== $code => 'there is no such event',
        (bool) $event->getEmAndamento() => 'it is the default event of its site: choose another first',
        default => null,
    };
    if ($why !== null) {
        fwrite(STDERR, "$code  refused: $why\n");
        $refused = true;
        continue;
    }
    if ($event->isTeste()) {
        echo "$code  already a test event\n";
        continue;
    }
    // Baja\Model\Evento refuses to change it, on purpose.
    $con->prepare('UPDATE evento SET teste = 1 WHERE evento_id = ?')->execute([$code]);
    echo "$code  " . ($apply ? 'marked' : 'to mark') . ": {$event->getTitulo()}\n";
}
if ($refused || !$apply) {
    $con->rollBack();
} else {
    $con->commit();
}
if ($refused) {
    fwrite(STDERR, "Nothing was written.\n");
}
exit($refused ? 1 : 0);
