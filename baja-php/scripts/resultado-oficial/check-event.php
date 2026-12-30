<?php
/**
 * Child process of scripts/resultado-oficial.php: checks ONE event.
 *
 *     php check-event.php <evento_id>
 *
 * A process for each, because a formula can end it (a fatal error inside
 * eval()), and because the formulas count on what bootstrap.php sets up for
 * one event. The answer goes to SNAPSHOT_RESULT_FILE (the name comes from
 * ResultsSnapshot\Capture\ChildProcess), however the process ends:
 *
 *     {"check": <the EventCheck so far, serialized and base64-encoded>, "fatal": ...}
 */

use Baja\ResultadoOficial\EventCheck;
use Baja\ResultsSnapshot\Capture\ErrorRecorder;
use Baja\ResultsSnapshot\Capture\ReadOnlyDatabase;

$resultFile = (string) getenv('SNAPSHOT_RESULT_FILE');
if (PHP_SAPI !== 'cli' || $resultFile === '') {
    http_response_code(404);
    exit(2);
}
require_once __DIR__ . '/../../vendor/autoload.php';

$check = new EventCheck((string) ($argv[1] ?? ''));
register_shutdown_function(static function () use ($resultFile, $check): void {
    file_put_contents($resultFile, json_encode([
        'check' => base64_encode(serialize($check)),
        'fatal' => ErrorRecorder::fatal(),
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
});

require __DIR__ . '/../../src/bootstrap.php';
ReadOnlyDatabase::enforce();
$check->run();
