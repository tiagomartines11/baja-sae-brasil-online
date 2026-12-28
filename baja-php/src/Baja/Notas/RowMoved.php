<?php
declare(strict_types=1);

namespace Baja\Notas;

/** Somebody wrote the row between its reading and its writing; ScoreRows::step() starts again. */
final class RowMoved extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('A nota mudou enquanto era salva.');
    }
}
