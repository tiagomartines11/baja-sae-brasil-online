<?php
/**
 * Loads the official results of the events that ended before the app saved
 * them, from the record of what v6.1 showed (docs/resultado-oficial.md, "The
 * old events"). First without --apply, to see what it would do. From
 * baja-infra/:
 *
 *     docker compose exec baja-app php scripts/resultado-oficial-carregar.php --record /tmp/registro
 *
 * The record is production data: it stays outside the repository. The work is
 * done by the classes under src/Baja/ResultadoOficial/Loading/.
 */

use Baja\ResultadoOficial\Loading\Command;
use Baja\ResultsSnapshot\Capture\ReadOnlyDatabase;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
require_once $projectRoot . '/src/config.php';

try {
    // Only the process of each event writes, and only with --apply.
    ReadOnlyDatabase::enforce();
} catch (Throwable $e) {
    fwrite(STDERR, 'No database: ' . $e->getMessage() . "\n");
    exit(Command::CANNOT_RUN);
}
$command = new Command($projectRoot, static function (string $text): void {
    fwrite(STDOUT, $text);
});
exit($command->run(array_slice($argv, 1)));
