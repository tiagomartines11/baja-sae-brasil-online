<?php
declare(strict_types=1);

namespace Baja\ResultsCheck;

use Baja\Contagem\Engine\PublishedValues;
use Baja\Formula\FormulaOrder;
use Baja\Formula\SafeEngine;
use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\Repeat\InputGroups;
use Baja\Results\ResultsConfig;
use Baja\Results\TeamInput;
use Throwable;

/**
 * Variables a formula reads that nothing gives it: almost always a typo
 * ($ACEmin for $ACE_MIN), and the cell or point silently uses null.
 *
 * Each formula is read by SafeEngine's parser, which lists its variables
 * without running it (Formula\Syntax\ParsedFormula). A variable is known
 * when, at that place in the config, some team has it:
 *
 *   resultado  the team's own (NUM, EQUIPE...; docs/results-rules.md R7),
 *              anything its inputs give (dados, each run's fields, vars,
 *              pontos), anything its provas' configs name (declaredBy(): a
 *              penalty prova nobody got a penalty in has no input row, yet
 *              $PENPTS is no typo), and the columns to the left (R1); the
 *              tiebreak also sees every column
 *   prova      vars: the input fields (declared, or in some team's dados);
 *              min_max: those and the vars; posicoes (valor, desempate):
 *              those and the min_max; pontos: those, the min_max
 *              variables, the prova's totals ($Xmax, $Xmin, $Xcom, $Xcount,
 *              $Xsum, $Xavg) and the posicoes names (BAJAAPP-102). And, in
 *              vars, min_max and pontos, the others of the same group: a
 *              formula is worked out after those it uses (BAJAAPP-128,
 *              Formula\FormulaOrder), but for its own name, a circle
 *              ($A uses $B, $B uses $A) and a formula that cannot be read
 *
 * A variable that exists only LATER (a column further right, a formula of
 * the same circle, a total in a var) is said to be so: it is still empty
 * when this formula runs. A formula the parser cannot read is left out;
 * its error is reported already.
 */
final class UnknownVariables
{
    /**
     * @param list<TeamInput>     $inputs
     * @param array<string, true> $declared what the resultado's provas' configs name (declaredBy())
     * @return list<Finding>
     */
    public static function ofResultado(object $colunas, array $inputs, array $declared = []): array
    {
        if ($inputs === [] && $declared === []) {
            return [];  // nothing to tell a variable from a typo
        }
        $base = self::givenToResultado($inputs, $declared);
        $findings = [];
        foreach (self::placesOfResultado($colunas) as [$slot, $columns, $later]) {
            array_push($findings, ...self::findings($slot, $base + array_fill_keys(array_keys($columns), true), $later));
        }
        return $findings;
    }

    /**
     * What every formula of a resultado can read, before any column: the
     * team's own, and whatever its provas give.
     *
     * @param list<TeamInput>     $inputs
     * @param array<string, true> $declared as in ofResultado()
     * @return array<string, true>
     */
    public static function givenToResultado(array $inputs, array $declared): array
    {
        $base = ['TEAM_ID' => true, 'NUM' => true, 'EQUIPE' => true, 'ESCOLA' => true, 'ESTADO' => true, 'DESCLASSIFICADO' => true] + $declared;
        foreach ($inputs as $input) {
            $base += self::keys($input->dados) + self::keys($input->vars) + self::keys($input->pontos);
            foreach (self::runs($input->dados) as $run) {
                $base += self::keys($run);
            }
        }
        unset($base['entries']);
        return $base;
    }

    /**
     * Every formula of a resultado, with the columns it can read, and those
     * still empty there. A column comes over whatever has the same name, and
     * of two columns with one name the last one counts.
     *
     * @return list<array{FormulaSlot, array<string, int|string>, array<string, array<string, mixed>>}>
     *         the place; name => the column's index in the JSON; name => why it is empty
     */
    public static function placesOfResultado(object $colunas): array
    {
        $config = ResultsConfig::fromColunas($colunas);
        // The columns' keys, by their position in the JSON (FormulaSlot's path).
        $columns = [];
        foreach (array_keys((array)($colunas->colunas ?? null)) as $position => $index) {
            $columns[$index] = (string)$config->columns[$position]->key();
        }

        $places = [];
        foreach (FormulaSlot::ofResultado($colunas) as $slot) {
            $known = [];
            $later = [];
            $seen = false;
            foreach ($columns as $index => $key) {
                $seen = $seen || ($slot->path[0] === 'colunas' && $slot->path[1] === $index);
                if ($seen) {
                    $later[$key] = ['reason' => 'column'];
                } else {
                    $known[$key] = $index;
                }
            }
            $places[] = [$slot, $known, $later];
        }
        return $places;
    }

    /**
     * Every name a prova's config gives its teams: its input fields, vars,
     * min_max (and the totals made from them), pontos, and stored totals.
     *
     * @return array<string, true>
     */
    public static function declaredBy(Prova $prova): array
    {
        $params = $prova->getParams();
        if (!is_object($params)) {
            return [];
        }
        $names = self::inputFields($params, false) + self::keys($params->vars ?? null) + self::keys($params->pontos ?? null)
            + self::keys($params->posicoes ?? null) + self::keys($prova->getTotals()) + self::systemFields($prova->getType());
        foreach (array_keys(self::keys($params->min_max ?? null)) as $variable) {
            $names[$variable] = true;
            foreach (['max', 'min', 'com', 'count', 'sum', 'avg'] as $total) {
                $names[$variable . $total] = true;
            }
        }
        return $names;
    }

    /**
     * @param iterable<Input> $inputs
     * @return list<Finding>
     */
    public static function ofProva(Prova $prova, iterable $inputs): array
    {
        $findings = [];
        foreach (self::placesOfProva($prova, $inputs) as [$slot, $known, $later]) {
            array_push($findings, ...self::findings($slot, $known, $later));
        }
        return $findings;
    }

    /**
     * The names each formula of a prova can use, for whoever is writing it:
     * the same this check calls known.
     *
     * @param iterable<Input> $inputs
     * @return list<array{path: list<string|int>, names: list<string>}> in the order of the config
     */
    public static function namesInProva(Prova $prova, iterable $inputs): array
    {
        return array_map(
            static fn(array $place): array => ['path' => $place[0]->path, 'names' => array_map('strval', array_keys($place[1]))],
            self::placesOfProva($prova, $inputs),
        );
    }

    /**
     * What each formula of a prova reads, and who gives it there: ['inputs']
     * for a field, or the formula, as ['min_max', 'ACE'] for $ACE and for
     * $ACEmax. The same name can be one thing in one formula and another in
     * the next. What nothing gives is left out, and so is a formula that
     * cannot be read.
     *
     * @param iterable<Input> $inputs
     * @return list<array{path: list<string|int>, reads: array<string, list<string>>}>
     */
    public static function readsInProva(Prova $prova, iterable $inputs): array
    {
        $formulas = [];
        foreach (self::placesOfProva($prova, $inputs) as [$slot, , , $givers]) {
            try {
                $formulas[] = ['path' => $slot->path, 'reads' => array_intersect_key($givers, array_flip(SafeEngine::read($slot->formula)->variables))];
            } catch (Throwable) {
                continue;
            }
        }
        return $formulas;
    }

    /**
     * Every formula of a prova, with what is known where it is, what is
     * still empty there, with the reason, and who gives what is known.
     *
     * @param iterable<Input> $inputs
     * @return list<array{FormulaSlot, array<string, true>, array<string, string>, array<string, list<string>>}>
     */
    private static function placesOfProva(Prova $prova, iterable $inputs): array
    {
        $params = $prova->getParams();
        if (!is_object($params)) {
            return [];
        }
        $fields = self::inputFields($params, true) + self::systemFields($prova->getType());
        foreach ($inputs as $input) {
            $fields += self::keys($input->getDados());
        }
        $vars = self::keys($params->vars ?? null);
        $minMax = self::keys($params->min_max ?? null);
        $totals = self::keys($prova->getTotals());
        $totalOf = [];
        foreach (array_keys($minMax) as $variable) {
            foreach (['max', 'min', 'com', 'count', 'sum', 'avg'] as $total) {
                $totals[$variable . $total] = true;
                $totalOf[$variable . $total] = ['min_max', (string)$variable];
            }
        }
        $positions = self::keys($params->posicoes ?? null);
        // As Input::updateVars() and updatePontos() work them out.
        $orders = [
            'vars' => FormulaOrder::of((array)($params->vars ?? [])),
            'min_max' => FormulaOrder::of((array)($params->min_max ?? [])),
            'pontos' => FormulaOrder::ofPontos((array)($params->pontos ?? [])),
        ];

        // With the same name twice, the later stage is the one a formula reads:
        // Input merges them in this order.
        $givenBy = static fn(string $stage, array $names): array => array_combine(array_keys($names), array_map(static fn(string|int $name): array => [$stage, (string)$name], array_keys($names)));
        $givers = ['vars' => array_fill_keys(array_keys($fields), ['inputs'])];
        $givers['min_max'] = array_replace($givers['vars'], $givenBy('vars', $vars));
        $givers['posicoes'] = array_replace($givers['min_max'], $givenBy('min_max', $minMax));
        $givers['pontos'] = array_replace($givers['posicoes'], $givenBy('posicoes', $positions), $totalOf);

        $places = [];
        foreach (FormulaSlot::ofProva($params) as $slot) {
            [$group, $name] = $slot->path;
            $known = match ($group) {
                'vars' => $fields,
                'min_max' => $fields + $vars,
                'posicoes' => $fields + $vars + $minMax,
                default => $fields + $vars + $minMax + $totals + $positions,
            };
            $ready = [];
            if ($group === 'posicoes') {
                $later = array_fill_keys(array_keys($totals + $positions), ['reason' => 'total']);
            } else {
                [$ready, $later] = self::sameGroup($orders[$group], $group, (string)$name);
                $known += $ready;
                if ($group === 'vars') {
                    $later += array_fill_keys(array_keys($minMax), ['reason' => 'min_max']);
                }
            }
            $places[] = [$slot, $known, $later, array_replace($givers[$group], $givenBy($group, $ready))];
        }
        return $places;
    }

    /**
     * The other formulas of the same group, for the formula $name: those it
     * can use, and those still empty when it runs, with why (whyEmpty()).
     *
     * @return array{array<string, true>, array<string, array<string, mixed>>}
     */
    private static function sameGroup(FormulaOrder $order, string $group, string $name): array
    {
        // A var is given the vars it uses. The others are given all that was
        // worked out before them.
        $ready = $group === 'vars'
            ? $order->uses($name)
            : array_slice($order->names, 0, (int)array_search($name, $order->names, true));
        $circle = $order->circleOf($name) ?? [];
        $later = [];
        foreach (array_diff($order->names, $ready) as $other) {
            $later[$other] = match (true) {
                $other === $name => ['reason' => 'itself'],
                in_array($other, $circle, true) => ['reason' => 'circle', 'circle' => $circle],
                default => ['reason' => 'unreadable', 'group' => $group],
            };
        }
        return [array_fill_keys($ready, true), $later];
    }

    /**
     * @param array<string, true> $known
     * @param array<string, array<string, mixed>> $later why each is still empty here
     * @return list<Finding>
     */
    private static function findings(FormulaSlot $slot, array $known, array $later): array
    {
        try {
            $variables = SafeEngine::read($slot->formula)->variables;
        } catch (Throwable) {
            return [];
        }
        $findings = [];
        foreach ($variables as $variable) {
            if (isset($known[$variable])) {
                continue;
            }
            $facts = ['variable' => $variable] + ($later[$variable] ?? ['reason' => 'unknown', 'similar' => self::similar($variable, $known), 'closest' => self::closest($variable, $known)]);
            $findings[] = new Finding(Finding::UNKNOWN_VARIABLE, $slot->where, '$' . $variable . ' ' . self::whyEmpty($facts), $slot->formula, slot: $slot, facts: $facts);
        }
        return $findings;
    }

    /** @param array<string, mixed> $facts */
    private static function whyEmpty(array $facts): string
    {
        $names = static fn(array $list): string => implode(', ', array_map(static fn(string $name): string => '$' . $name, $list));
        return match ($facts['reason']) {
            'column' => 'is a column at or to the right of this one: columns are worked out left to right, so here it is still empty',
            'total' => 'is a Total or a posicoes: a posicoes formula only sees the input fields, the vars and the min_max, so here it is empty',
            'min_max' => 'is a min_max: they are worked out after the vars, so here it is empty',
            'itself' => 'is this formula itself: it has no value yet while it is worked out, so here it is empty',
            'circle' => 'and this formula need each other (' . $names($facts['circle']) . ' go round in a circle), so neither can be first, and here it is empty',
            'unreadable' => 'is worked out after this one: a ' . $facts['group'] . ' formula that cannot be read keeps its old place, since nothing is known about what it uses, so here it is empty',
            'unknown' => 'is given by nothing here, so it is empty for every team'
                . ($facts['similar'] === [] ? '' : ' (there is ' . $names($facts['similar']) . '; names care about case)'),
        };
    }

    /** @return list<string> the known names that differ from $variable only in case */
    private static function similar(string $variable, array $known): array
    {
        return array_values(array_filter(array_map('strval', array_keys($known)), static fn(string $name): bool => strcasecmp($name, $variable) === 0));
    }

    /**
     * The known name that was probably meant: the only one with the fewest
     * letters to change, which must be few. $VELL is $VEL; but $T_7, with $T_1
     * to $T_6, could be any of them, and so is none.
     */
    private static function closest(string $variable, array $known): ?string
    {
        $closest = null;
        $fewest = min(max(1, intdiv(strlen($variable), 3)), strlen($variable) - 1) + 1;
        foreach (array_map('strval', array_keys($known)) as $name) {
            $changes = levenshtein(strtolower($variable), strtolower($name));
            if ($changes < $fewest) {
                [$closest, $fewest] = [$name, $changes];
            } elseif ($changes === $fewest) {
                $closest = null;
            }
        }
        return $closest;
    }

    /**
     * Fields the site writes into a team's dados itself: a rolling prova's
     * entry time (juiz/save_rolling_entry.php), and what lap counting
     * publishes (Contagem\Engine\PublishedValues).
     *
     * @return array<string, true>
     */
    private static function systemFields(string $type): array
    {
        return match ($type) {
            'rolling' => ['ts' => true],
            'laps' => [PublishedValues::VOLTAS => true, PublishedValues::LAST => true, PublishedValues::BEST => true],
            default => [],
        };
    }

    /**
     * The codes of a prova's "inputs", with the repeated groups written out
     * (T_1 ... T_6), and, with $withLists, the lists of those groups
     * ($T_lista; see Repeat\InputGroups). The lists are for the prova's own
     * formulas only: a resultado sees the stored dados, which have no list.
     *
     * @return array<string, true>
     */
    private static function inputFields(object $params, bool $withLists): array
    {
        $fields = [];
        $expanded = InputGroups::expand($params->inputs ?? []);
        foreach ($expanded->inputs as $field) {
            if (is_object($field) && isset($field->code) && is_scalar($field->code)) {
                $fields[(string)$field->code] = true;
            }
        }
        foreach ($withLists ? array_keys($expanded->listVariables(null)) : [] as $list) {
            $fields[$list] = true;
        }
        return $fields;
    }

    /** @return array<string, true> the names of an object's or array's fields */
    private static function keys(mixed $value): array
    {
        if (!is_array($value) && !is_object($value)) {
            return [];
        }
        return array_fill_keys(array_map('strval', array_keys((array)$value)), true);
    }

    /** @return list<mixed> the runs of a dados with "entries" (a list or an object, R8) */
    private static function runs(mixed $dados): array
    {
        $entries = is_object($dados) ? ($dados->entries ?? null) : null;
        return is_array($entries) || is_object($entries) ? array_values((array)$entries) : [];
    }
}
