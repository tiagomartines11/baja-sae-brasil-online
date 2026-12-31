<?php
declare(strict_types=1);

namespace Baja\ResultsSnapshot\Jobs;

use Baja\Api\Resultados\Lookup;
use Baja\Api\Resultados\TorneioEndpoint;

/**
 * A tournament's bracket as the results API gives it to the app: the rounds,
 * who meets whom, the wins and the winner. Runs inside the child started by
 * JobTask::bracket() (scripts/results-snapshot/job.php).
 *
 * The committed files were made from the old page, resultados/torneio.php,
 * which is gone (BAJAAPP-146). They are the record of what was published, so
 * this writes the API's answer the way that page showed it, instead of making
 * new files: when the page left, not one round, team, winner or team's wins in
 * them changed. (One thing did: beside a "WO", which is nobody, the page showed
 * 0 wins and the API says nothing.) That is also why the columns look swapped
 * in a "best of N" match: the page's headers were.
 */
final class BracketJob
{
    private const CELL = 'tournament-bracket__score';
    private const TEAM = 'tournament-bracket__team';

    /** @return array<string, mixed> */
    public static function run(string $eventoId, string $resultadoId): array
    {
        $bracket = TorneioEndpoint::forEvento(Lookup::evento($eventoId), ['id' => $resultadoId])->body;
        return [
            'page' => 'api/resultados/torneio.php',
            'evento' => $eventoId,
            'id' => $resultadoId,
            'spoilers' => false,
            'rounds' => self::rounds($bracket),
        ];
    }

    /**
     * @param array<string, mixed> $bracket the API's answer
     * @return list<array{round: ?string, matches: list<array<string, mixed>>}>
     */
    public static function rounds(array $bracket): array
    {
        return array_map(static fn(array $round): array => [
            'round' => $round['name'],
            'matches' => array_map(self::match(...), $round['matches']),
        ], $bracket['rounds']);
    }

    /**
     * @param array<string, mixed> $match
     * @return array<string, mixed>
     */
    private static function match(array $match): array
    {
        $isBestOf = $match['best_of'] !== null;
        $rows = array_map(static function (array $slot) use ($match, $isBestOf): array {
            $name = '<abbr class="tournament-bracket__code">' . self::name($slot) . '</abbr>';
            $cells = $isBestOf
                ? ['Vitórias' => self::cell($name), 'Equipe' => self::cell((string) ($slot['wins'] ?? ''))]
                : ['Equipe' => self::cell($name)];
            $won = $slot['type'] === 'team' && $slot['team']['number'] === $match['winner'];
            return $cells + [
                'td.class' => array_map(static fn(): string => self::CELL, $cells),
                'tr.class' => self::TEAM . ($won ? ' ' . self::TEAM . '--winner' : ''),
            ];
        }, $match['slots']);
        return ($isBestOf ? ['caption' => 'Melhor de ' . $match['best_of']] : [])
            + ['columns' => array_keys(array_slice($rows[0], 0, $isBestOf ? 2 : 1)), 'rows' => $rows, 'footer' => null];
    }

    /** @param array<string, mixed> $slot */
    private static function name(array $slot): string
    {
        return match ($slot['type']) {
            'team' => $slot['team']['number'] . ' - ' . htmlspecialchars($slot['team']['short_name'], ENT_NOQUOTES),
            'bye' => 'WO',
            default => '?',
        };
    }

    private static function cell(string $content): string
    {
        return '<span class="tournament-bracket__number">' . $content . '</span>';
    }
}
