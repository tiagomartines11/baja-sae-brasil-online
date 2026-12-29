<?php
declare(strict_types=1);

namespace Baja\Equipes;

use Baja\Programa\ProgramaTree;

/**
 * A permanent team belongs to a program at the top of the tree: BAJA, never one
 * of its regions. The same team goes to the national event (BAJA) and to its
 * region's (BAJA_SU), so a car can be linked to a team of the program at the
 * top of its event's branch, and to no other.
 *
 * Moving an event or a program could break that. The problemOf...() are asked
 * by the pages that move them (juiz/evento.php and ProgramaAdmin).
 */
final class TopProgram
{
    /** The programs as they are now. In a transaction, nobody can move one until it ends. */
    public static function tree(): ProgramaTree
    {
        $parents = [];
        foreach (Records::rows('SELECT programa_id, parent_id FROM programa FOR SHARE') as $row) {
            $parents[(string) $row['programa_id']] = $row['parent_id'];
        }
        return new ProgramaTree($parents);
    }

    /** @return ?string why the event can't go to this program; null when it can */
    public static function problemOfMovingEvent(string $eventId, string $toProgram): ?string
    {
        $top = self::tree()->topOf($toProgram);
        $cars = (int) Records::rows(
            'SELECT COUNT(*) AS cars FROM equipe c JOIN equipe_permanente t ON t.equipe_permanente_id = c.equipe_permanente_id
             WHERE c.evento_id = ? AND t.programa_id <> ?',
            [$eventId, $top]
        )[0]['cars'];
        return $cars === 0 ? null
            : "$cars " . ($cars === 1 ? 'carro deste evento está ligado' : 'carros deste evento estão ligados')
                . " a equipes permanentes de outro programa que não $top. Desligue os carros no cadastro de equipes antes de mudar o evento de programa";
    }

    /**
     * @param ProgramaTree $after the programs as they would be
     * @return ?string why they can't be so; null when they can
     */
    public static function problemOfMovingProgram(string $program, ProgramaTree $after): ?string
    {
        if ($after->parentOf($program) !== null && Records::rows('SELECT 1 FROM equipe_permanente WHERE programa_id = ? LIMIT 1', [$program]) !== []) {
            return "$program tem equipes permanentes, e só um programa sem outro acima pode ter.";
        }
        $moved = [$program, ...$after->descendantsOf($program)];
        $links = Records::rows(
            'SELECT DISTINCT e.programa_id AS event_program, t.programa_id AS team_program
             FROM equipe c JOIN evento e ON e.evento_id = c.evento_id JOIN equipe_permanente t ON t.equipe_permanente_id = c.equipe_permanente_id'
        );
        foreach ($links as $link) {
            if (in_array($link['event_program'], $moved, true) && $after->topOf($link['event_program']) !== $link['team_program']) {
                return "Há carros em eventos de {$link['event_program']} ligados a equipes permanentes de {$link['team_program']}. Desligue esses carros no cadastro de equipes antes desta mudança.";
            }
        }
        return null;
    }
}
