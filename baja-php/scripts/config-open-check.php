<?php
/**
 * Checks that every config of every event opens in the app's editor
 * (/configurar) and could be saved again without a difference, and lists the
 * errors that are in stored configs already.
 *
 *     php scripts/config-open-check.php
 *
 * Exit code 0 when every config is fine, 1 when one is not.
 *
 * It only reads: every connection is switched to read-only, as the results
 * snapshots do. Explained in docs/configuracao.md.
 */

use Baja\Configuracao\OpenCheck;
use Baja\ResultsSnapshot\Capture\ReadOnlyDatabase;

$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
date_default_timezone_set('America/Sao_Paulo');
require_once $projectRoot . '/src/config.php';
ReadOnlyDatabase::enforce();

exit(OpenCheck::run(static function (string $text): void {
    fwrite(STDOUT, $text);
}));
