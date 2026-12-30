<?php
declare(strict_types=1);

namespace Baja\Evento;

use RuntimeException;

/** Refused: only for test events. The message is for the person who tried. */
final class NotATestEvent extends RuntimeException
{
}
