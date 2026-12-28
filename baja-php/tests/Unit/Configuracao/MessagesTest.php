<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\Messages;
use Baja\Formula\Syntax\FormulaSyntaxError;
use Baja\Formula\Syntax\Parser;
use PHPUnit\Framework\TestCase;

/**
 * The formula engine says what is wrong in English, for programmers. An
 * admin reads it in Portuguese (BAJAAPP-35).
 *
 * Each translation is found by the English words. If somebody rewords a
 * message of the engine, its translation is no longer found, and the admin
 * would only read "não pode ser lida, perto do caractere 7". So here wrong
 * formulas of every kind are read, and each must find its translation.
 */
final class MessagesTest extends TestCase
{
    private const WRONG = [
        '$A = 1', '$A & $B', '$A | $B', '$A /* x', '$A // x', '"abc', "'abc", '$ + 1', '$1', '08', '"\u{zz}"', '"{$A->b}"', '$$A', '$GLOBALS',
        '$A; $B', '$A < $B < $C', '$A )', '$A ? 1 : $B ? 2 : 3', '($A', 'system("x")', 'isset', 'isset(1)', '[1,,2]', '$A[]', 'new Foo()', '$A++', '`ls`', 'Foo::bar()',
        '$A +', '* 2', 'ROUND $A', '\Foo\bar(1)',
    ];

    public function testEveryKindOfMistakeIsSaidInPortuguese(): void
    {
        $used = [];
        foreach ([...self::WRONG, str_repeat('(', 2000) . '1' . str_repeat(')', 2000), str_repeat('1+', 100000) . '1', '$A ' . "\x01"] as $formula) {
            $short = substr($formula, 0, 30);
            try {
                Parser::parse($formula);
                $this->fail("read without an error: $short");
            } catch (FormulaSyntaxError $error) {
                $said = Messages::syntax($error);
                $this->assertStringNotContainsString('perto do caractere', $said, "$short: no translation of \"$error->problem\"");
                $this->assertDoesNotMatchRegularExpression('/\b(the|is|not|must|only|expected|found|variable|number|formula)\b/', $said, $short);
                $this->assertDoesNotMatchRegularExpression('/\$\d(?!\d*["\w])/', $said, "$short: a part was not filled in");
                $used[$said] = true;
            }
        }
        $this->assertGreaterThan(20, count($used));
    }

    /** What PHP says when a formula fails for a car. */
    public function testWhatFailsWhileItRuns(): void
    {
        $this->assertSame('divisão por zero', Messages::running('Division by zero'));
        $this->assertStringContainsString('ponto (.)', Messages::running('TypeError: Unsupported operand types: string + int'));
        $this->assertSame('max() de uma lista vazia', Messages::running('ValueError: max(): Argument #1 ($value) must contain at least one element'));
        $this->assertSame('a conta não pode ser feita com estes valores', Messages::running('Something new in a later PHP'));
    }
}
