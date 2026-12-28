<?php
declare(strict_types=1);

namespace Baja\Formula;

/**
 * Which names a prova's config may give to a variable (BAJAAPP-143):
 * letters without accent, numbers and _, not starting with a number. T,
 * TEMPO_1 and _x are valid; "1A", "Nº" and "MELHOR TEMPO" are not.
 */
final class VariableName
{
    public static function isValid(string $name): bool
    {
        // D: without it, $ also accepts a line break at the end.
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1;
    }
}
