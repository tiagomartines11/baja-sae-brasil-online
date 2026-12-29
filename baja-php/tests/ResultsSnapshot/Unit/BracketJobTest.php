<?php
declare(strict_types=1);

namespace Baja\Tests\ResultsSnapshot\Unit;

use Baja\ResultsSnapshot\Jobs\BracketJob;
use PHPUnit\Framework\TestCase;

/**
 * The snapshot of a tournament's bracket, made from the results API's answer.
 *
 * The committed files were made from the old bracket page, which is gone. So
 * the job writes the API's answer the way that page showed it: the files then
 * go on guarding what was published. The real brackets are compared by the
 * results-snapshots job of CI; here, one invented match shows what a file
 * holds, and that a different winner or number of wins changes it.
 */
final class BracketJobTest extends TestCase
{
    /** The API's answer for one final, "best of 3": car 12 beat car 7 by 2 to 1. */
    private static function bracket(int $winner = 12, int $winsOfTheSecond = 1): array
    {
        $team = static fn(int $number, string $name, int $wins): array => [
            'type' => 'team', 'team' => ['number' => $number, 'short_name' => $name, 'school_short' => 'ESCOLA'], 'seed' => null, 'wins' => $wins,
        ];
        return ['rounds' => [['round' => 0, 'name' => 'Final', 'matches' => [[
            'match_id' => 127, 'prova_id' => 'SPR', 'best_of' => 3, 'winner' => $winner,
            'slots' => [$team(12, 'Alfa & Cia', 2), $team(7, 'Beta', $winsOfTheSecond)],
        ]]]]];
    }

    public function testAMatchIsWrittenAsTheOldPageShowedIt(): void
    {
        $rounds = BracketJob::rounds(self::bracket());

        $this->assertSame('Final', $rounds[0]['round']);
        $match = $rounds[0]['matches'][0];
        $this->assertSame('Melhor de 3', $match['caption']);
        // The page's two headers were swapped: "Vitórias" stood above the team.
        $this->assertStringContainsString('12 - Alfa &amp; Cia<', $match['rows'][0]['Vitórias']);
        $this->assertStringContainsString('>2<', $match['rows'][0]['Equipe']);
        $this->assertStringContainsString('--winner', $match['rows'][0]['tr.class']);
        $this->assertStringNotContainsString('--winner', $match['rows'][1]['tr.class']);
    }

    /** A match without "best of N" has no wins, and a place not decided yet has no team. */
    public function testAPlainMatchWithNobodyYet(): void
    {
        $bracket = ['rounds' => [['round' => 1, 'name' => 'Semifinais', 'matches' => [[
            'match_id' => 125, 'prova_id' => 'SPR', 'best_of' => null, 'winner' => null,
            'slots' => [['type' => 'pending', 'from_match' => 97, 'takes' => 'winner'], ['type' => 'bye']],
        ]]]]];

        $match = BracketJob::rounds($bracket)[0]['matches'][0];

        $this->assertArrayNotHasKey('caption', $match);
        $this->assertSame(['Equipe'], $match['columns']);
        $this->assertStringContainsString('>?<', $match['rows'][0]['Equipe']);
        $this->assertStringContainsString('>WO<', $match['rows'][1]['Equipe']);
    }

    /** What the snapshots are for: a published result that changes must be noticed. */
    public function testAnotherWinnerOrAnotherNumberOfWinsIsADifference(): void
    {
        $rounds = BracketJob::rounds(self::bracket());

        $this->assertNotSame($rounds, BracketJob::rounds(self::bracket(winner: 7)));
        $this->assertNotSame($rounds, BracketJob::rounds(self::bracket(winsOfTheSecond: 0)));
    }
}
