<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\JsonText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The prova editor reads a config's text twice (BAJAAPP-35): the browser does
 * it at every key, to show the fields and formulas, and the server when the
 * config is checked and saved. The two must agree on what is a mistake and on
 * its line, or the screen would point at one place and the server at another.
 *
 * Both are tested with the same texts, in tests/fixtures/json-text-cases.json:
 * here the server (JsonText), and in jsonEdit.spec.ts the browser.
 */
final class JsonTextCasesTest extends TestCase
{
    /** @return array<string, array{string, ?int, list<string>}> why => [text, line of the mistake, keys written twice] */
    public static function cases(): array
    {
        $file = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/json-text-cases.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($file['cases'] as $case) {
            $cases[$case['why']] = [$case['text'], $case['line'], $case['twice']];
        }
        return $cases;
    }

    #[DataProvider('cases')]
    public function testTheServerFindsTheMistakeOnTheSameLine(string $text, ?int $line, array $twice): void
    {
        $json = JsonText::read($text);

        $this->assertSame($line, $json->error['line'] ?? null, $json->error['message'] ?? 'no mistake found');
        $this->assertSame($twice, array_map(static fn(array $one): string => (string) end($one['path']), $json->duplicates));
    }
}
