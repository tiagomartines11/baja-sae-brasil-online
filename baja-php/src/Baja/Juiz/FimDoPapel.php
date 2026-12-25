<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Grant\GrantRepository;
use Baja\Rbac\Scope\ScopeNode;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The note next to "Até" on the role page (BAJAAPP-116): when the role
 * being given will end, worked out BEFORE it is given, for the places
 * chosen so far.
 *
 * Each place's end comes from $endOf, which on the page is
 * RoleGranting::previewEnd(): the same code that gives the role (GrantExpiry
 * and the giver's own end), so the note says what the button will do.
 *
 *   one end for every place    "termina em 22/11/2026 às 23:59"
 *   different ends             the earliest, with a note that they differ
 *   no end anywhere            "sem fim"
 *   an end already gone        in red: "Já passou: escolha uma data." The
 *                              button is refused with the same words
 *                              (Papeis::recusa, VALID_UNTIL_IN_PAST). With
 *                              several places, the event comes first:
 *                              "26SU — Já passou: escolha uma data.
 *   an event with no data_fim  in red: a date is needed
 *   a date after the giver's   in red: until when they may give
 *
 * A place refused for another reason (a role that cannot go there) says
 * nothing here: pressing the button lists it with its reason.
 */
final class FimDoPapel
{
    /** Before any place is chosen: what happens without a date. */
    public const SEM_LUGAR = 'Sem data, termina no último dia do evento, às 23:59, e nunca depois do seu próprio acesso.';

    /**
     * @param ScopeNode[] $places
     * @param callable(ScopeNode): ?DateTimeImmutable $endOf throws GrantRefused when the role could not be given there
     * @return array{texto: string, erro: bool}
     */
    public static function nota(array $places, callable $endOf): array
    {
        if ($places === []) {
            return ['texto' => self::SEM_LUGAR, 'erro' => false];
        }

        $ends = [];
        $problem = null;
        foreach ($places as $node) {
            try {
                $end = $endOf($node);
                $ends[$end === null ? 'sem fim' : $end->format('Y-m-d H:i:s')] = $end;
            } catch (GrantRefused $refused) {
                $text = self::problema($refused, $node, count($places) > 1);
                if ($text !== null) {
                    $problem ??= $text;
                }
            }
        }
        if ($problem !== null) {
            return ['texto' => $problem, 'erro' => true];
        }
        if ($ends === []) {
            return ['texto' => '', 'erro' => false];
        }

        $dates = array_filter($ends);
        if ($dates === []) {
            return ['texto' => 'Sem fim.', 'erro' => false];
        }
        $earliest = min($dates);
        $texto = 'Termina em ' . self::quando($earliest) . '.';
        if (count($ends) > 1) {
            $texto = 'O primeiro termina em ' . self::quando($earliest) . ' (os lugares terminam em datas diferentes).';
        }
        return ['texto' => $texto, 'erro' => false];
    }

    /** "22/11/2026 às 23:59", on São Paulo's clock whatever zone $moment carries. */
    public static function quando(DateTimeImmutable $moment): string
    {
        $local = $moment->setTimezone(new DateTimeZone(GrantRepository::STORED_ZONE));
        return $local->format('d/m/Y') . ' às ' . $local->format('H:i');
    }

    /**
     * The red text for a refusal about the end; null for a refusal about
     * something else. With several places, the end gone is said with its
     * event, so the person knows which row to look at.
     */
    private static function problema(GrantRefused $refused, ScopeNode $node, bool $severalPlaces): ?string
    {
        return match ($refused->reason) {
            GrantRefused::VALID_UNTIL_IN_PAST => ($severalPlaces && $node->eventoId() !== null ? $node->eventoId() . ' — ' : '') . Papeis::recusa($refused),
            GrantRefused::VALID_UNTIL_REQUIRED => 'O evento ' . $node->eventoId() . ' não tem data de término: escolha uma data.',
            GrantRefused::VALID_UNTIL_AFTER_GRANTER => Papeis::recusa($refused),
            default => null,
        };
    }
}
