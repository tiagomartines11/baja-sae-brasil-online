<?php
/**
 * Deletes a car in a PHP process and with a database connection of its own,
 * for CarsTest::testDeletingWhileAJudgeSaves(). Arguments: event and number.
 * Prints "ready", and then "deleted" or why it was refused.
 */
declare(strict_types=1);

use Baja\Equipes\Cars;
use Baja\Equipes\Refused;
use Baja\Tests\Support\WritableTestDatabase;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
    fwrite(STDERR, $why);
    exit(1);
}
WritableTestDatabase::propel()->query('SELECT 1')->fetchAll();
echo "ready\n";
try {
    Cars::delete($argv[1], (int) $argv[2], null, 'ana');
    echo 'deleted';
} catch (Refused $refused) {
    echo $refused->reason;
}
