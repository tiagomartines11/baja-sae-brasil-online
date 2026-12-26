<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;

/**
 * Many judges saving AT THE SAME TIME (BAJAAPP-136).
 *
 * The other tests send one request after the other. The mistakes looked for
 * here only happen when two run at the same instant: one reads, the other
 * writes, and the first writes over it. So these start many real requests
 * together (JuizPages::runPagesTogether), each in a process and with a
 * database connection of its own, and then look at what was left behind.
 *
 * Whether two requests really meet is luck, so each situation is repeated
 * several times. BAJA_TEST_ROUNDS asks for more:
 *
 *     docker compose exec -e BAJA_TEST_DB=1 -e BAJA_TEST_ROUNDS=30 baja-app \
 *         vendor/bin/phpunit --testsuite prova-db --filter ConcurrentSavesTest
 *
 * The made-up event is explained in Support/JudgeWorld.
 */
final class ConcurrentSavesTest extends JudgeWorldTestCase
{
    protected const EVENT = '05SE';

    private static function rounds(int $usual): int
    {
        return (int)(getenv('BAJA_TEST_ROUNDS') ?: $usual);
    }

    /** The cars of forty judges: all the present ones among 1 to 41. */
    private static function fortyCars(): array
    {
        return array_values(array_diff(range(1, 41), [9]));
    }

    /**
     * Forty judges, each with a car of their own, press Salvar together.
     * Every value must be stored. And the points must be those of a full
     * recalculation: each time changes the points of all the other cars, so
     * a car whose points were worked out before the last save would be wrong.
     */
    public function testFortyJudgesOnDifferentCars(): void
    {
        $cars = self::fortyCars();
        for ($round = 1; $round <= self::rounds(3); $round++) {
            $times = [];
            foreach ($cars as $car) {
                $times[$car] = random_int(500, 9000) / 100;
            }
            $answers = $this->runPagesTogether(array_map(
                fn(int $car) => $this->entryRequest('NOR', $car, self::normalFields((string)$times[$car]) + ['_versao' => (string)($round - 1)]),
                $cars,
            ));

            $this->assertSame([302], array_values(array_unique(array_column($answers, 'status'))), "round $round: every save was accepted");
            foreach ($cars as $car) {
                $this->assertEquals($times[$car], $this->world->stored('NOR', $car)['T'], "round $round: car $car keeps its own time");
            }
            $this->assertFalse($this->world->isOutdated('NOR'), "round $round: no recalculation is missing");
            $stored = $this->world->points('NOR');
            $this->assertEquals($this->world->pointsAfterAFullRecalculation('NOR'), $stored, "round $round: no car is outdated");
        }
        $this->assertCount(40 * self::rounds(3), $this->world->logLines('NOR'), 'one log line for each save');
    }

    /**
     * Ana and Bruno opened the same car and press Salvar together. In half
     * of the rounds it is the car's first score, when there is no row to
     * lock yet. Exactly one is accepted. The other is told, and what is
     * stored is the whole form of the one accepted, never a mixture.
     */
    public function testTwoJudgesOnOneCar(): void
    {
        $forms = [
            $this->world->judge => self::normalFields('10.25', ['PEN' => '-1.5']),
            $this->world->otherJudge => self::normalFields('10.25', ['PEN' => '-2.5', 'HORA' => '11:45']),
        ];
        for ($round = 1; $round <= self::rounds(12); $round++) {
            $firstScore = $round % 2 === 1;
            $car = 10 + $round % 30;
            if (!$firstScore) {
                $this->saveEntry('NOR', $car, self::normalFields('20.25'));
            }
            $open = ['_versao' => (string)self::versionIn($this->openEntry('NOR', $car)['body'])];
            $before = count($this->world->logLines('NOR'));

            [$ana, $bruno] = $this->runPagesTogether([
                $this->entryRequest('NOR', $car, $forms[$this->world->judge] + $open),
                $this->entryRequest('NOR', $car, $forms[$this->world->otherJudge] + $open, judge: $this->world->otherJudge),
            ]);

            $statuses = [$ana['status'], $bruno['status']];
            sort($statuses);
            $this->assertSame([302, 409], $statuses, "round $round: one accepted, one refused");
            $accepted = $ana['status'] === 302 ? $this->world->judge : $this->world->otherJudge;
            $stored = $this->world->stored('NOR', $car);
            $this->assertEquals([(float)$forms[$accepted]['PEN'], $forms[$accepted]['HORA']], [$stored['PEN'], $stored['HORA']], "round $round: not mixed");
            $this->assertSame((int)$open['_versao'] + 1, $this->world->version('NOR', $car), "round $round: counted once");
            $lines = array_slice($this->world->logLines('NOR'), $before);
            $this->assertSame([$accepted], array_column(array_filter($lines, fn(array $line) => !isset($line['data']['RECUSADA'])), 'user'));
            $this->assertCount(2, $lines, "round $round: the refused one is in the log as well");
        }
    }

    /**
     * Ana's form was open since before the update and carries no version;
     * Bruno's does. Ana's always saves, as before. Bruno's saves if it came
     * first, and is refused if it came second. Either way the end is one
     * whole form.
     */
    public function testAnOldFormAndANewOneOnTheSameCar(): void
    {
        for ($round = 1; $round <= self::rounds(6); $round++) {
            $car = 10 + $round % 30;
            $open = ['_versao' => (string)self::versionIn($this->openEntry('NOR', $car)['body'])];

            [$old, $new] = $this->runPagesTogether([
                $this->entryRequest('NOR', $car, self::normalFields('10.25', ['PEN' => '-1.5'])),
                $this->entryRequest('NOR', $car, self::normalFields('12.25', ['PEN' => '-2.5']) + $open, judge: $this->world->otherJudge),
            ]);

            $this->assertSame(302, $old['status']);
            $this->assertContains($new['status'], [302, 409]);
            $stored = $this->world->stored('NOR', $car);
            // Old one last in both orders: the new one is refused, or is overwritten as before.
            $this->assertEquals([10.25, -1.5], [$stored['T'], $stored['PEN']], "round $round");
        }
    }

    /**
     * WHAT WENT WRONG: each save read the car's list, added its entry and
     * wrote the whole list back. Of entries saved at the same instant only
     * the last one written was left. Here 20 are saved at once for one car,
     * the first ones when it has no list yet: all 20 must be there.
     */
    public function testTwentyRollingEntriesForOneCar(): void
    {
        $this->token();
        for ($round = 1; $round <= self::rounds(3); $round++) {
            $answers = $this->runPagesTogether(array_map(fn(int $points) => [
                'page' => 'save_rolling_entry.php', 'username' => $this->world->judge, 'event' => self::EVENT, 'get' => ['p' => 'ROL'],
                'post' => ['_csrf' => $this->token(), 'submit' => 'Salvar', 'team' => (string)$round, 'PTS' => (string)$points, 'MOT' => 'Excesso'],
            ], range(1, 20)));

            $this->assertSame([302], array_values(array_unique(array_column($answers, 'status'))));
            $this->assertEqualsCanonicalizing(range(1, 20), array_column($this->world->stored('ROL', $round)['entries'], 'PTS'), "round $round");
        }
    }

    /**
     * Two provas feed a third: POS gives points for the car's position in
     * NOR and in SEG ("posicoes", explained in PosicoesTest). Twenty judges
     * save in NOR and SEG together, while an admin presses "Refresh Pontos"
     * twice in POS. The three are worked out by several processes at once,
     * and none may wait for another in a circle: that would show as an
     * answer that takes 10 seconds, or as points that never arrive.
     */
    public function testTwoProvasFeedingAThird(): void
    {
        $this->world->addProva('SEG', 'Segunda prova', [
            'inputs' => [['code' => 'T', 'name' => 'Tempo [s]', 'type' => 'number', 'precision' => 2, 'pass' => 1]],
            'min_max' => ['T' => '$T'],
            'pontos' => ['SEGPTS' => '$T ? ROUND(100 * $Tmin / $T, 2) : 0'],
        ]);
        foreach (['NOR', 'SEG'] as $prova) {
            $this->world->execute(
                'INSERT INTO resultado (evento_id, resultado_id, nome, inputs, colunas) VALUES (?, ?, ?, ?, ?)',
                [self::EVENT, self::EVENT . '_' . $prova, 'Resultado de teste', "| $prova |", json_encode(['pos' => 'Pontos', 'colunas' => [
                    ['header' => 'Pos', 'val' => 'Pos'], ['header' => 'Equipe', 'val' => 'Equipe'], ['header' => 'Pontos', 'val' => '$' . $prova . 'PTS'],
                ]])]
            );
        }
        $this->world->addProva('POS', 'Posições', [
            'posicoes' => ['P_NOR' => ['resultado' => self::EVENT . '_NOR'], 'P_SEG' => ['resultado' => self::EVENT . '_SEG']],
            'pontos' => ['POSPTS' => '100 * ($P_NOR ? $P_NOR : 0) + ($P_SEG ? $P_SEG : 0)'],
        ]);
        $this->world->letJudgeScore('SEG');
        $this->world->execute(  // "Refresh Pontos" is on a page for whoever manages the event
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
             SELECT u.user_id, r.role_id, 'evento', ?, NOW() FROM user u JOIN role r ON r.code = 'event_manager' WHERE u.username = ?",
            [self::EVENT, $this->world->judge]
        );

        for ($round = 1; $round <= self::rounds(3); $round++) {
            $requests = [];
            foreach (array_diff(range(1, 11), [9]) as $car) {
                $time = (string)(random_int(500, 9000) / 100);
                $requests[] = $this->entryRequest('NOR', $car, self::normalFields($time));
                $requests[] = $this->entryRequest('SEG', $car, ['T' => (string)(random_int(500, 9000) / 100)]);
            }
            $refresh = ['page' => 'prova.php', 'username' => $this->world->judge, 'event' => self::EVENT, 'get' => ['id' => 'POS'],
                'post' => ['_csrf' => $this->token(), 'act' => 'Refresh Pontos']];
            array_splice($requests, 5, 0, [$refresh]);
            array_splice($requests, 15, 0, [$refresh]);

            $answers = $this->runPagesTogether($requests);

            $this->assertSame([302], array_values(array_unique(array_column($answers, 'status'))));
            foreach (['NOR', 'SEG', 'POS'] as $prova) {
                $this->assertFalse($this->world->isOutdated($prova), "round $round: $prova has its points");
                $this->assertNotContains('sistema', array_column($this->world->logLines($prova), 'user'), 'nobody waited 10 seconds');
            }
            $stored = $this->world->points('POS');
            $this->assertGreaterThan(5, count(array_unique($stored)), 'the positions really are used');
            $this->assertEquals($this->world->pointsAfterAFullRecalculation('POS'), $stored, "round $round: POS used the last positions");
        }
    }
}
