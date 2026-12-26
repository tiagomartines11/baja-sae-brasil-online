<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Certificado;

use Baja\Certificado\Insercao\Texto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Taking the spaces off the ends of what somebody typed or pasted.
 *
 * WHY IT MATTERS
 *
 * A computer keeps "à" as two numbers, and one of them is also part of a kind
 * of space. Cutting number by number, instead of letter by letter, turned
 * "Voilà" into something that is no longer text: the database refuses it, and
 * the person sees an error for a word that is perfectly right.
 */
final class TextoTest extends TestCase
{
    public static function textos(): array
    {
        return [
            'ends in à' => ['Voilà', 'Voilà'], 'curly quotes' => ['“Oi”', '“Oi”'], 'a bullet' => ['• item', '• item'], 'a dash' => ['— isso', '— isso'], 'guillemets' => ['«oi»', '«oi»'],
            'ordinary spaces' => ["  Ana \t\r\n", 'Ana'], 'the invisible ones of a paste' => ["\u{FEFF}\u{00A0}Ana à\u{200B} \u{00A0}", 'Ana à'],
            'only spaces' => [" \u{00A0}\n", ''], 'nothing' => ['', ''], 'spaces inside stay' => ['Ana  Teste', 'Ana  Teste'],
        ];
    }

    #[DataProvider('textos')]
    public function testOnlySpacesAreCut(string $digitado, string $esperado): void
    {
        $this->assertSame($esperado, Texto::limpar($digitado));
    }

    /** An old spreadsheet in another encoding is not UTF-8. It is cut as before, and the caller decides what to do with it. */
    public function testATextInAnotherEncodingIsNotLost(): void
    {
        $this->assertSame("Jo\xE3o", Texto::limpar("  Jo\xE3o "));
    }
}
