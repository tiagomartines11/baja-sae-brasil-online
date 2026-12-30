<?php
declare(strict_types=1);

namespace Baja\Formula;

/**
 * Which names a prova's config may give to a variable (BAJAAPP-143):
 * letters without accent, numbers and _, not starting with a number. T,
 * TEMPO_1 and _x are valid; "1A", "Nº" and "MELHOR TEMPO" are not.
 *
 * Three valid names are taken: the engine keeps a formula's own text and
 * variables under them (docs/formula-engine.md). A variable, field or column
 * called so would change what every formula after it means.
 */
final class VariableName
{
    /** Written exactly like this; "Formula" or "VARS" is a name like any other. */
    public const RESERVED = ['formula', 'this', 'vars'];

    public static function isReserved(string $name): bool
    {
        return in_array($name, self::RESERVED, true);
    }

    public static function isValid(string $name): bool
    {
        // D: without it, $ also accepts a line break at the end.
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1;
    }
}
