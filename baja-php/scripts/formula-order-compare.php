<?php
/**
 * Lists the formulas whose value changes with the order of BAJAAPP-128:
 * inside "vars", "min_max" and "pontos", a formula is now calculated after
 * those it uses, instead of in stored or alphabetical order.
 *
 *     php scripts/formula-order-compare.php
 *     php scripts/formula-order-compare.php --events 25BR,26BR
 *
 * Exit code 0 when no value changes, 1 when some do, 2 when it could not run.
 *
 * The database comes from the same environment variables the app uses
 * (PHPBB_DB_HOST, PHPBB_DB_USER, PHPBB_DB_PASS; see src/config.php). It only
 * reads: every connection is switched to read-only, as the results snapshots
 * do. Explained in docs/formula-engine.md; the work is done by the classes
 * under src/Baja/FormulaOrderCompare/.
 */

use Baja\FormulaOrderCompare\Command;
use Baja\ResultsCheck\LiveSource;
use Baja\ResultsSnapshot\Capture\ReadOnlyDatabase;

$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
date_default_timezone_set('America/Sao_Paulo');

$command = new Command(
    // Connecting is left until the options have been read, so mistakes in
    // them need no database.
    sourceFactory: static function () use ($projectRoot): LiveSource {
        require_once $projectRoot . '/src/config.php';
        ReadOnlyDatabase::enforce();
        return new LiveSource();
    },
    out: static function (string $text): void {
        fwrite(STDOUT, $text);
    },
);

exit($command->run(array_slice($argv, 1)));
