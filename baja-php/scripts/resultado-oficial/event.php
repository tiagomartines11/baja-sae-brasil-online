<?php
/**
 * Child process of the official results' commands: works on ONE event.
 *
 *     php event.php <file with an EventWork, serialized>
 *
 * Started by Baja\ResultadoOficial\EachEvent, which says why. The answer goes
 * to SNAPSHOT_RESULT_FILE (the name comes from
 * ResultsSnapshot\Capture\ChildProcess), however the process ends:
 *
 *     {"work": <the same object, as far as it got, serialized and base64-encoded>, "fatal": ...}
 */

use Baja\ResultadoOficial\EventWork;
use Baja\ResultsSnapshot\Capture\ErrorRecorder;
use Baja\ResultsSnapshot\Capture\ReadOnlyDatabase;

$resultFile = (string) getenv('SNAPSHOT_RESULT_FILE');
if (PHP_SAPI !== 'cli' || $resultFile === '') {
    http_response_code(404);
    exit(2);
}
require_once __DIR__ . '/../../vendor/autoload.php';

$work = unserialize((string) file_get_contents($argv[1]));
if (!$work instanceof EventWork) {
    exit(2);
}
register_shutdown_function(static function () use ($resultFile, $work): void {
    file_put_contents($resultFile, json_encode([
        'work' => base64_encode(serialize($work)),
        'fatal' => ErrorRecorder::fatal(),
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
});

require __DIR__ . '/../../src/bootstrap.php';
if (!$work->writes()) {
    ReadOnlyDatabase::enforce();
}
$work->run();
