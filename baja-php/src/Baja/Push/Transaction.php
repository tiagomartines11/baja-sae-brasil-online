<?php
declare(strict_types=1);

namespace Baja\Push;

use Baja\Fila\QueueChange;
use Propel\Runtime\Connection\ConnectionInterface;
use Throwable;

/** A piece of work on the push tables, done whole or not at all. */
final class Transaction
{
    private const ATTEMPTS = 5;

    /**
     * Two processes may want the same rows in another order; MySQL then stops
     * one of them, whose work is simply done again.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function run(ConnectionInterface $con, callable $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $con->beginTransaction();
            try {
                $result = $work();
                $con->commit();
                return $result;
            } catch (Throwable $error) {
                $con->rollBack();
                if ($attempt === self::ATTEMPTS || !QueueChange::isPassing($error)) {
                    throw $error;
                }
                usleep(random_int(5_000, 40_000));
            }
        }
    }
}
