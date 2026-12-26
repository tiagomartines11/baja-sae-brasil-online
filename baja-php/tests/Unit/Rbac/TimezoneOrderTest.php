<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac;

use Baja\Rbac\Grant\GrantRepository;
use PHPUnit\Framework\TestCase;

/**
 * The grants' dates and São Paulo's clock (BAJAAPP-116, found on staging).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * The database stores a grant's end as a plain date and time, like
 * "2026-12-31 23:59:59", with no time zone written next to it. It means
 * São Paulo's clock. PHP turns it into a moment in time, and for that it
 * must be told the zone. If PHP thinks the text is in UTC (London, roughly)
 * the moment comes out three hours earlier than meant: 23:59 in London is
 * 20:59 in São Paulo.
 *
 * WHAT USED TO BE WRONG
 *
 * The page set PHP's zone to São Paulo, but only AFTER the login code had
 * already read the user's grants (to decide whether to set the staff
 * cookie). Those grants were read as UTC. A head judge whose role ends on
 * 31/12 at 23:59 was told "you may only give roles here until 20:59:59",
 * and every role ended three hours early.
 */
final class TimezoneOrderTest extends TestCase
{
    private string $zoneBefore;

    protected function setUp(): void
    {
        $this->zoneBefore = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zoneBefore);
    }

    /**
     * SITUATION: PHP's zone is UTC (as it is before anything sets it) and
     * a stored end is read.
     * EXPECTED: it still means 23:59:59 in São Paulo.
     */
    public function testAStoredDateMeansSaoPauloWhateverPhpsZoneIs(): void
    {
        date_default_timezone_set('UTC');

        $end = GrantRepository::parse('2026-12-31 23:59:59');

        $this->assertSame('2026-12-31 23:59:59', $end->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 02:59:59', $end->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'the same moment, on London\'s clock');
    }

    /** Writing it back gives the same text, again whatever PHP's zone is. */
    public function testReadingAndWritingGiveBackTheSameText(): void
    {
        date_default_timezone_set('UTC');

        $this->assertSame('2026-12-31 23:59:59', GrantRepository::format(GrantRepository::parse('2026-12-31 23:59:59')));
    }

    /**
     * src/bootstrap.php, which every page runs first, sets São Paulo's
     * zone BEFORE it loads the login code (phpbb_login.php), so nothing on
     * the page ever runs on UTC. This reads the file and checks the order.
     */
    public function testThePageSetsTheZoneBeforeTheLogin(): void
    {
        $bootstrap = (string) file_get_contents(__DIR__ . '/../../../src/bootstrap.php');

        $zone = strpos($bootstrap, "date_default_timezone_set('America/Sao_Paulo')");
        $login = strpos($bootstrap, 'require_once(__DIR__ . "/phpbb_login.php")');
        $autoload = strpos($bootstrap, 'require_once(__DIR__ . "/../vendor/autoload.php")');

        $this->assertNotFalse($zone, 'bootstrap.php sets the zone');
        $this->assertNotFalse($login);
        $this->assertLessThan($login, $zone, 'the zone is set before the login code runs');
        $this->assertLessThan($autoload, $zone, 'before anything else is even loaded');
        $this->assertSame(1, substr_count($bootstrap, 'date_default_timezone_set('), 'set once, at the top');
    }
}
