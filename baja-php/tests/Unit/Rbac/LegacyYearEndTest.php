<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac;

use Baja\Rbac\Legacy\LegacyGrantPlan;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The end a migrated grant gets when its event has no last day
 * (BAJAAPP-115).
 *
 * The legacy migration used to give such grants NO end, forever. Now they
 * end at 23:59:59 on 31 December of the event's year. This test checks
 * how that year is found, without a database.
 */
final class LegacyYearEndTest extends TestCase
{
    private const NOW = '2026-11-29 10:00:00';

    /** An event code starts with the year's two digits: 26BR is 2026, 23SE is 2023. */
    public function testTheYearComesFromTheEventCode(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $this->assertSame(2026, LegacyGrantPlan::eventYear('26BR', null, $now));
        $this->assertSame(2023, LegacyGrantPlan::eventYear('23SE', 2099, $now), 'the code wins over evento.ano');
    }

    /** A code that does not start with two digits falls back to evento.ano, then to the current year. */
    public function testOtherCodesUseTheYearColumnThenToday(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $this->assertSame(2024, LegacyGrantPlan::eventYear('XBR', 2024, $now));
        $this->assertSame(2026, LegacyGrantPlan::eventYear('XBR', null, $now));
        $this->assertSame(2026, LegacyGrantPlan::eventYear('XBR', 0, $now), 'an empty year column counts as none');
    }

    /** The end is the very last second of the year. */
    public function testTheEndIsTheLastSecondOfTheYear(): void
    {
        $this->assertSame('2026-12-31 23:59:59', LegacyGrantPlan::endOfYear(2026)->format('Y-m-d H:i:s'));
    }
}
