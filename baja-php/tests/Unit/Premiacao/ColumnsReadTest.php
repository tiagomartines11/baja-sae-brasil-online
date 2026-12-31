<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Premiacao;

use Baja\Premiacao\ColumnsRead;
use PHPUnit\Framework\TestCase;

/**
 * An award ("premiação") has categories, and each may take its winners from
 * a resultado, a page of the results site. It names the page's columns by
 * their titles. The config editor asks here which ones, to warn before a
 * title is changed.
 */
final class ColumnsReadTest extends TestCase
{
    private const PAGE = '12RP_GER';

    public function testTheColumnsItShows(): void
    {
        $read = ColumnsRead::of(['resultado_id' => self::PAGE, 'mostrar' => ['Pos', '#', 'Equipe', 'Escola', 'UF', 'Pontos', 'Pontos']], self::PAGE);

        $this->assertSame(['headers' => ['Pontos'], 'ranking' => true], $read, 'the others come from the team, not from the page');
    }

    public function testRankedByAColumnOfItsOwn(): void
    {
        $read = ColumnsRead::of(['modo' => ' Column_Top ', 'resultado_id' => ' ' . self::PAGE . ' ', 'sort_header' => 'Tempo'], self::PAGE);

        $this->assertSame(['headers' => ['Tempo'], 'ranking' => false], $read);
    }

    public function testOthersReadNothingOfThisPage(): void
    {
        $this->assertNull(ColumnsRead::of(['modo' => 'manual', 'resultado_id' => self::PAGE, 'mostrar' => ['Pontos']], self::PAGE));
        $this->assertNull(ColumnsRead::of(['resultado_id' => '12RP_END'], self::PAGE));
        $this->assertNull(ColumnsRead::of(['resultado_id' => ['x']], self::PAGE), 'half-written');
        $this->assertSame(['headers' => [], 'ranking' => true], ColumnsRead::of(['resultado_id' => self::PAGE, 'mostrar' => 'Pontos'], self::PAGE));
    }
}
