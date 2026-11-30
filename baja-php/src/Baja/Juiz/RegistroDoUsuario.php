<?php
declare(strict_types=1);

namespace Baja\Juiz;

/**
 * Which of a judge's score entries juiz/user.php may show (BAJAAPP-115).
 *
 * The page is per event: /26BR/user.php?id=... for someone who may give
 * roles in 26BR. Every saved score is in the `log` table, whose `pagina`
 * is "<event>_<prova>" (save_entry.php writes it). The page used to show
 * the user's whole log, every event's, so a manager of one event read
 * what the judge typed in any other, spoilers included.
 *
 * Now it shows:
 *   - only entries of THIS event's provas (pagina is exactly
 *     "<event>_<prova>" for one of them);
 *   - while the event hides spoilers (spoilers on, not finished), only the
 *     entries of provas the viewer may see the raw data of. The others are
 *     counted, so the page can say some were left out.
 */
final class RegistroDoUsuario
{
    /**
     * @template T of object
     * @param iterable<T> $entradas   the user's log rows; each has getPagina()
     * @param string[]    $provaIds   this event's provas
     * @param callable(string): bool $viewerMaySeeProva may the viewer see this prova's entries while spoilers are hidden?
     * @return array{visiveis: list<T>, ocultas: int}
     */
    public static function filtrar(iterable $entradas, string $eventoId, array $provaIds, bool $spoilersOcultos, callable $viewerMaySeeProva): array
    {
        $provaDaPagina = [];
        foreach ($provaIds as $provaId) {
            $provaDaPagina[$eventoId . '_' . $provaId] = (string) $provaId;
        }
        $mayBeSeen = [];
        $visiveis = [];
        $ocultas = 0;
        foreach ($entradas as $entrada) {
            $provaId = $provaDaPagina[(string) $entrada->getPagina()] ?? null;
            if ($provaId === null) {
                // Another event's entry, or a page this event does not have:
                // not this page's business, and not even counted.
                continue;
            }
            if ($spoilersOcultos && !($mayBeSeen[$provaId] ??= $viewerMaySeeProva($provaId))) {
                $ocultas++;
                continue;
            }
            $visiveis[] = $entrada;
        }
        return ['visiveis' => $visiveis, 'ocultas' => $ocultas];
    }
}
