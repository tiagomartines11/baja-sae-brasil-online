<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Model\User;

/** How a change of the allocation is made (BAJAAPP-119): who makes it and why, and whether the people are told in the same step. */
final class Mudanca
{
    /**
     * @param string $motivo      why. Required when something has to be confirmed, and welcome for an extra place. The page may offer a few ready ones
     * @param bool $mesmoAssim    HR read what "confirmar" says, and does it all the same
     * @param bool $avisar        sends the new version to the people it touched, in the same step. Needs voluntario.approve
     * @param int[] $semAvisar    candidatura_ids to change without telling them, with $avisar
     * @param array<int, string|false> $trabalhouAte candidatura_id => until when they worked on the place they leave, "HH:MM", or false: they did not. Only for a place that has started
     * @param bool $ensaio        saves nothing, and answers what would happen
     * @param string|null $impressao the one the ensaio gave: refused if anything changed since. Null: not checked
     * @param array<int, string> $mensagens candidatura_id => what HR writes TO this person, with $avisar: it is on their page and in the e-mail. Never mix it with $motivo, which only HR reads. Refused for whoever is sent nothing, so that no message is lost
     * @param bool $comoLider     made by somebody who leads the activity, with the limits of AlcadaLider and not with voluntario.manage. Use doLider()
     */
    public function __construct(
        public readonly User $autor,
        public readonly string $motivo = '',
        public readonly bool $mesmoAssim = false,
        public readonly bool $avisar = false,
        public readonly array $semAvisar = [],
        public readonly array $trabalhouAte = [],
        public readonly bool $ensaio = false,
        public readonly ?string $impressao = null,
        public readonly array $mensagens = [],
        public readonly bool $comoLider = false,
    ) {
    }

    /**
     * The change of somebody who leads the activity (BAJAAPP-174). They give no reason and write no message, and who has to be told is told without asking.
     *
     * @param bool $confirmou they read what "confirmar" says
     * @param array<int, string|false> $trabalhouAte as above
     */
    public static function doLider(User $lider, bool $confirmou = false, array $trabalhouAte = [], bool $ensaio = false, ?string $impressao = null): self
    {
        return new self($lider, mesmoAssim: $confirmou, trabalhouAte: $trabalhouAte, ensaio: $ensaio, impressao: $impressao, comoLider: true);
    }
}
