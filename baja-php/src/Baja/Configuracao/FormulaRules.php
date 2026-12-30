<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Formula\SafeEngine;
use Baja\Formula\VariableName;
use Baja\Repeat\InputGroups;
use Baja\ResultsCheck\FormulaSlot;
use Throwable;

/**
 * Two rules about the formulas of a config, the same for the new editors
 * (ConfigValidator) and for juiz/prova.php and juiz/resultado.php:
 *
 *   - SafeEngine can read every formula, wherever in the config it is;
 *   - no field, variable or column has a name that the engine keeps for
 *     itself (VariableName::RESERVED).
 */
final class FormulaRules
{
    /** @return list<FormulaSlot> every formula there is in the config */
    public static function formulas(ConfigKind $kind, mixed $config): array
    {
        return match ($kind) {
            ConfigKind::Prova => array_values(array_filter(
                [...FormulaSlot::ofProva($config), ...FormulaSlot::ofSeeding($config)],
                // A bracket's prova keeps an object among them, which juiz/torneio.php reads.
                static fn(FormulaSlot $slot): bool => !is_object($slot->formula) || ($config->type ?? null) !== 'tournament',
            )),
            ConfigKind::Resultado => is_object($config) ? FormulaSlot::ofResultado($config) : [],
            ConfigKind::Menu => [],
        };
    }

    /** Why SafeEngine cannot read it; null when it can. Nothing of it is run. */
    public static function whyUnreadable(mixed $formula): ?Throwable
    {
        try {
            if (is_array($formula)) {
                throw new \TypeError('a list');
            }
            SafeEngine::read($formula);
            return null;
        } catch (Throwable $error) {
            return $error;
        }
    }

    /** @return list<array{list<string|int>, string}> each reserved name: where it is, and what to say */
    public static function reservedNames(ConfigKind $kind, mixed $config): array
    {
        $found = [];
        foreach (self::names($kind, $config) as [$path, $name]) {
            if (is_scalar($name) && VariableName::isReserved((string) $name)) {
                $found[] = [$path, 'O nome "' . $name . '" é reservado para o cálculo das fórmulas. Escolha outro.'];
            }
        }
        return $found;
    }

    /**
     * What the old pages refuse to save, in words. As in the new editors, a
     * mistake that is stored already does not stop somebody fixing another.
     *
     * @param mixed $stored the config it would replace; null for a new one
     * @return list<string>
     */
    public static function newErrors(ConfigKind $kind, mixed $config, mixed $stored): array
    {
        $before = array_count_values(self::errors($kind, $stored));
        $new = [];
        foreach (self::errors($kind, $config) as $error) {
            if (($before[$error] ?? 0) > 0) {
                $before[$error]--;
            } else {
                $new[] = $error;
            }
        }
        return $new;
    }

    /** @return list<string> */
    private static function errors(ConfigKind $kind, mixed $config): array
    {
        $errors = [];
        foreach (self::formulas($kind, $config) as $slot) {
            $error = self::whyUnreadable($slot->formula);
            if ($error !== null) {
                $errors[] = Messages::place($slot->path, $config) . ': ' . Messages::syntax($error);
            }
        }
        foreach (self::reservedNames($kind, $config) as [$path, $message]) {
            $errors[] = Messages::place($path, $config) . ': ' . $message;
        }
        return $errors;
    }

    /** @return iterable<array{list<string|int>, mixed}> where each name is, and the name */
    private static function names(ConfigKind $kind, mixed $config): iterable
    {
        if (!is_object($config)) {
            return;
        }
        if ($kind === ConfigKind::Resultado) {
            foreach ((array) ($config->colunas ?? null) as $index => $column) {
                yield [['colunas', $index, 'header'], is_object($column) ? ($column->header ?? null) : null];
            }
        }
        if ($kind !== ConfigKind::Prova) {
            return;
        }
        foreach ((array) ($config->inputs ?? null) as $index => $field) {
            yield [['inputs', $index, 'code'], is_object($field) ? ($field->code ?? null) : null];
            foreach (InputGroups::isGroup($field) ? (array) ($field->inputs ?? null) : [] as $inner => $one) {
                yield [['inputs', $index, 'inputs', $inner, 'code'], is_object($one) ? ($one->code ?? null) : null];
            }
        }
        foreach (['vars', 'min_max', 'posicoes', 'pontos'] as $group) {
            foreach (array_keys((array) ($config->$group ?? null)) as $name) {
                yield [[$group, $name], $name];
            }
        }
    }
}
