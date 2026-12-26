<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Selecao\DefinicaoRegras;
use Baja\Voluntario\Selecao\Fatos;
use Baja\Voluntario\Selecao\RegrasInvalidas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checking the rules of a selection when HR saves them (BAJAAPP-119).
 *
 * WHY WHEN SAVING. A mistake found in the middle of a selection would send
 * 300 people to "needs a decision". Here HR reads what is wrong, and in which
 * block, while they are still writing.
 */
final class DefinicaoRegrasTest extends TestCase
{
    private const DIAS = ['2099-03-18', '2099-03-19'];

    private static function conferir(array $definicao): array
    {
        return DefinicaoRegras::conferir($definicao, Fatos::todos(['equipe-local' => 'Equipe local']), self::DIAS);
    }

    /** Empty rules are valid: everybody has the same chance, and the draw decides. Every key comes back filled in. */
    public function testEmpty(): void
    {
        $this->assertSame([
            'elegibilidade' => [], 'reserva_novatos' => 0, 'prioridades' => [], 'desempates' => [],
            'ajustes' => ['rodada_anterior' => null, 'rodadas_de_relatorio' => null, 'dias_escassos' => [], 'dias_minimos' => 1, 'certeza' => ['alocado', 'confirmado']],
        ], self::conferir([]));
    }

    /** The example HR starts from is valid, and checking it twice changes nothing. */
    public function testTheExample(): void
    {
        $exemplo = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/scripts/voluntarios-exemplos/regras.json'), true, 32, JSON_THROW_ON_ERROR);
        $fatos = Fatos::todos(['local' => 'Equipe local']);
        $regras = DefinicaoRegras::conferir($exemplo, $fatos, ['2027-03-18']);
        $this->assertSame($regras, DefinicaoRegras::conferir($regras, $fatos, ['2027-03-18']));
        $this->assertCount(5, $regras['prioridades']);
        $this->assertCount(4, $regras['desempates']);
    }

    /** @return iterable<string, array{0: array, 1: string, 2: string}> the rules, which block is wrong, and part of the message */
    public static function erradas(): iterable
    {
        $prioridade = static fn(mixed $formula) => ['prioridades' => [['nome' => 'Certa', 'formula' => '$eventos'], ['nome' => 'Errada', 'formula' => $formula]]];
        yield 'an unknown fact' => [$prioridade('$altura > 2'), 'prioridades.2', 'não conheço o fato $altura'];
        yield 'not a formula' => [$prioridade('$eventos >'), 'prioridades.2', 'não entendi'];
        yield 'a function that could do harm' => [$prioridade('system("ls") . $eventos'), 'prioridades.2', 'não'];
        yield 'the same for everybody' => [$prioridade('1'), 'prioridades.2', 'não usa nenhum fato'];
        yield 'no formula' => [$prioridade(null), 'prioridades.2', 'escreva a fórmula'];
        yield 'too long' => [$prioridade('$eventos' . str_repeat(' + 1', 200)), 'prioridades.2', '500'];
        yield 'fails when tried' => [$prioridade('1 / ($eventos - 1)'), 'prioridades.2', 'não deu um valor'];
        yield 'compares people by a text' => [['desempates' => [['tipo' => 'formula', 'nome' => 'Cargo', 'formula' => '$cargo']]], 'desempates.1', 'não deu um valor'];
        yield 'no name' => [['prioridades' => [['formula' => '$eventos']]], 'prioridades.1', 'dê um nome'];
        yield 'years as text' => [['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => '2']]], 'elegibilidade.1', 'há quantos anos'];
        yield 'an unknown kind' => [['elegibilidade' => [['tipo' => 'altura']]], 'elegibilidade.1', 'o tipo é'];
        yield 'a mistyped key' => [['elegibilidade' => [['tipo' => 'formado_ha', 'anos' => 2, 'texto_publco' => 'x']]], 'elegibilidade.1', 'não conheço texto_publco'];
        yield 'requests without a limit' => [['desempates' => [['tipo' => 'pedido_do_chefe']]], 'desempates.1', 'quantos pedidos'];
        yield 'the same tie-breaker twice' => [['desempates' => [['tipo' => 'encaixe'], ['tipo' => 'encaixe']]], 'desempates', 'só pode aparecer uma vez'];
        yield 'a share over 100%' => [['reserva_novatos' => 101], 'reserva_novatos', 'porcentagem'];
        yield 'a day outside the round' => [['ajustes' => ['dias_escassos' => ['2099-03-25']]], 'ajustes.dias_escassos', 'dias desta rodada'];
        yield 'more days than the round has' => [['ajustes' => ['dias_minimos' => 3]], 'ajustes.dias_minimos', 'mínimo de dias'];
        yield 'an unknown certainty' => [['ajustes' => ['certeza' => ['talvez']]], 'ajustes.certeza', 'níveis de certeza'];
        yield 'a round written wrong' => [['ajustes' => ['rodada_anterior' => 'nacional']], 'ajustes.rodada_anterior', 'campanha/rodada'];
        yield 'not a list' => [['prioridades' => ['nome' => 'x']], 'prioridades', 'lista'];
        yield 'an unknown block' => [['sorte' => 1], 'regras', 'não conheço sorte'];
    }

    #[DataProvider('erradas')]
    public function testWhatIsWrongAndWhere(array $regras, string $onde, string $diz): void
    {
        try {
            self::conferir($regras);
            $this->fail('These rules were accepted.');
        } catch (RegrasInvalidas $e) {
            $this->assertSame([$onde], array_keys($e->erros));
            $this->assertStringContainsString($diz, $e->erros[$onde]);
        }
    }

    /** Two mistakes are told at once. */
    public function testEveryMistakeAtOnce(): void
    {
        try {
            self::conferir(['reserva_novatos' => -1, 'prioridades' => [['nome' => 'a', 'formula' => '$x'], ['nome' => 'b', 'formula' => '$eventos'], ['nome' => 'c', 'formula' => '$y']]]);
            $this->fail('These rules were accepted.');
        } catch (RegrasInvalidas $e) {
            $this->assertEqualsCanonicalizing(['reserva_novatos', 'prioridades.1', 'prioridades.3'], array_keys($e->erros));
        }
    }

    /** A credential's code may have "-", which a formula would read as "minus". */
    public function testCredentialsAreFacts(): void
    {
        $this->assertCount(1, self::conferir(['prioridades' => [['nome' => 'Locais', 'formula' => '$credencial_equipe_local']]])['prioridades']);
    }
}
