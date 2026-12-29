<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\ResultsCheck\UnknownVariables;

/**
 * What each formula of a prova gives, over all its cars: "38 carros: de 0 a
 * 30, 2 sem valor, 1 com erro". For whoever is writing it: a formula can be
 * written right and still be wrong.
 *
 * Two results are almost always a mistake, and are listed apart:
 *
 *   unearned  a car with nothing in what is compared gets points. To PHP an
 *             empty value is smaller than any time, so "$T <= $Tmin ? 100 : 0"
 *             gives 100 to a car that did not run. Only for the points, and
 *             only when all the values of "min_max" that the formula reads
 *             are empty: a car without penalties has no mistake in it.
 *   negative  points below zero. Right for a penalty, wrong for the rest.
 */
final class FormulaResults
{
    /** Different texts that are listed; one more says that there are others. */
    private const MOST_TEXTS = 4;

    /**
     * @param array<int, Input> $entries by car
     * @param array<int, list<array{group: string, name: string, result: string|int|float|null, failed: bool}>> $steps CarSteps' of each car
     * @return array<string, array<string, mixed>> schema ConfigFormulaResults, by "group/name"
     */
    public static function of(Prova $prova, array $entries, array $steps): array
    {
        $compared = self::comparedBy($prova, $entries);
        $all = [];
        foreach ($steps as $car => $own) {
            $values = array_column(array_filter($own, static fn(array $step): bool => $step['group'] === 'min_max'), 'result', 'name');
            foreach ($own as $step) {
                $key = $step['group'] . '/' . $step['name'];
                $all[$key] ??= ['cars' => 0, 'lowest' => null, 'highest' => null, 'texts' => [], 'empty' => [], 'failed' => [], 'unearned' => [], 'negative' => []];
                $of = &$all[$key];
                $result = $step['result'];
                $of['cars']++;
                if ($step['failed']) {
                    $of['failed'][] = $car;
                } elseif ($result === null || $result === '') {
                    $of['empty'][] = $car;
                } elseif (!is_numeric($result)) {
                    if (count($of['texts']) < self::MOST_TEXTS && !in_array($result, $of['texts'], true)) {
                        $of['texts'][] = $result;
                    }
                } else {
                    $number = $result + 0;
                    $of['lowest'] = min($of['lowest'] ?? $number, $number);
                    $of['highest'] = max($of['highest'] ?? $number, $number);
                    if ($step['group'] === 'pontos') {
                        $read = array_intersect_key($values, $compared[$key] ?? []);
                        if ($number < 0) {
                            $of['negative'][] = $car;
                        } elseif ($number > 0 && $read !== [] && array_filter($read, static fn(mixed $value): bool => $value !== null) === []) {
                            $of['unearned'][] = $car;
                        }
                    }
                }
                unset($of);
            }
        }
        return $all;
    }

    /** @return array<string, array<string, true>> for each formula of the points, the names of "min_max" it reads: ACE, also for $ACEmin */
    private static function comparedBy(Prova $prova, array $entries): array
    {
        $compared = [];
        foreach (UnknownVariables::readsInProva($prova, $entries) as ['path' => $path, 'reads' => $reads]) {
            foreach ($reads as $giver) {
                if ($path[0] === 'pontos' && $giver[0] === 'min_max') {
                    $compared[implode('/', $path)][$giver[1]] = true;
                }
            }
        }
        return $compared;
    }
}
