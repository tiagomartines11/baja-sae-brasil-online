<?php
declare(strict_types=1);

namespace Baja\Equipes\Import;

/** One line of the import's list: a car, and the team that brought it. */
final class ListLine
{
    /**
     * @param int $number of the line in the file, to say where a problem is
     * @param string $key equipe_chave: the same in every car of one team; empty for a test car
     * @param array<string, mixed> $team as Fields::check() returns them, without the campus; empty for a test car
     * @param array<string, mixed> $school
     * @param array<string, mixed> $campus
     */
    public function __construct(
        public readonly int $number,
        public readonly string $event,
        public readonly int $car,
        public readonly string $carName,
        public readonly string $key,
        public readonly array $team = [],
        public readonly array $school = [],
        public readonly array $campus = [],
    ) {
    }

    public function carId(): string
    {
        return "$this->event/$this->car";
    }
}
