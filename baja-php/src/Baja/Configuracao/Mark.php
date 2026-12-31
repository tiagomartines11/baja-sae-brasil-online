<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/**
 * A piece of a formula to be marked in the app, where it is wrong.
 *
 * The engine counts bytes, and JavaScript counts UTF-16 units: in "$Segurança"
 * they differ from the "ç" on. Here is the one place that turns one into the other.
 */
final class Mark
{
    /** @param int $length 0 at the end of the formula, when something is missing there */
    private function __construct(public readonly int $start, public readonly int $length)
    {
    }

    /** From one byte to another. */
    public static function of(string $formula, int $from, int $to): self
    {
        $start = self::units(substr($formula, 0, $from));
        return new self($start, self::units(substr($formula, 0, $to)) - $start);
    }

    /** From one place to another, already counted as JavaScript counts. */
    public static function between(int $start, int $end): self
    {
        return new self($start, $end - $start);
    }

    /** How long JavaScript says a text is. */
    public static function units(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
