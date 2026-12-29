<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Formula\FormulaOrder;
use Baja\Formula\RecordingEngine;
use Baja\Formula\SafeEngine;
use Baja\Model\Input;

/**
 * One car's calculation, formula by formula, in the order the site works it
 * out: the numbers each one read and what it gave. The prova editor shows it
 * ("Conta").
 *
 * Nothing is calculated here. The car's own updateVars() and updatePontos(),
 * those of a judge's save, run with an engine that writes each formula down.
 * So these steps cannot differ from what a save gives. Only the Input in
 * memory changes; nothing is stored.
 *
 * "given" is every value a formula could have read, and "values" those it did.
 * $withValues false leaves both out, for the other cars.
 */
final class CarSteps
{
    /**
     * The "vars", then the "min_max".
     *
     * @return list<array{group: string, name: string, formula: mixed, given: array<string, mixed>, values: array<string, mixed>, result: string|int|float|null, failed: bool}>
     */
    public static function vars(Input $entry, bool $withValues = true): array
    {
        $prova = $entry->getProva();
        return self::named([
            'vars' => FormulaOrder::of((array) $prova->getParamsVars())->names,
            'min_max' => FormulaOrder::of((array) $prova->getParamsMinMax())->names,
        ], $entry->updateVars(...), $withValues);
    }

    /**
     * The "pontos". Before it, every car's vars and the prova's totals must
     * be worked out. Empty for a disqualified car, which gets no points.
     *
     * @return list<array{group: string, name: string, formula: mixed, given: array<string, mixed>, values: array<string, mixed>, result: string|int|float|null, failed: bool}>
     */
    public static function points(Input $entry, bool $withValues = true): array
    {
        if ($entry->getEquipe()->isDesclassificado()) {
            return [];
        }
        return self::named(['pontos' => FormulaOrder::ofPontos((array) $entry->getProva()->getParamsPontos())->names], $entry->updatePontos(...), $withValues);
    }

    /**
     * @param array<string, list<string>> $order the names of each group, in the order $calculate works them out
     */
    private static function named(array $order, callable $calculate, bool $withValues): array
    {
        $engine = new RecordingEngine(new SafeEngine(), $withValues);
        // Put back after: never the site's own engine in its place, which may
        // be eval(), when this is the text of a config somebody is typing.
        $before = Input::setFormulaEngine($engine);
        try {
            $calculate();
        } finally {
            Input::setFormulaEngine($before);
        }
        $steps = [];
        foreach ($order as $group => $names) {
            foreach ($names as $name) {
                $steps[] = ['group' => $group, 'name' => $name] + $engine->runs[count($steps)];
            }
        }
        return $steps;
    }
}
