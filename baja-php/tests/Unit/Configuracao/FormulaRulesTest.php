<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\ConfigKind;
use Baja\Configuracao\FormulaRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which formulas and names a config may have (Baja\Configuracao\FormulaRules).
 *
 * A config is JSON, and has formulas in many places. Each test puts one that
 * the engine does not accept (strtoupper() is not on its list) in ONE place,
 * and expects exactly one message, which says where it is.
 *
 * Needs no database.
 */
final class FormulaRulesTest extends TestCase
{
    private const BAD = 'strtoupper($A)';

    /** @return array<string, array{ConfigKind, string, string}> the config ("BAD" is the formula) and the place */
    public static function places(): array
    {
        $prova = ConfigKind::Prova;
        $resultado = ConfigKind::Resultado;
        return [
            'a variable' => [$prova, '{"vars": {"X": "BAD"}}', 'vars › X'],
            'a min_max' => [$prova, '{"min_max": {"X": "BAD"}}', 'min_max › X'],
            'the points' => [$prova, '{"pontos": {"X": "BAD"}}', 'pontos › X'],
            'a position' => [$prova, '{"posicoes": {"P": {"valor": "BAD"}}}', 'posicoes › P › valor'],
            'its tiebreak' => [$prova, '{"posicoes": {"P": {"valor": "$A", "desempate": "BAD"}}}', 'posicoes › P › desempate'],
            'who is in a bracket' => [$prova, '{"seeding": {"able": {"formula": "BAD"}}}', 'seeding › able › formula'],
            'the order of a bracket' => [$prova, '{"seeding": {"classification": [{"formula": "random"}, {"formula": "BAD"}]}}', 'seeding › classification › 1 › formula'],
            'a column' => [$resultado, '{"colunas": [{"header": "Total", "val": "BAD"}]}', 'coluna "Total" › val'],
            'a line of a column' => [$resultado, '{"colunas": [{"header": "Total", "val": ["$A", "BAD"]}]}', 'coluna "Total" › val › 1'],
            'the bold line' => [$resultado, '{"colunas": [{"header": "Total", "val": ["$A"], "highlight": "BAD"}]}', 'coluna "Total" › highlight'],
            'what hides it' => [$resultado, '{"colunas": [{"header": "Total", "val": "$A", "val_spoilers": "BAD"}]}', 'coluna "Total" › val_spoilers'],
            'the value for programs' => [$resultado, '{"colunas": [{"header": "Total", "val": "$A", "val_api": "BAD"}]}', 'coluna "Total" › val_api'],
            'the tiebreak' => [$resultado, '{"colunas": [], "tiebreak": "BAD"}', 'tiebreak'],
            'a bracket page that also has columns' => [$resultado, '{"type": "tournament", "colunas": [{"header": "Total", "val": "BAD"}]}', 'coluna "Total" › val'],
        ];
    }

    #[DataProvider('places')]
    public function testAFormulaIsReadWhereverItIs(ConfigKind $kind, string $json, string $place): void
    {
        $errors = self::errors($kind, str_replace('BAD', self::BAD, $json));
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith($place . ': A fórmula não pode ser lida: a função strtoupper() não existe', $errors[0]);

        $this->assertSame([], self::errors($kind, str_replace('BAD', '$A + 1', $json)), 'the same config with a good formula');
    }

    /** @return array<string, array{ConfigKind, string}> "NAME" is the name */
    public static function names(): array
    {
        return [
            'a field' => [ConfigKind::Prova, '{"inputs": [{"code": "NAME"}]}'],
            'a field of a repeated group' => [ConfigKind::Prova, '{"inputs": [{"repetir": 2, "inputs": [{"code": "NAME"}]}]}'],
            'a variable' => [ConfigKind::Prova, '{"vars": {"NAME": "1"}}'],
            'a min_max' => [ConfigKind::Prova, '{"min_max": {"NAME": "1"}}'],
            'a position' => [ConfigKind::Prova, '{"posicoes": {"NAME": {"valor": "1"}}}'],
            'the points' => [ConfigKind::Prova, '{"pontos": {"NAME": "1"}}'],
            'a column' => [ConfigKind::Resultado, '{"colunas": [{"header": "NAME", "val": "1"}]}'],
        ];
    }

    /** formula, this and vars belong to the engine. "Formula" and "T" are names like any other. */
    #[DataProvider('names')]
    public function testThreeNamesAreReserved(ConfigKind $kind, string $json): void
    {
        foreach (['formula', 'this', 'vars'] as $name) {
            $errors = self::errors($kind, str_replace('NAME', $name, $json));
            $this->assertCount(1, $errors, $name);
            $this->assertStringContainsString('O nome "' . $name . '" é reservado', $errors[0]);
        }
        foreach (['Formula', 'T'] as $name) {
            $this->assertSame([], self::errors($kind, str_replace('NAME', $name, $json)), $name);
        }
    }

    /** What is stored already does not stop a save; the same mistake in one more place does. */
    public function testOnlyWhatIsNewCounts(): void
    {
        $stored = json_decode('{"vars": {"formula": "1", "X": "BAD BAD"}}');
        $this->assertSame([], FormulaRules::newErrors(ConfigKind::Prova, $stored, $stored));

        $changed = json_decode('{"vars": {"formula": "1", "X": "BAD BAD", "Y": "BAD BAD"}}');
        $errors = FormulaRules::newErrors(ConfigKind::Prova, $changed, $stored);
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('vars › Y: ', $errors[0]);
    }

    /** A half-written config must not break the page that says what is wrong with it. */
    public function testAnyShapeCanBeRead(): void
    {
        foreach (['null', '[]', '3', '{"inputs": 4, "vars": "x y", "posicoes": [1], "seeding": {"able": 1, "classification": "x"}}', '{"colunas": [1, null, {}]}'] as $json) {
            foreach ([ConfigKind::Prova, ConfigKind::Resultado, ConfigKind::Menu] as $kind) {
                $this->assertIsList(self::errors($kind, $json));
            }
        }
    }

    /** @return list<string> */
    private static function errors(ConfigKind $kind, string $json): array
    {
        return FormulaRules::newErrors($kind, json_decode($json), null);
    }
}
