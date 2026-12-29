<?php
declare(strict_types=1);

namespace Baja\Notas;

/**
 * Somebody saved the car after this judge opened it: what is stored now,
 * who did it and when, and where it differs from what the judge typed.
 */
final class Conflict
{
    /**
     * @param int $version the version stored now: saving again over it is accepted
     * @param bool $deleted the score was deleted, and there is none now
     * @param array<string, array{typed: mixed, stored: mixed}> $fields the fields that differ, by code
     * @param string|null $by the username, null when the log does not say
     * @param string|null $at "Y-m-d H:i:s"
     * @param string|null $entry in a rolling prova, the id the entry has now (RollingEntries)
     */
    public function __construct(
        public readonly int $version,
        public readonly bool $deleted,
        public readonly array $fields,
        public readonly ?string $by,
        public readonly ?string $at,
        public readonly ?string $entry = null,
    ) {
    }
}
