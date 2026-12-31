<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use RuntimeException;
use Throwable;

/** A table, bracket, awards list or race of the event could not be made. */
final class CannotBuild extends RuntimeException
{
    public function __construct(public readonly ItemKind $kind, public readonly string $id, public readonly string $name, Throwable $why)
    {
        parent::__construct($kind->value . '/' . $id . ': ' . $why::class . ': ' . $why->getMessage(), 0, $why);
    }
}
