<?php

namespace Baja\Model;

use Baja\Formula\FormulaEngine;
use Baja\Formula\FormulaEngines;
use Baja\Formula\FormulaOrder;
use Baja\Evento\HeldByItsEvent;
use Baja\Model\Base\Input as BaseInput;
use Propel\Runtime\Exception\PropelException;
use Throwable;

/**
 * Skeleton subclass for representing a row from the 'input' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 */
class Input extends BaseInput
{
    use HeldByItsEvent;

    /**
     * @return object
     */
    public function getDados()
    {
        return json_decode(parent::getDados() ?? '');
    }

    /**
     * @param object|array $v
     * @return $this|Input
     */
    public function setDados($v)
    {
        return parent::setDados(json_encode($v));
    }

    /**
     * @return object
     */
    public function getVars()
    {
        return json_decode(parent::getVars() ?? '');
    }

    /**
     * @param object|array $v
     * @return $this|Input
     */
    public function setPontos($v)
    {
        return parent::setPontos(json_encode($v));
    }

    /**
     * @return object
     */
    public function getPontos()
    {
        return json_decode(parent::getPontos() ?? '');
    }

    /**
     * @param object|array $v
     * @return $this|Input
     */
    public function setVars($v)
    {
        return parent::setVars(json_encode($v));
    }


    /**
     * The dados as the prova's formulas see them: with the lists of the
     * repeated groups added ($T_lista, BAJAAPP-103, Baja\Repeat\InputGroups).
     * For a prova without repeated groups, the dados exactly as stored.
     */
    public function getFormulaDados() {
        $dados = $this->getDados();
        $lists = $this->getProva()->getExpandedInputs()->listVariables($dados);
        return $lists === [] ? $dados : array_merge((array)$dados, $lists);
    }

    /**
     * Works out the "vars" and then the "min_max". Inside each of the two, a
     * formula that uses another one comes after it (BAJAAPP-128,
     * Baja\Formula\FormulaOrder). A var sees the input fields and the vars it
     * uses; a min_max sees the input fields, every var, and the min_max
     * already worked out.
     */
    public function updateVars() {
        $dados = $this->getFormulaDados();
        $varFormulas = (array)$this->getProva()->getParamsVars();
        $minMaxFormulas = (array)$this->getProva()->getParamsMinMax();

        $vars = [];
        $order = FormulaOrder::of($varFormulas);
        foreach ($order->names as $v) {
            $used = array_intersect_key($vars, array_flip($order->uses($v)));
            $vars[$v] = self::solveFormula($used === [] ? $dados : array_merge((array)$dados, $used), $varFormulas[$v]);
        }
        foreach (FormulaOrder::of($minMaxFormulas)->names as $v) {
            $vars[$v] = self::solveFormula(array_merge((array)$dados, $vars), $minMaxFormulas[$v]);
        }
        // Kept in the config's order, not in the order they were worked out.
        $this->setVars(array_replace(array_fill_keys(array_keys($varFormulas + $minMaxFormulas), null), $vars));
    }

    public function updatePontos() {
        try {
            #$prova = $this->getProva();
            #$dados = $this->getDados();
            #$vars = $this->getVars();
            #$varsMinMax = $prova->getTotals();

            #$vars = array_merge((array)$dados, (array)$vars, (array)$varsMinMax);

            #$pontos = (array)$prova->getParamsPontos();
            #ksort($pontos);
            #$pts = [];
            #foreach ($pontos as $p => $formula) {
                #$pts[$p] = self::solveFormula($vars, $formula);
                #$vars[$p] = $pts[$p];
            #}
            #$this->setPontos($pts);

            #Ajuste para desclassificadas
            if (!$this->getEquipe()->isDesclassificado()) {
            
                $prova = $this->getProva();
                $dados = $this->getFormulaDados();
                $vars = $this->getVars();
                $varsMinMax = $prova->getTotals();

                $vars = array_merge((array)$dados, (array)$vars, (array)$varsMinMax);

                $pontos = (array)$prova->getParamsPontos();
                ksort($pontos);
                // Each one after those it uses (BAJAAPP-128), but kept in
                // alphabetical order: the notification "Pontuação Publicada"
                // shows the first one.
                $pts = array_fill_keys(array_keys($pontos), null);
                foreach (FormulaOrder::ofPontos($pontos)->names as $p) {
                    $pts[$p] = self::solveFormula($vars, $pontos[$p]);
                    $vars[$p] = $pts[$p];
                }
                $this->setPontos($pts);
            }
        } catch (PropelException $e) {
            return;
        }
    }

    /**
     * Told about every Throwable a formula raises, just before solveFormula()
     * turns it into null. Null by default, and the pages never set it, so for
     * them nothing changes. scripts/check-results-configs.php sets it to list
     * the broken formulas (see Baja\ResultsCheck\FormulaErrors).
     *
     * @var null|callable(Throwable, mixed): void  the error, and the formula as given
     */
    private static $formulaErrorListener = null;

    /** Sets (or, with null, removes) the listener above. */
    public static function setFormulaErrorListener(?callable $listener): void
    {
        self::$formulaErrorListener = $listener;
    }

    /**
     * The engine that works the formulas out (Baja\Formula\FormulaEngines,
     * from the FORMULA_ENGINE setting), made on first use.
     */
    private static ?FormulaEngine $formulaEngine = null;

    /**
     * Sets the engine (or, with null, goes back to the configured one).
     * For the corpus comparison, the config editors and the tests; the pages
     * never call it.
     *
     * @return ?FormulaEngine the one it had, for whoever has to put it back
     */
    public static function setFormulaEngine(?FormulaEngine $engine): ?FormulaEngine
    {
        $before = self::$formulaEngine;
        self::$formulaEngine = $engine;
        return $before;
    }

    public static function solveFormula($vars, $formula) {
        // Rede de segurança: uma fórmula malformada não deve derrubar a página
        // inteira. Em PHP 8 usar "+" para concatenar strings ('<b>'+X) é um
        // TypeError fatal (no PHP 7 a string era coagida a 0 silenciosamente).
        // Fórmulas assim devem ser corrigidas na origem (usar "." em vez de "+");
        // aqui apenas degradamos para null em vez de derrubar a página — o mesmo
        // que o "@" fazia no PHP 7 para erros não fatais.
        try {
            self::$formulaEngine ??= FormulaEngines::configured();
            return self::$formulaEngine->evaluate($vars, $formula);
        } catch (Throwable $e) {
            if (self::$formulaErrorListener !== null) {
                (self::$formulaErrorListener)($e, $formula);
            }
            return null;
        }
    }
}
