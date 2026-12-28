<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Fila\Actor;
use Baja\Fila\Refused;
use Baja\Fila\Status;

/**
 * The rules of the queues, one by one. FilaDbTestCase explains the made-up
 * event and the words used.
 */
final class RulesTest extends FilaDbTestCase
{
    /**
     * SITUATION: three cars take a number in an empty queue.
     * EXPECTED: 1, 2, 3, in the order they asked, and that is the line.
     * WHY: the number is the place in the line. A gap or a repeated number
     * would be an argument at the door.
     */
    public function testNumbersAreGivenInOrder(): void
    {
        $this->assertSame([1, 2, 3], [$this->take(10), $this->take(20), $this->take(30)]);
        $this->assertSame([1, 2, 3], $this->line());
    }

    /**
     * SITUATION: queue 1 already gave two numbers. Somebody takes one in queue 2.
     * EXPECTED: number 1. Each queue counts on its own.
     */
    public function testEachQueueCountsOnItsOwn(): void
    {
        $this->take(10);
        $this->take(20);
        $this->con->exec("UPDATE fila SET status = 1 WHERE evento_id = '96BR' AND fila_id = 2");
        $this->assertSame(1, $this->queues->take(self::EVENT, 2, 10, [], $this->ana));
    }

    /**
     * SITUATION: a car that is in the line asks for another number.
     * EXPECTED: refused; it still has the first. In a queue that allows
     * several, it gets the second.
     * WHY: otherwise one team could hold half of the line.
     */
    public function testOneNumberPerCarUnlessTheQueueAllowsMore(): void
    {
        $this->take(10);
        $this->assertRefused(Refused::HAS_NUMBER, fn() => $this->take(10));

        $this->configure(['permite_multiplas' => 1]);
        $this->assertSame(2, $this->take(10));
    }

    /**
     * SITUATION: a team presses "tirar senha" twice before the first answer
     * arrives. Both presses say "I have no number", which is what the screen
     * showed.
     * EXPECTED: one number, also in a queue that allows several.
     */
    public function testASecondPressDoesNotGiveASecondNumber(): void
    {
        $this->configure(['permite_multiplas' => 1]);
        $press = fn() => $this->queues->take(self::EVENT, self::QUEUE, 10, [], $this->ana);
        $this->assertSame(1, $press());
        $this->assertRefused(Refused::CHANGED, $press);
    }

    /** A car that is not of the event gets no number: the public screen would have no team to show. */
    public function testOnlyCarsOfTheEvent(): void
    {
        $this->assertRefused(Refused::NO_SUCH_CAR, fn() => $this->take(999));
    }

    /**
     * SITUATION: the queue closes while cars are still in it.
     * EXPECTED: nobody takes a number or swaps one. Who has a number is still
     * called and attended, and may still give up.
     */
    public function testAClosedQueueStillAttendsWhoIsInIt(): void
    {
        $this->take(10);
        $this->take(20);
        $this->configure(['status' => 0]);

        $this->assertRefused(Refused::CLOSED, fn() => $this->take(30));
        $this->assertRefused(Refused::CLOSED, fn() => $this->queues->swap(self::EVENT, self::QUEUE, 10, 1, $this->seen(1), $this->ana));
        $this->set(1, Status::ATTENDED);
        $this->queues->giveUp(self::EVENT, self::QUEUE, 20, 2, $this->seen(2), $this->ana);
        $this->assertSame([Status::ATTENDED, Status::GAVE_UP], [$this->statusOf(1), $this->statusOf(2)]);
    }

    /**
     * SITUATION: the queue is set to open at 10:05 and to close at 10:10.
     * Nobody has any page open.
     * EXPECTED: at 10:04:59 it gives no number, at 10:05:00 it does, at
     * 10:10:00 it does not any more.
     * WHY: it used to open only when somebody happened to look at it.
     */
    public function testItOpensAndClosesOnTimeByItself(): void
    {
        $this->configure(['status' => 2, 'abertura_programada' => '2099-03-01 10:05:00', 'fechamento_programado' => '2099-03-01 10:10:00']);

        $this->clock->moveTo('2099-03-01 10:04:59');
        $this->assertRefused(Refused::CLOSED, fn() => $this->take(10));
        $this->clock->moveTo('2099-03-01 10:05:00');
        $this->assertSame(1, $this->take(10));
        $this->clock->moveTo('2099-03-01 10:10:00');
        $this->assertRefused(Refused::CLOSED, fn() => $this->take(20));
    }

    /** Nothing changes in a finished event: it is a record. */
    public function testAFinishedEventIsNotChanged(): void
    {
        $this->take(10);
        $this->con->exec("UPDATE evento SET finalizado = 1 WHERE evento_id = '96BR'");
        $this->assertRefused(Refused::EVENT_FINISHED, fn() => $this->take(20));
        $this->assertRefused(Refused::EVENT_FINISHED, fn() => $this->set(1, Status::ATTENDED));
        $this->assertRefused(Refused::EVENT_FINISHED, fn() => $this->queues->giveUp(self::EVENT, self::QUEUE, 10, 1, $this->seen(1), $this->ana));
    }

    /** A queue that does not exist is refused, not created. */
    public function testAQueueThatDoesNotExist(): void
    {
        $this->assertRefused(Refused::NO_SUCH_QUEUE, fn() => $this->queues->take(self::EVENT, 77, 10, [], $this->ana));
    }

    /**
     * SITUATION: car 10 is first in line and goes to the end ("trocar").
     * EXPECTED: its old number ended and it has the next one, in one step.
     * It may do so again, and also while it is being waited for at the door:
     * it could give up and take a new number anyway.
     */
    public function testSwappingGoesToTheEndAsOftenAsWanted(): void
    {
        $this->take(10);
        $this->take(20);
        $swap = fn(int $number): int => $this->queues->swap(self::EVENT, self::QUEUE, 10, $number, $this->seen($number), $this->ana);

        $this->assertSame(3, $swap(1));
        $this->assertSame([2, 3], $this->line());
        $this->assertSame(4, $swap(3));
        $this->set(4, Status::AT_DOOR);
        $this->assertSame(5, $swap(4));
        $this->assertSame([2, 5], $this->line());
        $this->assertSame(Status::GAVE_UP, $this->statusOf(4));
    }

    /**
     * SITUATION: a swap that cannot give the new number (swapping is off).
     * EXPECTED: refused, and the old number is still there.
     * WHY: losing the place without getting another is the worst outcome.
     */
    public function testARefusedSwapKeepsTheOldNumber(): void
    {
        $this->take(10);
        $this->configure(['permite_troca' => 0]);
        $this->assertRefused(Refused::SWAP_OFF, fn() => $this->queues->swap(self::EVENT, self::QUEUE, 10, 1, $this->seen(1), $this->ana));
        $this->assertSame([1], $this->line());
    }

    /**
     * SITUATION: an action for car 20 names number 1, which is car 10's.
     * EXPECTED: refused as a number that car 20 does not have.
     */
    public function testANumberIsOnlyItsOwnCars(): void
    {
        $this->take(10);
        $this->take(20);
        $this->assertRefused(Refused::NO_SUCH_NUMBER, fn() => $this->queues->giveUp(self::EVENT, self::QUEUE, 20, 1, $this->seen(1), $this->ana));
        $this->assertRefused(Refused::NO_SUCH_NUMBER, fn() => $this->queues->swap(self::EVENT, self::QUEUE, 20, 1, $this->seen(1), $this->ana));
    }

    /**
     * SITUATION: a team is about to press "desistir"; at that moment the
     * manager calls it.
     * EXPECTED: refused as "changed". The team sees that it is its turn and
     * decides again.
     */
    public function testGivingUpANumberThatWasJustCalledAsksAgain(): void
    {
        $this->take(10);
        $asSeen = $this->seen(1);
        $this->set(1, Status::AT_DOOR);
        $this->assertRefused(Refused::CHANGED, fn() => $this->queues->giveUp(self::EVENT, self::QUEUE, 10, 1, $asSeen, $this->ana));
    }

    /**
     * SITUATION: Ana and Bruno both see number 1 as the next. Ana calls it.
     * Bruno, whose screen has not changed yet, presses too.
     * EXPECTED: Bruno is refused, and nobody is called twice. His screen can
     * say who did it.
     */
    public function testTwoManagersDoNotActOnTheSameNumber(): void
    {
        $this->take(10);
        $bothSaw = $this->seen(1);
        $this->queues->setStatus(self::EVENT, self::QUEUE, 1, Status::AT_DOOR, $bothSaw, true, $this->ana);

        $refused = $this->assertRefused(Refused::CHANGED, fn() => $this->queues->setStatus(self::EVENT, self::QUEUE, 1, Status::ATTENDED, $bothSaw, true, $this->bruno));

        $last = $this->view->lastChange(self::EVENT, self::QUEUE, $refused->number);
        $this->assertSame(['zzrbac_ana', 'waiting', 'at_door'], [$last['who'], $last['from'], $last['to']]);
    }

    /**
     * SITUATION: Bruno's screen shows number 2 as the next, because number 1
     * was at the door. Ana puts number 1 back in the line. Bruno presses "next".
     * EXPECTED: refused: the next is 1 now, not the car he read on the button.
     */
    public function testNextMeansTheOneOnTheButton(): void
    {
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::AT_DOOR);
        $two = $this->seen(2);
        $this->set(1, Status::WAITING);
        $this->assertRefused(Refused::NOT_NEXT, fn() => $this->queues->setStatus(self::EVENT, self::QUEUE, 2, Status::ATTENDED, $two, true, $this->bruno));
        // Out of turn is possible, but only on purpose, from the full list.
        $this->queues->setStatus(self::EVENT, self::QUEUE, 2, Status::ATTENDED, $two, false, $this->bruno);
        $this->assertSame(Status::ATTENDED, $this->statusOf(2));
    }

    /**
     * SITUATION: this queue does not call a second car while the first is
     * still awaited.
     * EXPECTED: the second is refused until the first is resolved.
     */
    public function testAQueueMayCallOneCarAtATime(): void
    {
        $this->configure(['permite_chamada_espera' => 0]);
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::AT_DOOR);
        $this->assertRefused(Refused::SOMEONE_AT_DOOR, fn() => $this->set(2, Status::AT_DOOR));
        $this->assertRefused(Refused::SOMEONE_AT_DOOR, fn() => $this->set(2, Status::ATTENDED));
        $this->set(1, Status::ABSENT);
        $this->set(2, Status::AT_DOOR);
        $this->assertSame(Status::AT_DOOR, $this->statusOf(2));
    }

    /**
     * SITUATION: a car is called at 10:00:00, with two minutes to arrive.
     * Five minutes pass and no manager touches anything.
     * EXPECTED: it had until 10:02:00, and it is still at the door: the screen
     * shows the time is up, and a person decides.
     */
    public function testTheDeadlineIsStoredAndNothingHappensByItself(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $this->clock->moveTo('2099-03-01 10:05:00');
        $door = $this->view->publicly(self::EVENT, self::QUEUE)['at_door'];
        $this->assertSame(120_000, $door[0]['until_ms'] - $door[0]['called_at_ms']);
        $this->assertSame(Status::AT_DOOR, $this->statusOf(1));
    }

    /**
     * SITUATION: a car was marked absent by mistake, and goes back to the line.
     * EXPECTED: in its old place, before number 2. From "absent" it cannot go
     * straight to the door, and it cannot come back while its car holds a
     * newer number.
     */
    public function testACorrectionGivesTheOldPlaceBack(): void
    {
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::ABSENT);
        $this->assertRefused(Refused::NOT_ALLOWED, fn() => $this->set(1, Status::AT_DOOR));
        $this->set(1, Status::WAITING);
        $this->assertSame([1, 2], $this->line());

        $this->set(1, Status::ABSENT);
        $this->assertSame(3, $this->take(10));
        $this->assertRefused(Refused::HAS_NUMBER, fn() => $this->set(1, Status::WAITING));
    }

    /**
     * SITUATION: Ana calls number 1 at 10:00:00, marks it absent at 10:01:00
     * by mistake, and presses "desfazer".
     * EXPECTED: it is at the door again, still with the deadline of 10:02:00,
     * as if the mistake had not happened. It cannot be undone twice, nor after
     * something else happened to the number.
     */
    public function testUndoPutsBackWhatWasThere(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $before = $this->row(1);
        $this->clock->moveTo('2099-03-01 10:01:00');
        $this->set(1, Status::ABSENT);
        $line = (int) $this->view->lastChange(self::EVENT, self::QUEUE, 1)['id'];

        $this->queues->undo(self::EVENT, self::QUEUE, $line, $this->ana);

        $after = $this->row(1);
        foreach (['status', 'chamada_em', 'espera_ate'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
        $this->assertRefused(Refused::CHANGED, fn() => $this->queues->undo(self::EVENT, self::QUEUE, $line, $this->ana));
    }

    /**
     * SITUATION: a morning at the door: numbers taken, one called and
     * attended, one swapped, one given up.
     * EXPECTED: each change is one line saying who, when, and from what to
     * what, and the queue's version went up by one each time.
     */
    public function testEveryChangeIsInTheHistory(): void
    {
        $version = $this->version();
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::AT_DOOR, true);
        $this->set(1, Status::ATTENDED, false, $this->bruno);
        $this->queues->swap(self::EVENT, self::QUEUE, 20, 2, $this->seen(2), new Actor(null, 'equipe20'));
        $this->queues->giveUp(self::EVENT, self::QUEUE, 20, 3, $this->seen(3), new Actor(null, 'equipe20'));

        $this->assertSame([
            [1, 'equipe10', 'tirou', null, 0],
            [2, 'equipe20', 'tirou', null, 0],
            [1, 'zzrbac_ana', 'status', 0, 2],
            [1, 'zzrbac_bruno', 'status', 2, 1],
            [2, 'equipe20', 'trocou', 0, 4],
            [3, 'equipe20', 'tirou', null, 0],
            [3, 'equipe20', 'desistiu', 0, 4],
        ], array_map(static fn(array $l): array => [
            (int) $l['senha'], $l['usuario'], $l['acao'], $l['de'] === null ? null : (int) $l['de'], (int) $l['para'],
        ], $this->history()));
        $this->assertSame($version + 6, $this->version());
    }

    /**
     * SITUATION: three changes to one number within the same millisecond.
     * EXPECTED: its "seen" goes up each time.
     * WHY: "seen" is how a stale screen is recognised. If two states shared
     * one, an old screen could act on the new state.
     */
    public function testEveryChangeOfANumberIsToldApart(): void
    {
        $this->take(10);
        $seen = [$this->seen(1)];
        foreach ([Status::AT_DOOR, Status::ABSENT, Status::WAITING] as $status) {
            $this->set(1, $status);
            $seen[] = $this->seen(1);
        }
        $sorted = $seen;
        sort($sorted);
        $this->assertSame($sorted, $seen);
        $this->assertCount(4, array_unique($seen));
    }
}
