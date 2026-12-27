<?php
declare(strict_types=1);

namespace Baja\Pessoa;

/**
 * What came of writing something that may already be there (BAJAAPP-119).
 * Writing the same thing twice is always safe. DIFERENTE is the one to look
 * at: nothing was written, and what is in the system says something else.
 */
enum Gravacao
{
    /** A new row. */
    case NOVO;
    /** The row was there with an empty value, now filled in (an end date, for example). */
    case COMPLETADO;
    /** It was already there, the same. */
    case IGUAL;
    /** There is another value, which was kept. */
    case DIFERENTE;

    public function gravou(): bool
    {
        return $this === self::NOVO || $this === self::COMPLETADO;
    }
}
