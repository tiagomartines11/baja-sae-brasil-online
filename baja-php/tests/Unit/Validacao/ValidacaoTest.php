<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Validacao;

use Baja\Validacao\Ano;
use Baja\Validacao\Cpf;
use Baja\Validacao\Email;
use Baja\Validacao\NomePessoa;
use Baja\Validacao\Telefone;
use Baja\Validacao\Valor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checking what people type about themselves: CPF, phone, e-mail, name, year
 * (BAJAAPP-135).
 *
 * WHY THE CASES ARE IN ANOTHER FILE
 *
 * Each check exists twice. The browser does it while the person types, so
 * that they see a mistake at once. The server does it again, because anybody
 * can send it anything without that page. If the two disagreed, somebody
 * would read "everything is right" and then be refused.
 *
 * So the cases are in one list, docs/validation-cases.json, and both test
 * suites go through the same list: this one with the PHP classes, and the
 * one in baja-web with the browser's. Each case is what somebody typed and
 * what must come out:
 *
 *     {"campo": "cpf", "entrada": "123.456.789", "guardado": null, "mostrado": null, "erro": "Faltam 2 números no CPF.", "sugestao": null}
 *
 * Everything in it is invented.
 */
final class ValidacaoTest extends TestCase
{
    private const CAMPOS = ['cpf', 'telefone', 'email', 'nome', 'ano_formacao', 'ano_evento'];

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function casos(): array
    {
        $arquivo = dirname(__DIR__, 4) . '/docs/validation-cases.json';
        if (!is_file($arquivo)) {
            // The dev container only has the folder baja-php. CI has everything, and there a missing list is a failure.
            return ['the list is not here' => [[]]];
        }
        $casos = [];
        foreach (json_decode((string) file_get_contents($arquivo), true, 8, JSON_THROW_ON_ERROR) as $n => $caso) {
            $casos["{$caso['campo']} #$n: \"{$caso['entrada']}\""] = [$caso];
        }
        return $casos;
    }

    #[DataProvider('casos')]
    public function testTheSharedCases(array $caso): void
    {
        if ($caso === []) {
            getenv('CI') !== false ? $this->fail('docs/validation-cases.json is missing.') : $this->markTestSkipped('docs/validation-cases.json is not in this container.');
        }
        $valor = self::validar($caso, $caso['entrada']);
        $this->assertSame(
            ['guardado' => $caso['guardado'], 'mostrado' => $caso['mostrado'], 'erro' => $caso['erro'], 'sugestao' => $caso['sugestao']],
            get_object_vars($valor)
        );
        if ($valor->mostrado !== null) {
            // What we show is itself accepted, and is the same value: a page may send back what it was given.
            $this->assertSame($valor->guardado, self::validar($caso, $valor->mostrado)->guardado);
        }
    }

    private static function validar(array $caso, string $texto): Valor
    {
        return match ($caso['campo']) {
            'cpf' => Cpf::validar($texto),
            'telefone' => Telefone::validar($texto),
            'email' => Email::validar($texto),
            'nome' => NomePessoa::validar($texto),
            'ano_formacao' => Ano::deFormacao($texto, $caso['concluida'], $caso['este_ano']),
            'ano_evento' => Ano::deEvento($texto, $caso['este_ano']),
        };
    }

    /** A list that lost half of its cases would still pass: every kind must be there, right and wrong. */
    public function testTheListHasEveryKind(): void
    {
        $casos = array_filter(array_column(self::casos(), 0));
        if ($casos === [] && getenv('CI') === false) {
            $this->markTestSkipped('docs/validation-cases.json is not in this container.');
        }
        foreach (self::CAMPOS as $campo) {
            $deste = array_filter($casos, static fn(array $c) => $c['campo'] === $campo);
            $this->assertNotSame([], array_filter($deste, static fn(array $c) => $c['erro'] === null), $campo);
            $this->assertNotSame([], array_filter($deste, static fn(array $c) => $c['erro'] !== null), $campo);
        }
        $this->assertGreaterThan(90, count($casos));
    }
}
