<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Disponibilidade;
use PHPUnit\Framework\TestCase;

/**
 * When somebody can work (BAJAAPP-119).
 *
 * HOW TO READ IT. 19 March 2099 is a Thursday, so Friday is the 20th and
 * Saturday the 21st. A whole day goes from 00:00 to 00:00 of the next.
 *
 * WHY IT MATTERS. These periods decide who can be put in a shift. Wrong ones
 * leave a post empty on the day of the event.
 */
final class DisponibilidadeTest extends TestCase
{
    /** @return list<string> "20 12:00 - 21 00:00 (note)" */
    private static function curto(Disponibilidade $d): array
    {
        return array_map(static fn(array $p) => substr($p['inicio'], 8, 8) . ' - ' . substr($p['fim'], 8, 8) . ($p['nota'] === null ? '' : " ({$p['nota']})"), $d->periodos);
    }

    private static function p(string $inicio, string $fim, ?string $nota = null): array
    {
        return ['inicio' => "2099-03-$inicio", 'fim' => "2099-03-$fim", 'nota' => $nota];
    }

    /** The two examples of the brief, in one answer. */
    public function testSaturdayAfternoonAndFridayExceptOneHour(): void
    {
        $d = Disponibilidade::de(
            [self::p('21 12:00', '22 00:00', 'só à tarde'), self::p('20 00:00', '21 00:00')],
            [self::p('20 14:00', '20 15:00')]
        );
        $this->assertSame(['20 00:00 - 20 14:00', '20 15:00 - 21 00:00', '21 12:00 - 22 00:00 (só à tarde)'], self::curto($d));
        $this->assertTrue($d->cobre('2099-03-20 13:00', '2099-03-20 14:00'), 'ends just as the break starts');
        $this->assertFalse($d->cobre('2099-03-20 13:00', '2099-03-20 14:01'));
        $this->assertFalse($d->cobre('2099-03-21 11:59', '2099-03-21 13:00'));
    }

    /** Whole days next to each other are one period, so a shift past midnight fits. A day given twice is one day. */
    public function testWholeDays(): void
    {
        $d = Disponibilidade::dosDias(['2099-03-21', '2099-03-19', '2099-03-20', '2099-03-20']);
        $this->assertSame(['19 00:00 - 22 00:00'], self::curto($d));
        $this->assertTrue($d->cobre('2099-03-20 22:00', '2099-03-21 02:00'));
        $this->assertTrue(Disponibilidade::dosDias([])->vazia());
    }

    /** Periods that overlap become one, with both notes. Ones that only touch, with different notes, stay apart but still cover a shift across them. */
    public function testOverlapping(): void
    {
        $d = Disponibilidade::de([self::p('20 08:00', '20 12:00', 'a'), self::p('20 10:00', '20 14:00', 'b'), self::p('20 14:00', '20 18:00', 'c')]);
        $this->assertSame(['20 08:00 - 20 14:00 (a; b)', '20 14:00 - 20 18:00 (c)'], self::curto($d));
        $this->assertTrue($d->cobre('2099-03-20 09:00', '2099-03-20 17:00'));
    }

    /** Taking away more than there is leaves nothing. A break at the edge only shortens. */
    public function testExceptions(): void
    {
        $dia = [self::p('20 08:00', '20 18:00', 'n')];
        $this->assertTrue(Disponibilidade::de($dia, [self::p('19 00:00', '22 00:00')])->vazia());
        $this->assertSame(['20 10:00 - 20 18:00 (n)'], self::curto(Disponibilidade::de($dia, [self::p('20 07:00', '20 10:00')])));
        $this->assertSame(['20 08:00 - 20 18:00 (n)'], self::curto(Disponibilidade::de($dia, [self::p('20 18:00', '20 19:00')])));
        $this->assertSame(['20 08:00 - 20 09:00 (n)', '20 10:00 - 20 11:00 (n)', '20 12:00 - 20 18:00 (n)'], self::curto(Disponibilidade::de($dia, [self::p('20 09:00', '20 10:00'), self::p('20 11:00', '20 12:00')])));
    }

    /** The event is from the 19th to the 21st. Midnight at the end of the 21st is still inside. */
    public function testOutsideTheEvent(): void
    {
        $fora = static fn(string $inicio, string $fim) => Disponibilidade::de([self::p($inicio, $fim)])->saiDe('2099-03-19', '2099-03-21');
        $this->assertFalse($fora('19 00:00', '22 00:00'));
        $this->assertTrue($fora('18 23:59', '20 00:00'));
        $this->assertTrue($fora('21 00:00', '22 00:01'));
    }

    /** Whatever a browser may send that is not a period is refused, and never read as something else. */
    public function testNonsenseIsRefused(): void
    {
        $ruins = [
            'not a list' => 'sábado', 'not a period' => ['2099-03-20'], 'no end' => [['inicio' => '2099-03-20 08:00']], 'ends before it starts' => [self::p('20 10:00', '20 09:00')],
            'empty' => [self::p('20 10:00', '20 10:00')], 'day that does not exist' => [self::p('32 10:00', '33 10:00')], 'hour that does not exist' => [self::p('20 25:00', '21 10:00')],
            'list as a note' => [['nota' => ['x']] + self::p('20 08:00', '20 09:00')], 'too many' => array_fill(0, 61, self::p('20 08:00', '20 09:00')),
        ];
        foreach ($ruins as $caso => $periodos) {
            try {
                Disponibilidade::de($periodos);
                $this->fail("Accepted: $caso");
            } catch (Recusado $e) {
                $this->assertSame(Recusado::VALOR_INVALIDO, $e->motivo, $caso);
            }
        }
        $this->expectException(Recusado::class);
        Disponibilidade::dosDias(['2099-02-30']);
    }
}
