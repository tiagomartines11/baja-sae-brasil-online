<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Fila;

use Baja\Fila\Schedule;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * When a queue is open. The event's manager chooses one of four ways, and
 * the answer only depends on that and on the time asked about: nothing has
 * to run at the opening time.
 */
final class ScheduleTest extends TestCase
{
    /** @return array<string, array{0: int, 1: ?string, 2: ?string, 3: string, 4: bool}> */
    public static function moments(): array
    {
        return [
            // mode, opens, closes, now, open?
            'closed' => [Schedule::CLOSED, null, null, '12:00:00', false],
            'closed, with times left from before' => [Schedule::CLOSED, '08:00', '18:00', '12:00:00', false],
            'open' => [Schedule::OPEN, null, null, '12:00:00', true],
            'open, with a closing time left from before' => [Schedule::OPEN, null, '08:00', '12:00:00', true],
            'a second before it opens' => [Schedule::OPENS_LATER, '08:00', null, '07:59:59', false],
            'the second it opens' => [Schedule::OPENS_LATER, '08:00', null, '08:00:00', true],
            'opened, and never closes' => [Schedule::OPENS_LATER, '08:00', null, '23:00:00', true],
            'opened, before it closes' => [Schedule::OPENS_LATER, '08:00', '18:00', '17:59:59', true],
            'the second it closes' => [Schedule::OPENS_LATER, '08:00', '18:00', '18:00:00', false],
            'open until later' => [Schedule::CLOSES_LATER, null, '18:00', '17:59:59', true],
            'open until now' => [Schedule::CLOSES_LATER, null, '18:00', '18:00:00', false],
            'should open, but nobody said when' => [Schedule::OPENS_LATER, null, null, '12:00:00', false],
            'should close, but nobody said when' => [Schedule::CLOSES_LATER, null, null, '12:00:00', false],
        ];
    }

    #[DataProvider('moments')]
    public function testWhetherItIsOpen(int $mode, ?string $opens, ?string $closes, string $now, bool $open): void
    {
        $at = static fn(?string $time): ?DateTimeImmutable => $time === null ? null : new DateTimeImmutable("2027-03-31 $time");
        $this->assertSame($open, (new Schedule($mode, $at($opens), $at($closes)))->isOpenAt($at($now)));
    }

    /** The screens announce only what is still going to happen. */
    public function testWhatIsAnnounced(): void
    {
        $at = static fn(string $time): DateTimeImmutable => new DateTimeImmutable("2027-03-31 $time");
        $day = new Schedule(Schedule::OPENS_LATER, $at('08:00'), $at('18:00'));
        $this->assertEquals([$at('08:00'), $at('18:00')], [$day->willOpenAt($at('07:00')), $day->willCloseAt($at('07:00'))]);
        $this->assertEquals([null, $at('18:00')], [$day->willOpenAt($at('12:00')), $day->willCloseAt($at('12:00'))]);
        $this->assertEquals([null, null], [$day->willOpenAt($at('19:00')), $day->willCloseAt($at('19:00'))]);
        // Closed by hand: the old times say nothing.
        $closed = new Schedule(Schedule::CLOSED, $at('08:00'), $at('18:00'));
        $this->assertNull($closed->willOpenAt($at('07:00')));
        $this->assertNull($closed->willCloseAt($at('07:00')));
    }
}
