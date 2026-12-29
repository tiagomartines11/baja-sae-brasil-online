<?php
declare(strict_types=1);

namespace Baja\FormulaOrderCompare;

use Baja\Formula\FormulaOrder;
use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\Posicoes\PositionStage;

/**
 * One prova, calculated twice in memory: with the order the formulas had
 * before BAJAAPP-128 and with the order they have now. Nothing is saved.
 *
 * The "before" is written out here, since the site no longer has it: vars
 * that never see each other, min_max in stored order, pontos in alphabetical
 * order. The "now" is the site's own Input::updateVars() and updatePontos().
 * Between the two, both go through the same totals and "posicoes".
 */
final class ProvaOrders
{
    /** @param iterable<Input> $inputs the prova's inputs, each with its team */
    public function __construct(private Prova $prova, private iterable $inputs)
    {
    }

    /**
     * What is calculated in another order, in words. Empty: every formula
     * has the same place and sees the same values, so nothing can change.
     *
     * @return list<string>
     */
    public function moves(): array
    {
        $moves = [];
        $vars = $this->order('vars');
        foreach ($vars->names as $name) {
            if ($vars->uses($name) !== []) {
                $moves[] = 'vars: ' . $name . ' now sees ' . self::variables($vars->uses($name));
            }
        }
        foreach (['min_max', 'pontos'] as $stage) {
            $order = $this->order($stage);
            $before = array_flip($this->names($stage));
            $now = array_flip($order->names);
            foreach ($order->names as $name) {
                $later = array_filter($order->uses($name), fn($used) => $before[$used] > $before[$name] && $now[$used] < $now[$name]);
                if ($later !== []) {
                    $moves[] = $stage . ': now ' . $name . ' after ' . implode(', ', $later);
                }
            }
        }
        return $moves;
    }

    /**
     * The circles (A uses B, B uses A), which keep the old order.
     *
     * @return list<string>
     */
    public function circles(): array
    {
        $circles = [];
        foreach (['vars', 'min_max', 'pontos'] as $stage) {
            foreach ($this->order($stage)->circles as $circle) {
                $circles[] = $stage . ': ' . self::variables($circle) . ' need each other';
            }
        }
        return $circles;
    }

    /**
     * Each formula with another value for some team.
     *
     * @return array<string, list<array{team: int, before: mixed, now: mixed}>> by "vars.X", "min_max.X", "posicoes.X" or "pontos.X"
     */
    public function changes(): array
    {
        $storedPontos = [];
        foreach ($this->inputs as $input) {
            $storedPontos[$input->getEquipeId()] = $input->getPontos();
        }
        $before = $this->calculate(self::oldVars(...), self::oldPontos(...));
        foreach ($this->inputs as $input) {
            $input->setPontos($storedPontos[$input->getEquipeId()]);
        }
        $now = $this->calculate(fn(Input $input) => $input->updateVars(), fn(Input $input) => $input->updatePontos());

        $changes = [];
        foreach ($before as $formula => $teams) {
            foreach ($teams as $team => $value) {
                if ($value !== $now[$formula][$team]) {
                    $changes[$formula][] = ['team' => $team, 'before' => $value, 'now' => $now[$formula][$team]];
                }
            }
        }
        return $changes;
    }

    /**
     * The stages of Prova::refreshVarsAndPontos(), without saving.
     *
     * @return array<string, array<int, mixed>> formula => team => value
     */
    private function calculate(callable $vars, callable $pontos): array
    {
        foreach ($this->inputs as $input) {
            // getProva() must be this very object, which gets the totals.
            $input->setProva($this->prova);
            $vars($input);
        }
        $this->prova->setTotals($this->prova->totalsOf($this->inputs));
        PositionStage::apply($this->prova, $this->inputs);

        // Where each value of the vars column comes from. When two stages
        // have the same name, the later one's value is the one kept.
        $places = [];
        foreach (['vars', 'min_max', 'posicoes'] as $stage) {
            $places = array_replace($places, array_fill_keys($this->names($stage), $stage));
        }
        $values = [];
        foreach ($this->inputs as $input) {
            $pontos($input);
            $team = (int)$input->getEquipeId();
            $worked = (array)$input->getVars();
            foreach ($places as $name => $stage) {
                $values[$stage . '.' . $name][$team] = $worked[$name] ?? null;
            }
            if (!$input->getEquipe()->isDesclassificado()) {
                $points = (array)$input->getPontos();
                foreach ($this->names('pontos') as $name) {
                    $values['pontos.' . $name][$team] = $points[$name] ?? null;
                }
            }
        }
        return $values;
    }

    /** Input::updateVars() as it was before BAJAAPP-128. */
    private static function oldVars(Input $input): void
    {
        $vars = [];
        $dados = $input->getFormulaDados();
        foreach ((array)$input->getProva()->getParamsVars() as $name => $formula) {
            $vars[$name] = Input::solveFormula($dados, $formula);
        }
        foreach ((array)$input->getProva()->getParamsMinMax() as $name => $formula) {
            $vars[$name] = Input::solveFormula(array_merge((array)$dados, $vars), $formula);
        }
        $input->setVars($vars);
    }

    /** Input::updatePontos() as it was before BAJAAPP-128. */
    private static function oldPontos(Input $input): void
    {
        if ($input->getEquipe()->isDesclassificado()) {
            return;
        }
        $vars = array_merge((array)$input->getFormulaDados(), (array)$input->getVars(), (array)$input->getProva()->getTotals());
        $formulas = (array)$input->getProva()->getParamsPontos();
        ksort($formulas);
        $pontos = [];
        foreach ($formulas as $name => $formula) {
            $pontos[$name] = Input::solveFormula($vars, $formula);
            $vars[$name] = $pontos[$name];
        }
        $input->setPontos($pontos);
    }

    private function order(string $stage): FormulaOrder
    {
        $formulas = $this->formulas($stage);
        return $stage === 'pontos' ? FormulaOrder::ofPontos($formulas) : FormulaOrder::of($formulas);
    }

    /** @return list<string> the stage's formulas, in their old order */
    private function names(string $stage): array
    {
        $formulas = $this->formulas($stage);
        if ($stage === 'pontos') {
            ksort($formulas);
        }
        return array_map('strval', array_keys($formulas));
    }

    /** @return array<array-key, mixed> */
    private function formulas(string $stage): array
    {
        $params = $this->prova->getParams();
        return is_object($params) ? (array)($params->$stage ?? []) : [];
    }

    /** @param list<string> $names */
    private static function variables(array $names): string
    {
        return implode(', ', array_map(fn($name) => '$' . $name, $names));
    }
}
