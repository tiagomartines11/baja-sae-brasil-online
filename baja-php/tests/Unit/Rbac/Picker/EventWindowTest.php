<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac\Picker;

use Baja\Rbac\Picker\EventWindow;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Which events the role page's event list shows first, which one it picks
 * for you, and how it writes their dates (BAJAAPP-116).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * There are about ninety events in the database, most of them over long
 * ago. When someone gives a role, it is almost always for an event that is
 * coming up or happening now. So the list shows, by default:
 *
 *   - events still to come;
 *   - events in progress;
 *   - events that ended in the last 30 days;
 *   - events with no dates yet whose code says this year or next
 *     (26SU is 2026).
 *
 * Everything else appears after "mostrar eventos anteriores".
 *
 * Here "today" is always 1 December 2026, 10:00, so the answers never
 * depend on the day the tests run.
 */
final class EventWindowTest extends TestCase
{
    private static function window(): EventWindow
    {
        return new EventWindow(new DateTimeImmutable('2026-12-01 10:00:00'));
    }

    /** An event as the catalog keeps it; only the fields EventWindow reads. */
    private static function evento(string $id, ?string $inicio, ?string $fim, string $data = '', ?int $ano = null): array
    {
        return ['id' => $id, 'inicio' => $inicio, 'fim' => $fim, 'data' => $data, 'ano' => $ano];
    }

    // --- Shown by default ---------------------------------------------------------------

    /** An event that has not started yet is shown. */
    public function testAnEventStillToComeIsShown(): void
    {
        $this->assertTrue(self::window()->isShownByDefault(self::evento('27BR', '2027-03-20', '2027-03-24')));
    }

    /** An event happening today is shown (it started yesterday, ends tomorrow). */
    public function testAnEventInProgressIsShown(): void
    {
        $this->assertTrue(self::window()->isShownByDefault(self::evento('26NE', '2026-11-30', '2026-12-02')));
    }

    /**
     * The 30-day edge: an event whose last day was exactly 30 days ago
     * (1 November) is still shown; one that ended 31 days ago (31 October)
     * is not.
     */
    public function testAnEventThatEndedUpTo30DaysAgoIsShownAndNotOneDayMore(): void
    {
        $this->assertTrue(self::window()->isShownByDefault(self::evento('26SU', '2026-10-30', '2026-11-01')));
        $this->assertFalse(self::window()->isShownByDefault(self::evento('26SE', '2026-10-29', '2026-10-31')));
    }

    /** An event from last March is long over: hidden until "anteriores". */
    public function testAnOldEventIsHidden(): void
    {
        $this->assertFalse(self::window()->isShownByDefault(self::evento('26BR', '2026-03-25', '2026-03-29')));
    }

    /**
     * No dates at all: the code's year decides. 26.. (this year) and
     * 27.. (next year) are shown, 25.. is not.
     */
    public function testAnEventWithoutDatesIsShownWhenItsCodeIsThisYearOrNext(): void
    {
        $this->assertTrue(self::window()->isShownByDefault(self::evento('26ZZ', null, null)));
        $this->assertTrue(self::window()->isShownByDefault(self::evento('27BR', null, null)));
        $this->assertFalse(self::window()->isShownByDefault(self::evento('25BR', null, null)));
        $this->assertFalse(self::window()->isShownByDefault(self::evento('28BR', null, null)), 'two years ahead is not "next year"');
    }

    /** A code that does not start with two digits takes its year from evento.ano. */
    public function testACodeWithoutDigitsUsesTheYearColumn(): void
    {
        $this->assertTrue(self::window()->isShownByDefault(self::evento('TEST', null, null, '', 2026)));
        $this->assertFalse(self::window()->isShownByDefault(self::evento('TEST', null, null, '', 2020)));
        $this->assertFalse(self::window()->isShownByDefault(self::evento('TEST', null, null)), 'no year at all: hidden');
    }

    /** Only one of the two dates set: it stands for both. */
    public function testOneDateStandsForBoth(): void
    {
        $this->assertTrue(self::window()->isShownByDefault(self::evento('26XX', null, '2026-12-20')));
        $this->assertFalse(self::window()->isShownByDefault(self::evento('26XX', '2026-01-10', null)));
    }

    // --- Picked for you ----------------------------------------------------------------------

    /** With nothing in progress, the next event to start is picked, not a later one. */
    public function testTheNearestUpcomingEventIsPicked(): void
    {
        $choice = self::window()->defaultChoice([
            self::evento('27BR', '2027-03-20', '2027-03-24'),
            self::evento('26SE', '2026-12-10', '2026-12-12'),
            self::evento('26SU', '2026-11-20', '2026-11-22'), // already over
        ]);

        $this->assertSame('26SE', $choice);
    }

    /** An event in progress beats one still to come. */
    public function testAnEventInProgressIsPickedFirst(): void
    {
        $choice = self::window()->defaultChoice([
            self::evento('26SE', '2026-12-02', '2026-12-04'),
            self::evento('26NE', '2026-11-30', '2026-12-02'),
        ]);

        $this->assertSame('26NE', $choice);
    }

    /** Only past events, or events with no dates: nothing is picked; the person chooses. */
    public function testNothingIsPickedWhenNothingIsInProgressOrToCome(): void
    {
        $this->assertNull(self::window()->defaultChoice([
            self::evento('26SU', '2026-11-20', '2026-11-22'),
            self::evento('27BR', null, null),
        ]));
    }

    // --- Order and dates ---------------------------------------------------------------------

    /**
     * Newest first. An event with no dates counts as 1 January of its
     * code's year, so 27BR (no dates) comes before December 2026.
     */
    public function testEventsAreListedNewestFirst(): void
    {
        $ordered = EventWindow::newestFirst([
            self::evento('26BR', '2026-03-25', '2026-03-29'),
            self::evento('27BR', null, null),
            self::evento('26SE', '2026-12-10', '2026-12-12'),
            self::evento('26SU', '2026-11-20', '2026-11-22'),
        ]);

        $this->assertSame(['27BR', '26SE', '26SU', '26BR'], array_column($ordered, 'id'));
    }

    /** How the dates are written, from the shortest to the longest case. */
    public function testDatesAreWrittenShort(): void
    {
        $this->assertSame('20–22/11/2026', EventWindow::datesLabel(self::evento('26SU', '2026-11-20', '2026-11-22')));
        $this->assertSame('30/11–02/12/2026', EventWindow::datesLabel(self::evento('26NE', '2026-11-30', '2026-12-02')));
        $this->assertSame('30/12/2026–02/01/2027', EventWindow::datesLabel(self::evento('26XX', '2026-12-30', '2027-01-02')));
        $this->assertSame('20/11/2026', EventWindow::datesLabel(self::evento('26XX', '2026-11-20', '2026-11-20')));
    }

    /** No dates: the event's free text ("a definir"), or nothing. */
    public function testWithoutDatesTheFreeTextIsUsed(): void
    {
        $this->assertSame('a definir', EventWindow::datesLabel(self::evento('27BR', null, null, 'a definir')));
        $this->assertSame('', EventWindow::datesLabel(self::evento('27BR', null, null)));
    }
}
