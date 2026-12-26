<?php
declare(strict_types=1);

namespace Baja\Tests\Support;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Event 97FO (formula-event.sql next to this file): a made-up Fórmula SAE
 * event, for the tests that check that another program's event changes
 * nothing for Baja, and works on its own (BAJAAPP-96).
 */
final class FormulaEvent
{
    public const EVENT = '97FO';

    public static function load(PDO|ConnectionInterface $con): void
    {
        self::remove($con);
        // One statement at a time, so that an error in any of them stops here.
        foreach (preg_split('/;\s*$/m', (string) file_get_contents(__DIR__ . '/formula-event.sql')) as $statement) {
            if (trim(preg_replace('/^--.*$/m', '', $statement)) !== '') {
                $con->exec($statement);
            }
        }
    }

    public static function remove(PDO|ConnectionInterface $con): void
    {
        // Every other row hangs off the event, ON DELETE CASCADE.
        $con->exec("DELETE FROM evento WHERE evento_id = '" . self::EVENT . "'");
    }
}
