<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\Mark;
use Baja\Configuracao\Problem;
use Baja\Configuracao\RepeatedProblem;
use PHPUnit\Framework\TestCase;

/**
 * A repeated column is written once, "$T_{n} + 1", and the server checks the
 * lines it stands for: "$T_1 + 1", "$T_2 + 1"... A mistake found in a line
 * must be marked in what the person wrote. These tests take a line and a
 * mark in it, and look at which letters are marked in the text.
 */
final class RepeatedProblemTest extends TestCase
{
    /** @return array{string, ?string} the letters marked in what was written, and the name offered instead */
    private function inText(string $written, int $n, string $marked, ?string $suggestion = null): array
    {
        $line = str_replace('{n}', (string) $n, $written);
        $start = strpos($line, $marked);
        $problem = new Problem('warning', 'variable', 'x', 'Texto.', 3, true, [['colunas', '0', 'val', (string) ($n - 1)]], [Mark::between($start, $start + strlen($marked))], $suggestion);

        $found = RepeatedProblem::inText($problem, $written, $n, ['colunas', '0', 'val'], 'Coluna "V"');

        $this->assertSame([['colunas', '0', 'val']], $found->paths);
        return [substr($written, $found->marks[0]->start, $found->marks[0]->length), $found->suggestion];
    }

    public function testTheMarkIsWhereItWasWritten(): void
    {
        $this->assertSame('$X', $this->inText('$T_{n} + $X', 1, '$X')[0]);
        $this->assertSame('$X', $this->inText('$T_{n} + $X', 12, '$X')[0], 'a number of two digits');
        $this->assertSame('$X_{n}', $this->inText('$T_{n} + $X_{n} + 1', 12, '$X_12')[0]);
    }

    public function testTheNameOfferedKeepsTheN(): void
    {
        $this->assertSame('T_{n}', $this->inText('$TT_{n}', 2, '$TT_2', 'T_2')[1]);
        $this->assertSame('T', $this->inText('$TT + {n}', 2, '$TT', 'T')[1], 'a name without {n}');
        $this->assertNull($this->inText('$TT_{n}', 2, '$TT_2', 'T_1')[1], 'right for this line only');
    }
}
