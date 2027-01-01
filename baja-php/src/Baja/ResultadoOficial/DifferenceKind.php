<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

enum DifferenceKind: string
{
    /** A number, a position, a winner, or a car, column or table more or less. */
    case Result = 'result';
    /** Empty in one and 0 in the other: old PHP gave 0 where PHP 8 gives nothing. */
    case EmptyOrZero = 'empty or 0';
    /** Only how something is called or written: a team's name, a header. */
    case Text = 'text';
}
