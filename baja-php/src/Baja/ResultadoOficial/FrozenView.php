<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Model\Map\EquipeTableMap;
use Baja\Model\Map\EventoTableMap;
use Baja\Model\Map\InputTableMap;
use Baja\Model\Map\PremiacaoTableMap;
use Baja\Model\Map\ProvaTableMap;
use Baja\Model\Map\ResultadoTableMap;
use Baja\Model\Map\TournamentTableMap;
use Baja\Premiacao\Resolver;
use LogicException;
use Propel\Runtime\Propel;

/**
 * The database as it was at one instant, however long the work takes, while
 * judges go on saving.
 *
 * Every ordinary read inside $work sees that instant: it is one transaction,
 * and MySQL shows a transaction the data of its first read. Three things it
 * does not cover, for whoever works inside:
 *
 *   - what was in memory before. Propel gives back the rows it already read,
 *     and Resolver the tables it already built: both are forgotten here, before
 *     and after, so nothing worked out inside stays either;
 *   - a read that locks (FOR UPDATE, FOR SHARE), which sees the present;
 *   - the race, which is in Redis and in a file. Read it once.
 */
final class FrozenView
{
    /**
     * @template T
     * @param callable(): T $work what it writes is stored, all of it or nothing
     * @return T
     */
    public static function of(callable $work): mixed
    {
        $con = Propel::getWriteConnection(EventoTableMap::DATABASE_NAME);
        if ($con->inTransaction()) {
            throw new LogicException('The instant would be that of the transaction already open.');
        }
        self::forget();
        try {
            // For the next transaction only.
            $con->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            return $con->transaction(static function () use ($con, $work): mixed {
                $con->query('SELECT evento_id FROM evento LIMIT 1')->fetchAll(); // the instant
                return $work();
            });
        } finally {
            self::forget();
        }
    }

    /** Also between two calculations of the same event, or the second would repeat the first. */
    public static function forget(): void
    {
        foreach ([EventoTableMap::class, EquipeTableMap::class, ProvaTableMap::class, InputTableMap::class, ResultadoTableMap::class, PremiacaoTableMap::class, TournamentTableMap::class] as $table) {
            $table::clearInstancePool();
        }
        Resolver::forget();
    }
}
