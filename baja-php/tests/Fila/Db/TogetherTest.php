<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Fila\Status;

/**
 * Many people at the same instant (BAJAAPP-149).
 *
 * WHY THESE EXIST
 *
 * When a queue opens, forty teams are looking at the clock and press the
 * button in the same second. A program that reads "the last number is 7" and
 * then writes "8" gives 8 to everyone who read before the first one wrote.
 * No test with one person at a time can see that.
 *
 * So each person here is a separate PHP process with its own database
 * connection (Support/act.php). When all are connected and say so, all are
 * told the same instant to press at. The database is the real one and so is the clock.
 */
final class TogetherTest extends FilaDbTestCase
{
    /** From telling the instant to the instant itself: enough to tell everybody. */
    private const NOTICE_SECONDS = 0.3;

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $presses [action, args]
     * @return list<array<string, mixed>> what each one got, in the same order
     */
    private function together(array $presses): array
    {
        $running = [];
        foreach ($presses as [$action, $args]) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/Support/act.php', json_encode(['action' => $action, 'args' => $args])],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes
            );
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'a process did not start');
        }
        $instant = sprintf("%.6F\n", microtime(true) + self::NOTICE_SECONDS);
        foreach ($running as [, $pipes]) {
            fwrite($pipes[0], $instant);
        }
        $answers = [];
        foreach ($running as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            proc_close($process);
            $this->assertSame('', $errors);
            $answers[] = json_decode((string) $out, true, flags: JSON_THROW_ON_ERROR);
        }
        return $answers;
    }

    /**
     * SITUATION: forty teams press "tirar senha" at the same instant.
     * EXPECTED: forty numbers, 1 to 40, each given once, each stored for the
     * car that was told it.
     */
    public function testFortyTeamsAtTheSameInstant(): void
    {
        $answers = $this->together(array_map(static fn(int $car): array => ['take', ['car' => $car]], range(1, 40)));

        $given = array_column($answers, 'done');
        $this->assertCount(40, $given, 'everybody got a number');
        foreach ($given as $i => $number) {
            $this->assertSame($i + 1, (int) $this->row($number)['equipe_id'], "number $number is stored for the car that was told it");
        }
        sort($given);
        $this->assertSame(range(1, 40), $given);
        $this->assertCount(40, $this->history());
    }

    /**
     * SITUATION: one team presses twenty times at the same instant: a nervous
     * finger, or the whole team on its own phones.
     * EXPECTED: one number; nineteen are refused. The same where the queue
     * allows several numbers for one car, because all of them saw "no number".
     */
    public function testOneTeamPressingManyTimes(): void
    {
        foreach ([0, 1] as $severalAllowed) {
            $this->configure(['permite_multiplas' => $severalAllowed]);
            $car = 50 + $severalAllowed;
            $answers = $this->together(array_fill(0, 20, ['take', ['car' => $car]]));
            $this->assertCount(1, array_column($answers, 'done'), "several allowed: $severalAllowed");
            $this->assertSame(array_fill(0, 19, 'changed'), array_column($answers, 'refused'));
        }
    }

    /**
     * SITUATION: ten managers' phones show number 1 as the next, and all press
     * "pôr em espera" at the same instant.
     * EXPECTED: one of them called it, nine are refused, and number 2 was not
     * called by any of the extra presses.
     */
    public function testManagersCallingAtTheSameInstant(): void
    {
        $this->take(10);
        $this->take(20);
        $seen = $this->seen(1);
        $answers = $this->together(array_map(static fn(int $i): array => ['next', ['number' => 1, 'seen' => $seen, 'who' => "manager$i"]], range(1, 10)));

        $this->assertCount(9, array_column($answers, 'refused'));
        $this->assertSame([Status::AT_DOOR, Status::WAITING], [$this->statusOf(1), $this->statusOf(2)]);
        $this->assertCount(3, $this->history(), 'two numbers taken, one call');
    }

    /**
     * SITUATION: at the same instant a manager calls number 1, its team swaps
     * it, and its team gives it up on another phone.
     * EXPECTED: exactly one of the three happened. The car never ends with two
     * open numbers.
     */
    public function testATeamAndAManagerOnTheSameNumber(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $car = 10 + $round;
            $number = $this->take($car);
            $args = ['car' => $car, 'number' => $number, 'seen' => $this->seen($number)];
            $answers = $this->together([['next', $args], ['swap', $args], ['giveUp', $args]]);
            $this->assertCount(2, array_column($answers, 'refused'));
            $this->assertLessThanOrEqual(1, count($this->openOf($car)));
            foreach (array_keys($this->openOf($car)) as $left) {
                $this->set($left, Status::CANCELLED);
            }
        }
    }

    /**
     * SITUATION: twenty teams swap at the same instant while twenty others
     * take their first number.
     * EXPECTED: forty new numbers, none repeated, and every car has exactly one.
     */
    public function testSwappingAndTakingTogether(): void
    {
        $presses = [];
        for ($car = 1; $car <= 20; $car++) {
            $number = $this->take($car);
            $presses[] = ['swap', ['car' => $car, 'number' => $number, 'seen' => $this->seen($number)]];
            $presses[] = ['take', ['car' => $car + 20]];
        }
        $given = array_column($this->together($presses), 'done');
        sort($given);
        $this->assertSame(range(21, 60), $given);
        for ($car = 1; $car <= 40; $car++) {
            $this->assertCount(1, $this->openOf($car), "car $car");
        }
    }

    /**
     * SITUATION: two managers give the same new person access to twelve cars,
     * at the same instant.
     * EXPECTED: the person has all twelve codes.
     * WHY: the codes are one text in one row, so each change has to wait for
     * the one before it.
     */
    public function testAccessGivenTogetherIsAllKept(): void
    {
        $this->together(array_map(static fn(int $car): array => ['access', ['queue' => 1, 'car' => $car, 'username' => 'zzrbac_newcomer']], range(1, 12)));
        $stored = $this->rows("SELECT permissions FROM user WHERE username = 'zzrbac_newcomer'");
        $this->assertCount(1, $stored);
        for ($car = 1; $car <= 12; $car++) {
            $this->assertStringContainsString("| 96BR_FILA_1_$car |", $stored[0]['permissions']);
        }
    }
}
