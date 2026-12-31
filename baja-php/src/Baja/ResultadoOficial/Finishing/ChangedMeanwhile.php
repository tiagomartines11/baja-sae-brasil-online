<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

use RuntimeException;

/** Something was saved in the event while its result was being worked out: nothing is kept, and it starts again. */
final class ChangedMeanwhile extends RuntimeException
{
}
