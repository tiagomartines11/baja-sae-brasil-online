<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\JsonText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading a config as the TEXT somebody typed (BAJAAPP-35).
 *
 * PHP can read JSON by itself, but only says "Syntax error". An admin with
 * three hundred lines needs to know WHERE. And PHP forgets how things were
 * written: 2.0 becomes 2. So the editors read the text with JsonText, which
 * knows the line of everything and can lay the text out again with every
 * name and number exactly as typed.
 */
final class JsonTextTest extends TestCase
{
    /** What an admin may type => the line, and a word of the message that helps. */
    public static function mistakes(): array
    {
        return [
            'a comma after the last item' => ["{\n\"a\": 1,\n}", 3, 'vírgula'],
            'a comma missing between two lines' => ["{\n\"a\": 1\n\"b\": 2}", 3, 'vírgula'],
            'a colon missing' => ["{\n\"a\" 1}", 2, ':'],
            'a list never closed' => ["[1,\n2", 2, ']'],
            'single quotes' => ["{'a': 1}", 1, 'aspas'],
            'a line break inside a text' => ["{\"a\": \"x\ny\"}", 1, 'texto'],
            'a word that is not a value' => ["{\n\n\"a\": sim}", 3, 'sim'],
            'something after the end' => ["{\"a\": 1}\n}", 2, ''],
        ];
    }

    #[DataProvider('mistakes')]
    public function testAMistakeHasItsLine(string $text, int $line, string $word): void
    {
        $error = JsonText::read($text)->error;

        $this->assertNotNull($error);
        $this->assertSame($line, $error['line'], $error['message']);
        $this->assertStringContainsString($word, $error['message']);
    }

    /** Our reader and PHP's must agree on what is JSON, or a text that passes here could fail when stored. */
    public function testItAcceptsWhatPhpAccepts(): void
    {
        $texts = ['{}', '[]', '0', '-1.5e+3', '"\u00e9\n"', 'true', 'null', '[1,[2,{"a":[]}]]', ' { "a" : 1 } ', "\t[\n]\n", '"\ud83d\ude42"',
            '01', '1.', '.5', '+1', '[1,,2]', '{"a"}', '{a:1}', '"\q"', 'nul', '[1]]', '{"a":1,}', '"\u12"', "\"\t\"", '//x', 'NaN', '-'];
        foreach ($texts as $text) {
            json_decode($text);
            $this->assertSame(json_last_error() === JSON_ERROR_NONE, JsonText::read($text)->error === null, $text);
        }
    }

    /** PHP keeps only the last of two equal names, silently. The editor says so. */
    public function testANameTwiceIsNoticed(): void
    {
        $this->assertNotSame([], JsonText::read('{"pontos": {"A": "1", "A": "2"}}')->duplicates);
        $this->assertSame([], JsonText::read('{"x": {"A": 1}, "y": {"A": 1}}')->duplicates);
    }

    /** Laying the text out changes only spaces and line breaks. */
    public function testLayingOutKeepsEveryNumberAndNameAsTyped(): void
    {
        $text = '{"b":2.0,"a":1e3,"n":12345678901234567890,"o":{},"l":[],"t":"é \u00e9 \/ 🙂","m":[{"x":1},{"x":2}]}';

        $pretty = JsonText::read($text)->pretty();

        $this->assertGreaterThan(5, substr_count($pretty, "\n"));
        foreach (['"b": 2.0', '1e3', '12345678901234567890', '{}', '[]', '"é \u00e9 \/ 🙂"'] as $part) {
            $this->assertStringContainsString($part, $pretty);
        }
        $this->assertEquals(json_decode($text), json_decode($pretty));
        $this->assertSame($pretty, JsonText::read($pretty)->pretty(), 'a second time changes nothing');
    }

    public function testTheLineOfAnyPart(): void
    {
        $json = JsonText::read("{\n  \"inputs\": [\n    {\"code\": \"A\"},\n    {\"code\": \"B\"}\n  ]\n}");

        $this->assertSame([2, 3, 4], [$json->line(['inputs']), $json->line(['inputs', '0']), $json->line(['inputs', '1', 'code'])]);
    }
}
