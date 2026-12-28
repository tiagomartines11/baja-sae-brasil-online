<?php
declare(strict_types=1);

namespace Baja\ResultsCheck;

/**
 * One problem the check found in one resultado or prova.
 *
 *   problem  what kind of problem: one of the constants below, which are
 *            also the headings of the report
 *   where    which part of the config: 'column "Pontos" val', 'pos'
 *   detail   what is wrong: the error message, or an explanation
 *   formula  the formula, when the problem is in one
 *   teams    how many teams it hits, out of ofTeams (formula errors only)
 *   slot     where the formula is, so that a fix can be put back
 *   facts    what "detail" says, in parts, for whoever says it in other words
 *            (Configuracao\Messages, in Portuguese for the editors)
 */
final class Finding
{
    /**
     * PHP itself died while checking it (see IsolatedCheck): in production
     * the same formula kills the results page, or the judge's save.
     */
    public const FATAL = 'FATAL ERROR: PHP dies';
    public const FORMULA_ERROR = 'Formula raises an error';
    public const RANKING = 'Ranking config';
    /** A prova's "posicoes" (Posicoes\PosicoesRules): unknown resultado, cycle, spoilers. */
    public const POSITIONS = 'Positions config';
    public const EMPTY_COLUMN = 'Column empty for every team';
    /**
     * A repeated group or column (BAJAAPP-103) that prova.php or
     * resultado.php would refuse to save: a bad "repetir", an empty or
     * nested group, a code that collides once expanded.
     */
    public const REPEATED = 'Repeated group config';
    /** A variable the formula reads that nothing gives it there (UnknownVariables). */
    public const UNKNOWN_VARIABLE = 'Unknown variables';
    /** max() or min() of a list that can be empty for some team (EmptyMinMax). */
    public const EMPTY_MIN_MAX = 'max()/min() of a list that can be empty';

    public function __construct(
        public readonly string $problem,
        public readonly string $where,
        public readonly string $detail,
        public readonly mixed $formula = null,
        public readonly ?int $teams = null,
        public readonly ?int $ofTeams = null,
        public readonly ?FormulaSlot $slot = null,
        /** @var array<string, mixed> */
        public readonly array $facts = [],
    ) {
    }
}
