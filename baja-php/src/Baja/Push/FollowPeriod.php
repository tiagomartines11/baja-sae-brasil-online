<?php
declare(strict_types=1);

namespace Baja\Push;

/**
 * Until when an event can be followed: 30 days after its last day. An event
 * without that date counts as ending with its year.
 */
final class FollowPeriod
{
    public const DAYS_AFTER = 30;

    /** For a query over evento `e`: whether it is over. Takes "today" as its one value. */
    public const IS_OVER = 'COALESCE(e.data_fim, STR_TO_DATE(CONCAT(e.ano, \'-12-31\'), \'%Y-%m-%d\')) < ? - INTERVAL 30 DAY';

    public static function today(int $nowMs): string
    {
        return date('Y-m-d', intdiv($nowMs, 1000));
    }
}
