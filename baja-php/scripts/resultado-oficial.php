<?php
/**
 * The official results of ended events (docs/resultado-oficial.md): are they
 * still what the app calculates, and as they were saved? From baja-infra/:
 *
 *     docker compose exec baja-app php scripts/resultado-oficial.php --check
 *
 * It only reads, and the database refuses its writes. The work is done by the
 * classes under src/Baja/ResultadoOficial/.
 */

use Baja\ResultadoOficial\Command;
use Baja\ResultsSnapshot\Capture\ReadOnlyDatabase;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
require_once $projectRoot . '/src/config.php';

try {
    ReadOnlyDatabase::enforce();
} catch (Throwable $e) {
    fwrite(STDERR, 'No database: ' . $e->getMessage() . "\n");
    exit(Command::CANNOT_RUN);
}
$command = new Command($projectRoot, static function (string $text): void {
    fwrite(STDOUT, $text);
});
exit($command->run(array_slice($argv, 1)));
