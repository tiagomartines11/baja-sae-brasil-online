<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

/**
 * The differences there already were when an old event was loaded, kept with
 * its version (resultado_oficial.avisos), so that the check only warns about
 * new ones.
 */
final class KnownDifferences
{
    /** What fits in a version, in bytes. A whole event fits with room to spare, and it is far below what the column takes (MEDIUMTEXT, 16 MB). */
    public const MOST_BYTES = 4 * 1024 * 1024;

    private const STORED = 'stored';
    private const RECALCULATED = 'recalculated';

    /** @param array<string, true> $places */
    private function __construct(private readonly array $places)
    {
    }

    /**
     * What to save as the version's warnings.
     *
     * @param list<Difference> $stored
     * @param list<Difference> $recalculated
     * @return list<string>
     */
    public static function toWarnings(array $stored, array $recalculated): array
    {
        return [
            ...array_map(static fn(Difference $difference): string => self::line(self::STORED, $difference), $stored),
            ...array_map(static fn(Difference $difference): string => self::line(self::RECALCULATED, $difference), $recalculated),
        ];
    }

    /** Whether a version's warning is one of these lines, and not for people to read. */
    public static function isOne(string $warning): bool
    {
        return str_starts_with($warning, self::STORED . ': ') || str_starts_with($warning, self::RECALCULATED . ': ');
    }

    /** @param list<string> $warnings all of a version's, also those for people */
    public static function fit(array $warnings): bool
    {
        return self::bytes($warnings) <= self::MOST_BYTES;
    }

    /** @param list<string> $warnings */
    public static function bytes(array $warnings): int
    {
        return strlen((string) json_encode($warnings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function line(string $when, Difference $difference): string
    {
        return $when . ': ' . $difference->item . '  ' . $difference->what;
    }

    /** @param list<string> $warnings Version::$warnings; any other warning in it matches nothing */
    public static function of(array $warnings): self
    {
        return new self(array_fill_keys(array_map(self::place(...), $warnings), true));
    }

    /**
     * @param list<Difference> $differences
     * @return list<Difference> without the known ones
     */
    public function newInStored(array $differences): array
    {
        return $this->without(self::STORED, $differences);
    }

    /**
     * @param list<Difference> $differences
     * @return list<Difference>
     */
    public function newInRecalculated(array $differences): array
    {
        return $this->without(self::RECALCULATED, $differences);
    }

    private function without(string $when, array $differences): array
    {
        return array_values(array_filter(
            $differences,
            fn(Difference $difference): bool => !isset($this->places[self::place(self::line($when, $difference))])
        ));
    }

    /** Without the value of now: a column that shows a car's age would be new every year. */
    private static function place(string $line): string
    {
        $arrow = strrpos($line, ' -> ');
        return $arrow === false ? $line : substr($line, 0, $arrow);
    }
}
