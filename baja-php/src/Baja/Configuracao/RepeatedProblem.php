<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Repeat\RepeatedColumns;

/**
 * A repeated column has one formula in the text, "$T_{n} + 1", and is checked
 * as the lines it stands for: "$T_1 + 1", "$T_2 + 1"... This turns what was
 * found in one of the lines back into what somebody typed.
 */
final class RepeatedProblem
{
    /**
     * @param Problem $problem found in the line number $n, from 1
     * @param string  $written the formula as typed, with {n}
     * @param list<string> $path where it is in the text
     */
    public static function inText(Problem $problem, string $written, int $n, array $path, string $where): Problem
    {
        $marks = array_map(static fn(Mark $mark): Mark => Mark::between(
            self::place($written, $n, $mark->start),
            self::place($written, $n, $mark->start + $mark->length),
        ), $problem->marks);
        // The place it says is the one in the line. The mark shows the right one.
        $message = (string) preg_replace('/ \\(caractere \\d+ da fórmula\\)(?=\\.$)/u', '', $problem->message);
        return new Problem($problem->severity, $problem->code, $where, $message, $problem->line, $problem->isNew, [$path], $marks, self::suggestion($problem->suggestion, $written, $n, $marks));
    }

    /** A place in the line => the same place in $written. Inside the number itself: the end of its {n}. */
    private static function place(string $written, int $n, int $place): int
    {
        [$number, $placeholder] = [strlen((string) $n), strlen(RepeatedColumns::PLACEHOLDER)];
        [$inLine, $inText] = [0, 0];
        foreach (explode(RepeatedColumns::PLACEHOLDER, $written) as $part) {
            $length = Mark::units($part);
            if ($place <= $inLine + $length) {
                return $inText + max(0, $place - $inLine);
            }
            $inLine += $length + $number;
            $inText += $length + $placeholder;
        }
        return Mark::units($written);
    }

    /**
     * The right name as it goes in the text: for "$X_{n}", "T_1" is "T_{n}".
     *
     * @param list<Mark> $marks
     */
    private static function suggestion(?string $right, string $written, int $n, array $marks): ?string
    {
        if ($right === null || $marks === []) {
            return $right;
        }
        $units = mb_convert_encoding($written, 'UTF-16LE', 'UTF-8');
        $wrong = mb_convert_encoding(substr($units, 2 * $marks[0]->start, 2 * $marks[0]->length), 'UTF-8', 'UTF-16LE');
        if (!str_contains($wrong, RepeatedColumns::PLACEHOLDER)) {
            return $right;
        }
        return str_ends_with($right, '_' . $n) ? substr($right, 0, -strlen((string) $n)) . RepeatedColumns::PLACEHOLDER : null;
    }
}
