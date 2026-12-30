<?php

namespace Baja\Model;

use Baja\Formula\VariableName;
use Baja\Evento\HeldByItsEvent;
use Baja\Model\Base\Prova as BaseProva;
use Baja\Model\JSON\Field;
use Baja\Model\Map\ProvaTableMap;
use Baja\Notas\Recalculations;
use Baja\Posicoes\DerivedEntries;
use Baja\Posicoes\PositionStage;
use Baja\Repeat\ExpandedInputs;
use Baja\Repeat\InputGroups;
use DateTime;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Propel;

/**
 * Skeleton subclass for representing a row from the 'prova' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 */
class Prova extends BaseProva
{
    use HeldByItsEvent;


    /**
     * @return object
     */
    public function getParams()
    {
        return json_decode(parent::getParams() ?? '');
    }

    /**
     * @param object $v
     * @return $this|Prova
     */
    public function setParams($v)
    {
        return parent::setParams(json_encode($v));
    }

    /**
     * @return object
     */
    public function getTotals()
    {
        return json_decode(parent::getTotals() ?? '');
    }

    /**
     * @param string $v
     * @return $this|Prova
     */
    public function setTotals($v)
    {
        return parent::setTotals($v !== null ? json_encode($v) : null);
    }

    public function getParamsVars() {
        return $this->getParams()->vars ?? null;
    }

    public function getParamsMinMax() {
        return $this->getParams()->min_max ?? null;
    }

    /**
     * The fields the judges fill in, with the repeated groups written out
     * (BAJAAPP-103, Baja\Repeat\InputGroups).
     *
     * @return Field[]
     */
    public function getParamsInputs() {
        $ret = [];
        $expanded = $this->getExpandedInputs();
        foreach ($expanded->inputs as $i){
            $f = new Field($i->code, $i->name, $i->pass ?? null, $i->xor ?? null, $i->sensitive ?? null);
            $f->setRepetition($expanded->repetitionOf((string)$i->code));
            if ($i->type == "enum") {
                $f->setEnum($i->options, $i->multiple ?? null);
            } else if ($i->type == "enum-assoc") {
                $f->setEnumAssoc($i->options, $i->multiple ?? null);
            } else if ($i->type == "time") {
                $f->setTime();
            } else {
                $f->setNumber($i->precision ?? null, $i->negative ?? null);
            }
            $ret[]= $f;
        }
        return $ret;
    }

    /** "inputs" with the repeated groups written out; see Baja\Repeat\InputGroups. */
    public function getExpandedInputs(): ExpandedInputs {
        return InputGroups::expand($this->getParams()->inputs ?? []);
    }

    public function getParamsPontos() {
        return $this->getParams()->pontos ?? null;
    }

    /**
     * Works out the points of every car, and those of the provas that take a
     * position from this one ("posicoes"), and comes back when they are
     * stored. For a request that shows the new points. Only one process at a
     * time works a prova out: this waits for it, up to 10 seconds
     * (Baja\Notas\Recalculations).
     *
     * A judge's save does not call this: it asks for a recalculation and
     * goes on (Recalculations::request() and afterAnswer()).
     *
     * @return bool false when it gave up waiting: the points come later
     */
    public function refreshVarsAndPontos(): bool {
        $done = Recalculations::runAndWait((string)$this->getEventoId(), (string)$this->getProvaId());
        $this->reload();
        return $done;
    }

    /**
     * The calculation itself, of this prova only. Call it holding the
     * prova's recalculation lock: two at the same time can leave a car with
     * points from an older picture. Only Baja\Notas\Recalculations and the
     * lap counting's ScorePublisher do.
     */
    public function workOutPoints(): void {
        // The points read the totals through each score's "own" prova. That
        // must be this very object: updateTotals() sets them on it. Propel
        // finds it in its memory, which may have been cleared since this
        // object was loaded.
        ProvaTableMap::addInstanceToPool($this);
        // A prova made only of "posicoes" (Compliance) makes its own entries.
        DerivedEntries::create($this);
        #$inputs = InputQuery::create()->filterByEventoId($this->getEventoId())->findByProvaId($this->getProvaId());
        #Ajuste para desclassificadas
        $inputs = InputQuery::create()->filterByEventoId($this->getEventoId())->joinEquipe()->findByProvaId($this->getProvaId());
        foreach ($inputs as $i) {
            $i->updateVars();
            $i->save();
        }
        $this->setModificado(new DateTime("now"));
        $this->updateTotals();
        PositionStage::apply($this, $inputs);
        foreach ($inputs as $i) {
            $i->updatePontos();
            $i->save();
        }
    }

    public function getType() {
        return !empty($this->getParams()->type) ? $this->getParams()->type : 'normal';
    }

    /**
     * A prova where every save adds an entry to the car's list
     * (juiz/rolling_entry.php): any type that is not one of the others, as
     * juiz/index.php decides which page to open.
     */
    public function isRolling(): bool {
        return !in_array($this->getType(), ['normal', 'tournament', 'laps'], true);
    }

    public function getFullCode() {
        return $this->getEventoId().'_'.$this->getProvaId();
    }

    /**
     * Works out the prova's totals and saves them. The "pontos" formulas of
     * every team can then use them. For each variable X in "min_max", over
     * the event's teams that are not disqualified:
     *
     *   $Xmax    the highest X, leaving out null and 9999
     *   $Xmin    the lowest X, leaving out null and 0
     *   $Xcom    0.5 * (1 - (teams whose X is not 9999) / (teams whose X is not null))
     *   $Xcount  how many teams have a value
     *   $Xsum    the sum of the values (0 when no team has one)
     *   $Xavg    the average of the values (null when no team has one)
     *
     * For the last three (BAJAAPP-65), "a value" is any X that is not null
     * and not the 9999 "no valid result" marker, the same ones $Xmax looks
     * at; 0 is a value. A min_max formula that gives null for the teams that
     * don't qualify makes them conditional: with "FIN": "$T < 9999 ? 1 : null",
     * $FINcount is the number of finishers and $FINsum a SUMIF.
     *
     * A "min_max" whose name is not a variable's (VariableName) gets no
     * totals, and the log says so. The others are worked out as usual.
     */
    public function updateTotals()
    {
        $con = Propel::getWriteConnection("resultados");
        #$sql = "SELECT JSON_OBJECT(" . implode(",", $varsQuery) . ") as v FROM input WHERE prova_id = :id AND evento_id = :ev";
        #Ajuste para desclassificadas
        $sql = $this->totalsSelect() . " FROM input INNER JOIN equipe ON equipe.equipe_id=input.equipe_id AND equipe.evento_id=input.evento_id WHERE equipe.desclassificado=0 AND prova_id = :id AND input.evento_id = :ev";
        $stmt = $con->prepare($sql);
        $stmt->execute(array(':id' => $this->getProvaId(), ':ev' => $this->getEventoId()));

        $this->setTotals(self::readTotals($stmt->fetch()[0] ?? ''));
        $this->save();
    }

    /**
     * The totals these inputs would give, with the vars they have in memory.
     * Nothing is saved: it is for tools that only compare. MySQL works them
     * out, with the same expressions as updateTotals().
     *
     * @param iterable<Input> $inputs the prova's inputs, each with its team
     */
    public function totalsOf(iterable $inputs): object
    {
        $vars = [];
        foreach ($inputs as $input) {
            if (!$input->getEquipe()->isDesclassificado()) {
                $vars[] = $input->getVars();
            }
        }
        $stmt = Propel::getReadConnection("resultados")->prepare($this->totalsSelect() . " FROM JSON_TABLE(:teams, '$[*]' COLUMNS (vars JSON PATH '$')) AS team");
        $stmt->execute([':teams' => json_encode($vars)]);
        return self::readTotals($stmt->fetch()[0] ?? '');
    }

    /** "SELECT JSON_OBJECT(...)": every total, over the rows of a table with a column "vars". */
    private function totalsSelect(): string
    {
        $varsQuery = [];
        $leftOut = [];
        foreach (array_keys((array)$this->getParamsMinMax()) as $var) {
            if (!VariableName::isValid((string)$var)) {
                $leftOut[] = (string)$var;
                continue;
            }
            // The team's X, or NULL when it has no value (null, or 9999).
            $value = "IF(vars->>'$.$var'='null' OR vars->>'$.$var'='9999', NULL, vars->'$.$var')";
            $varsQuery[] = "
            '{$var}max', MAX($value),
            '{$var}min', MIN(IF(vars->>'$.$var'='null' OR vars->>'$.$var'='0', NULL, vars->'$.$var')),
            '{$var}com', (0.5 * (1 - SUM(IF(vars->>'$.$var'='9999', NULL, 1))/SUM(IF(vars->>'$.$var'='null', NULL, 1)))),
            '{$var}count', COUNT($value),
            '{$var}sum', COALESCE(SUM($value), 0),
            '{$var}avg', AVG($value)
            ";
        }

        if ($leftOut !== []) {
            // As JSON, so that a name with a line break stays on one line.
            error_log('Prova ' . $this->getFullCode() . ': no totals for these min_max, whose names are not valid: '
                . json_encode($leftOut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return "SELECT JSON_OBJECT(" . implode(",", $varsQuery) . ") as v";
    }

    private static function readTotals(string $json): object
    {
        $varsMinMax = json_decode($json) ?? (object)[];
        foreach ($varsMinMax as &$v) {
            if (is_numeric($v)) $v = doubleval($v);
            else if ($v === "null") $v = null;
        }

        return $varsMinMax;
    }
}
