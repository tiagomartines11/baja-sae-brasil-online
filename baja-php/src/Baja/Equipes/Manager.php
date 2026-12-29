<?php
declare(strict_types=1);

namespace Baja\Equipes;

/** Whoever is changing the registry: their name, for the history, and what they may change. */
final class Manager
{
    /** @param \Closure(string): bool $manages whether they manage the teams of this program (equipe_permanente.manage on it) */
    public function __construct(public readonly string $username, private readonly \Closure $manages)
    {
    }

    /** @param list<string> $programs */
    public function managesAll(array $programs): bool
    {
        foreach ($programs as $program) {
            if (!($this->manages)($program)) {
                return false;
            }
        }
        return true;
    }
}
