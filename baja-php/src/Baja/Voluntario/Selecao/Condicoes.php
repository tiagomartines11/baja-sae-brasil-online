<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Formula\SafeEngine;
use Throwable;

/**
 * Works out the formulas of the rules (BAJAAPP-119), always with SafeEngine
 * itself and never with the engine the site is configured to use: eval() can
 * never run here.
 *
 * An answer that cannot be known is null, and never "no": a formula that
 * uses a missing fact, or that fails. Whoever asks sends the person to
 * "needs a decision".
 */
final class Condicoes
{
    private SafeEngine $motor;

    /** @param int $agora what time() and date() say in a formula: a day of the round, so that running again next week gives the same */
    public function __construct(int $agora)
    {
        $this->motor = new SafeEngine($agora);
    }

    /** @param array<string, mixed> $fatos */
    public function sim(string $formula, array $fatos): ?bool
    {
        // The engine has no true and false, only text and numbers.
        $valor = $this->calcular("($formula) ? 1 : 0", $formula, $fatos);
        return $valor === null ? null : (bool) $valor;
    }

    /** The number to compare people by. "Yes" is 1 and "no" is 0. */
    public function numero(string $formula, array $fatos): int|float|null
    {
        $valor = $this->calcular("($formula) * 1", $formula, $fatos);
        return is_string($valor) ? null : $valor;
    }

    /** @return string[] the facts the formula uses and we do not have */
    public static function faltam(string $formula, array $fatos): array
    {
        return array_values(array_filter(self::usa($formula), static fn(string $f) => ($fatos[$f] ?? null) === null));
    }

    /** @return string[] */
    public static function usa(string $formula): array
    {
        static $lidas = [];
        return $lidas[$formula] ??= SafeEngine::read($formula)->variables;
    }

    private function calcular(string $inteira, string $formula, array $fatos): string|int|float|null
    {
        try {
            return self::faltam($formula, $fatos) !== [] ? null : $this->motor->evaluate($fatos, $inteira);
        } catch (Throwable) {
            return null; // A division by zero, for example.
        }
    }
}
