<?php
declare(strict_types=1);

namespace Baja\Formula;

use Throwable;

/**
 * The order in which the formulas of ONE stage of a prova ("vars", "min_max"
 * or "pontos") are calculated (BAJAAPP-128): when formula A uses formula B,
 * B is calculated first, whatever their names are.
 *
 *     $order = FormulaOrder::of(['A' => '$B + 1', 'B' => '2']);
 *     $order->names;        // ['B', 'A']
 *     $order->uses('A');    // ['B']
 *
 * It starts from the order given (the stage's old order, see ofPontos() and
 * of()) and only moves what has to move: a formula is brought forward to
 * just before the first one that uses it. Formulas that need nothing from
 * each other stay as they were.
 *
 * Three cases keep the old order, so that a strange config never stops a
 * calculation:
 *
 *   - its own name: "PEN": "$PEN * 2" does not wait for itself. It reads
 *     what it always read, usually the input field called PEN;
 *   - a circle: A uses B and B uses A (or longer: A, B, C, A). Between the
 *     formulas of the circle the old order stays. What they use from outside
 *     the circle still comes first, and who uses them still comes after;
 *   - a formula that cannot be read (a typing error, or something that is
 *     not text). Nobody knows what it uses, so it stays after everything
 *     that came before it.
 *
 * Nothing is calculated here: SafeEngine::read() lists the variables of a
 * formula without running it, whichever engine the site uses.
 */
final class FormulaOrder
{
    /** How many orders are kept in memory: a request works with a few provas. */
    private const KEEP = 200;

    /** @var array<string, self> by the stage's formulas */
    private static array $kept = [];

    /**
     * @param list<string>                $names   every formula, in the order to calculate them
     * @param list<list<string>>          $circles the formulas that use each other in a circle, each circle in the old order
     * @param list<string>                $unreadable the formulas that cannot be read
     * @param array<string, list<string>> $uses
     */
    private function __construct(
        public readonly array $names,
        public readonly array $circles,
        public readonly array $unreadable,
        private readonly array $uses,
    ) {
    }

    /**
     * The order of "vars" or of "min_max". Their old order is the one they
     * are stored in: MySQL puts the shortest names first, then alphabetical.
     *
     * @param array<array-key, mixed> $formulas name => formula, in the old order
     */
    public static function of(array $formulas): self
    {
        // The same prova is asked for once per car.
        $key = serialize($formulas);
        if (!isset(self::$kept[$key])) {
            if (count(self::$kept) >= self::KEEP) {
                self::$kept = [];
            }
            self::$kept[$key] = self::workOut($formulas);
        }
        return self::$kept[$key];
    }

    /**
     * The order of "pontos". Their old order is alphabetical.
     *
     * @param array<array-key, mixed> $pontos name => formula, in any order
     */
    public static function ofPontos(array $pontos): self
    {
        ksort($pontos);
        return self::of($pontos);
    }

    /**
     * The formulas of the same stage that $name uses and that are ready when
     * its turn comes. Not in the list: its own name, and those it has a
     * circle with.
     *
     * @return list<string>
     */
    public function uses(string $name): array
    {
        return $this->uses[$name] ?? [];
    }

    /**
     * The circle $name is in, or null.
     *
     * @return list<string>|null
     */
    public function circleOf(string $name): ?array
    {
        foreach ($this->circles as $circle) {
            if (in_array($name, $circle, true)) {
                return $circle;
            }
        }
        return null;
    }

    private static function workOut(array $formulas): self
    {
        $names = array_map('strval', array_keys($formulas));

        // What each formula uses, among the others of its stage.
        $reads = [];
        $waitsFor = [];
        $unreadable = [];
        foreach (array_values($formulas) as $position => $formula) {
            $name = $names[$position];
            try {
                $variables = SafeEngine::read($formula)->variables;
                $reads[$name] = $waitsFor[$name] = array_values(array_intersect(array_diff($names, [$name]), $variables));
            } catch (Throwable) {
                $unreadable[] = $name;
                $reads[$name] = [];
                $waitsFor[$name] = array_slice($names, 0, $position);
            }
        }

        $circles = self::together($names, $reads);
        // The same, counting that an unreadable formula stays after those
        // before it: one of them may use it, which is a circle too.
        $groups = self::together($names, $waitsFor);
        $groupOf = [];
        foreach ($groups as $group) {
            foreach ($group as $name) {
                $groupOf[$name] = $group;
            }
        }

        // Each formula in the old order, but first those it waits for. A
        // group goes in whole, in the old order, after all that its formulas
        // wait for from outside it.
        $ordered = [];
        $place = function (string $name) use (&$place, &$ordered, $groupOf, $waitsFor): void {
            if (isset($ordered[$name])) {
                return;
            }
            $group = $groupOf[$name] ?? [$name];
            foreach ($group as $member) {
                foreach (array_diff($waitsFor[$member], $group) as $needed) {
                    $place($needed);
                }
            }
            foreach ($group as $member) {
                $ordered[$member] = true;
            }
        };
        foreach ($names as $name) {
            $place($name);
        }

        $uses = [];
        foreach ($names as $name) {
            $uses[$name] = array_values(array_diff($reads[$name], $groupOf[$name] ?? []));
        }
        return new self(array_map('strval', array_keys($ordered)), $circles, $unreadable, $uses);
    }

    /**
     * The groups of two or more names that lead to each other, following
     * the links.
     *
     * @param list<string>                $names
     * @param array<string, list<string>> $links
     * @return list<list<string>> each in the order of $names
     */
    private static function together(array $names, array $links): array
    {
        $reached = [];
        foreach ($names as $start) {
            $reached[$start] = [];
            $next = $links[$start];
            while ($next !== []) {
                $name = array_pop($next);
                if (!isset($reached[$start][$name])) {
                    $reached[$start][$name] = true;
                    array_push($next, ...$links[$name]);
                }
            }
        }
        $groups = [];
        $done = [];
        foreach ($names as $name) {
            if (isset($done[$name]) || !isset($reached[$name][$name])) {
                continue;
            }
            $group = array_values(array_filter($names, fn(string $other): bool => isset($reached[$name][$other], $reached[$other][$name])));
            $done += array_fill_keys($group, true);
            $groups[] = $group;
        }
        return $groups;
    }
}
