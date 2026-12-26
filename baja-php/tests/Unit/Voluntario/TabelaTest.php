<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Importacao\Tabela;
use PHPUnit\Framework\TestCase;

/**
 * Reading a spreadsheet saved as CSV (BAJAAPP-119).
 *
 * WHY IT MATTERS
 *
 * The import tells João "look at row 12". If that number is off by one, he
 * fixes the wrong person. And if "5ª" of one year is read as "5ª" of
 * another, history is wrong, and history cannot be edited.
 */
final class TabelaTest extends TestCase
{
    private function ler(string $conteudo, int $cabecalhos = 1): Tabela
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'tabela');
        file_put_contents($arquivo, $conteudo);
        try {
            return Tabela::ler($arquivo, $cabecalhos);
        } finally {
            unlink($arquivo);
        }
    }

    /**
     * Row 1 is the header. Ana's cell has a line break inside, so she takes
     * two lines of the FILE but one row of the SPREADSHEET. Row 3 is empty.
     * Bia must still be row 4, as João sees it.
     */
    public function testRowsKeepTheirSpreadsheetNumber(): void
    {
        $tabela = $this->ler("Nome;Nota\nAna;\"linha um\nlinha dois\"\n;\nBia;x\n");
        $this->assertSame([2, 3, 4], array_keys($tabela->linhas));
        $this->assertSame('Bia', $tabela->linhas[4][$tabela->coluna('Nome')]);
    }

    /**
     * Two header rows, as in the allocation spreadsheet: the group is written
     * only over its first column. "5ª" exists in both years, so asking for
     * just "5ª" is refused, and "Alocação 2025 > 5ª" finds the right one.
     * "Nome" has nothing in the second row and is found by its own name.
     */
    public function testTwoHeaderRows(): void
    {
        $tabela = $this->ler("Nome,Alocação 2026,,Alocação 2025,\n,5ª,6ª,5ª,6ª\nAna,A,B,C,D\n", 2);
        $this->assertSame(0, $tabela->coluna('nome'), 'Capitals do not matter.');
        $this->assertSame(1, $tabela->coluna('Alocação 2026 > 5ª'));
        $this->assertSame(4, $tabela->coluna('alocacao 2025 > 6ª'), 'Accents do not matter, and the group reaches its last column.');
        $this->expectException(Recusado::class);
        $tabela->coluna('5ª');
    }

    /** A mapping that names a column the spreadsheet does not have stops at once, instead of importing nothing from it. */
    public function testAMissingColumnIsRefused(): void
    {
        $this->expectException(Recusado::class);
        $this->ler("Nome\nAna\n")->coluna('CPF');
    }

    /** Excel in Brazil saves accents in an older encoding (Windows-1252), or in UTF-8 with an invisible mark at the start. Both read the same. */
    public function testAccentsSurviveEveryWayOfSaving(): void
    {
        $texto = "Área;Nome\nx;João Antônio\n";
        foreach ([$texto, "\xEF\xBB\xBF" . $texto, mb_convert_encoding($texto, 'Windows-1252', 'UTF-8')] as $salvo) {
            $tabela = $this->ler($salvo);
            $this->assertSame(0, $tabela->coluna('Área'));
            $this->assertSame('João Antônio', $tabela->linhas[2][1]);
        }
    }

    /** Commas, semicolons and tabs: whichever the header uses. */
    public function testFindsTheSeparator(): void
    {
        foreach ([',', ';', "\t"] as $separador) {
            $this->assertSame(1, $this->ler("a{$separador}b{$separador}c\n")->coluna('b'));
        }
    }

    /** 05/03/2026 is 5 March, never 3 May. A day that does not exist is not a date. */
    public function testDates(): void
    {
        $this->assertSame('2026-03-05', Datas::ler('5/3/2026'));
        $this->assertSame('2026-03-05', Datas::ler('2026-03-05'));
        $this->assertNull(Datas::ler('30/02/2026'));
        $this->assertNull(Datas::ler('março'));
        $this->assertFalse(Datas::valida(''));
    }
}
