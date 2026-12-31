<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Loading;

use RuntimeException;

/** A file of the record is missing, or is not what it should be. The message names it. */
final class BrokenRecord extends RuntimeException
{
}
