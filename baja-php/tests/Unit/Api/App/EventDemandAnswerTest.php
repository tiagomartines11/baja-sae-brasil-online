<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Hr\DemandEndpoints;
use Baja\Tests\Support\AppContract;
use PHPUnit\Framework\TestCase;

/**
 * How many people a whole event needs, as the page gets it.
 *
 * The service (Demandas::doEvento) does the adding up. These tests give the
 * API a made-up answer of that service, written by hand below, and look at what
 * the API makes of it: the names the page uses, and what it hides.
 */
final class EventDemandAnswerTest extends TestCase
{
    private const DAY = '2099-03-20';

    /**
     * An event of two rounds, Graduados and Comissários, with one line: Projeto
     * needs 4 people who are Juiz, and 3 are already there. The second day of
     * the event has no line yet.
     *
     * @param bool $sees_all true for HR, false for who leads Projeto
     * @param bool $second_is_out whether the result of the second round was published
     */
    private static function answer(bool $sees_all, bool $second_is_out): string
    {
        $four = ['cargo-3' => ['precisa' => 4, 'ocupadas' => 3, 'ou_acima' => 0]];
        return json_encode(DemandEndpoints::eventAnswer([
            'evento_id' => '99BR', 'nome' => 'Nacional 2099', 'tudo' => $sees_all,
            'rodadas' => [['rodada_id' => 1, 'nome' => 'Graduados', 'publicada' => true], ['rodada_id' => 2, 'nome' => 'Comissários', 'publicada' => $second_is_out]],
            'papeis' => [['chave' => 'comite', 'codigo' => 'comite', 'nome' => 'Comitê'], ['chave' => 'cargo-3', 'codigo' => 'juiz', 'nome' => 'Juiz'], ['chave' => 'qualquer', 'codigo' => null, 'nome' => null]],
            'atividades' => [['atividade_catalogo_id' => 7, 'nome' => 'Projeto', 'dias' => [self::DAY => $four], 'total' => $four]],
            'dias' => [self::DAY => $four, '2099-03-21' => []], 'total' => $four,
        ]), JSON_THROW_ON_ERROR);
    }

    private static function filled(string $json): array
    {
        $answer = json_decode($json, true);
        return [$answer['total']['cargo-3']['filled'], $answer['by_day'][self::DAY]['cargo-3']['filled'], $answer['activities'][0]['total']['cargo-3']['filled'], $answer['activities'][0]['by_day'][self::DAY]['cargo-3']['filled']];
    }

    /** The front end is generated from docs/app-api.yaml, so the answer has to be what that file says. A day with no line is {} and not []. */
    public function testTheAnswerIsWhatTheContractSays(): void
    {
        $json = self::answer(sees_all: true, second_is_out: false);
        AppContract::assertAnswer('GET', '/api/app/manage/volunteers/round/demand/event', 200, $json);
        $this->assertStringContainsString('"2099-03-21":{}', $json);
        $this->assertSame([3, 3, 3, 3], self::filled($json), 'HR always sees how many are there');
    }

    /**
     * Before a result is published, nobody outside HR may know who was chosen.
     * "3 of 4 are filled" already says something about it. So who leads an
     * activity reads it only when every round they get here has its result out.
     */
    public function testALeaderDoesNotReadHowManyAreThereBeforeEveryResultIsOut(): void
    {
        $this->assertSame([null, null, null, null], self::filled(self::answer(sees_all: false, second_is_out: false)));
        $this->assertSame([3, 3, 3, 3], self::filled(self::answer(sees_all: false, second_is_out: true)));
        AppContract::assertAnswer('GET', '/api/app/manage/volunteers/round/demand/event', 200, self::answer(sees_all: false, second_is_out: false));
    }
}
