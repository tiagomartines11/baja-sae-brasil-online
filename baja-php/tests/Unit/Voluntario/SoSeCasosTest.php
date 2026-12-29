<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Formulario\Condicao;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * When is a question shown? The page decides while somebody fills in the
 * form, and the server decides again when they send it. If the two disagreed,
 * a person could be told to answer a question they cannot see. So both are
 * tested with the same list, tests/fixtures/so-se.json.
 */
final class SoSeCasosTest extends TestCase
{
    #[DataProvider('cases')]
    public function testTheServerAgreesWithTheList(?array $condition, array $answers, bool $shown): void
    {
        // As Respostas leaves an answer: a choice also has the text the person saw.
        $option = static fn(string $code): array => ['codigo' => $code, 'rotulo' => "Texto de $code"];
        $tidied = array_map(static fn(array $a): mixed => match ($a[0]) {
            'escolha' => $option($a[1]),
            'varias', 'ordem' => array_map($option, $a[1]),
            default => $a[1],
        }, $answers);
        $this->assertSame($shown, Condicao::vale($condition, $tidied));
    }

    /** @return iterable<string, array{?array, array, bool}> */
    public static function cases(): iterable
    {
        foreach (json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/so-se.json'), true, flags: JSON_THROW_ON_ERROR)['cases'] as $case) {
            yield $case['name'] => [$case['condition'], $case['answers'], $case['shown']];
        }
    }
}
