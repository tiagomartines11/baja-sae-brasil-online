<?php
declare(strict_types=1);

namespace Baja\Notas;

/** One car's score in one prova, as it was when it was read (ScoreRows::read()). */
final class ScoreRow
{
    /**
     * @param bool $exists false when nothing is stored for the car
     * @param array<string, mixed> $values what is stored, field code => value; [] when nothing is
     * @param int $version how many times a person had saved the car, clearing included.
     *                     It goes on counting after the score is deleted
     * @param int $rowVersion input.versao as stored; 0 in a row only the lap counting or the spreadsheet wrote
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $provaId,
        public readonly int $car,
        public readonly bool $exists,
        public readonly array $values,
        public readonly int $version,
        public readonly int $rowVersion,
    ) {
    }
}
