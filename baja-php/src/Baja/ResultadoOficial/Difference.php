<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Premiacao\PlainText;

/** One thing that is not the same in two pictures of an event. */
final class Difference
{
    public function __construct(
        public readonly DifferenceKind $kind,
        /** Item::key() */
        public readonly string $item,
        public readonly string $what,
    ) {
    }

    /** @param list<self> $differences */
    public static function anyResult(array $differences): bool
    {
        foreach ($differences as $difference) {
            if ($difference->kind === DifferenceKind::Result) {
                return true;
            }
        }
        return false;
    }

    /**
     * For a report: a line for each, the ones that matter first.
     *
     * @param list<self> $differences
     */
    public static function report(string $title, array $differences): string
    {
        $text = $differences === [] ? '' : '  ' . $title . ":\n";
        foreach (DifferenceKind::cases() as $kind) {
            foreach ($differences as $difference) {
                if ($difference->kind === $kind) {
                    $text .= sprintf("    %-10s  %s  %s\n", $kind->value, $difference->item, $difference->what);
                }
            }
        }
        return $text;
    }

    /** What the reader sees of a value: short, and on one line. */
    public static function show(mixed $value): string
    {
        if ($value instanceof PlainText) {
            $value = (string) $value;
        }
        if ($value === null || $value === '') {
            return 'empty';
        }
        if (is_string($value)) {
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            return '"' . (mb_strlen($value) > 60 ? mb_substr($value, 0, 57) . '...' : $value) . '"';
        }
        return json_encode(is_float($value) ? round($value, Comparison::DECIMALS) : $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
