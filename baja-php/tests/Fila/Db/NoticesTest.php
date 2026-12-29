<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Tests\Push\Support\PushWorld;
use Baja\Fila\Refused;
use Baja\Fila\Status;
use Baja\Url;

/**
 * The phone notifications of a queue. A team follows its car in the app; the
 * queue writes each notice to the queue of phone notifications, and another
 * program sends it (tests/Push). Here nothing is sent: messages() is what is
 * waiting to be, and becomes() pretends that the other program did its work.
 *
 * There are two: "Sua vez está chegando", to the first five in line, and
 * "Cadê você?", to a car that is being waited for at the door.
 */
final class NoticesTest extends FilaDbTestCase
{
    /** @return list<array<string, mixed>> the messages of this event not cancelled, in order */
    private function messages(): array
    {
        return $this->rows("SELECT * FROM push_mensagem WHERE evento_id = '96BR' AND estado <> 'cancelada' ORDER BY id");
    }

    /** The worker finished with everything there is, this way. */
    private function becomes(array $counts, string $state = 'terminada'): void
    {
        $set = implode('', array_map(static fn(string $column, int $n): string => ", $column = $n", array_keys($counts), $counts));
        $this->con->exec("UPDATE push_mensagem SET estado = '$state'$set WHERE evento_id = '96BR' AND estado = 'nova'");
    }

    /** @return list<string> "vez 3" for each notice stored that was not cancelled, in order */
    private function inTable(string $state = ''): array
    {
        return array_map(
            static fn(array $row): string => $row['tipo'] . ' ' . $row['senha'],
            array_values(array_filter(
                $this->rows("SELECT * FROM fila_aviso WHERE evento_id = '96BR' AND fila_id = 1 ORDER BY id"),
                static fn(array $row): bool => $state === '' ? $row['estado'] !== 'cancelado' : $row['estado'] === $state
            ))
        );
    }

    /**
     * SITUATION: eight teams take numbers the night before. In the morning the
     * first car is attended.
     * EXPECTED: nothing at night. In the morning the next five (2 to 6) are
     * told, and with each car attended, one more.
     * WHY: telling somebody at 22:00 to go to the entrance would be wrong.
     */
    public function testTheNextFiveAreToldOnlyWhileCarsAreBeingCalled(): void
    {
        for ($car = 1; $car <= 8; $car++) {
            $this->take($car);
        }
        $this->assertSame([], $this->inTable());

        $this->set(1, Status::ATTENDED);
        $this->assertSame(['vez 2', 'vez 3', 'vez 4', 'vez 5', 'vez 6'], $this->inTable());
        $this->set(2, Status::ATTENDED);
        $this->assertContains('vez 7', $this->inTable());
        $this->assertNotContains('vez 8', $this->inTable());
    }

    /**
     * SITUATION: number 2 was told its turn is coming. It is then marked
     * absent by mistake and put back in the line.
     * EXPECTED: it is not told again by itself. The manager's button can.
     */
    public function testEachNumberIsToldOnceByItself(): void
    {
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::ATTENDED);
        $this->becomes(['aparelhos' => 1, 'entregues' => 1]);
        $this->set(2, Status::ABSENT);
        $this->set(2, Status::WAITING);
        $this->assertCount(1, $this->messages());

        $this->queues->notify(self::EVENT, self::QUEUE, 2, $this->seen(2));
        $this->becomes(['aparelhos' => 1, 'entregues' => 1]);
        $this->assertSame(1, $this->queues->notifyNext(self::EVENT, self::QUEUE));
        $this->assertCount(3, $this->messages());
    }

    /**
     * SITUATION: car 10 is called to the door at 10:00:00 with two minutes.
     * EXPECTED: "Cadê você?" to who follows car 10 in this event, naming the
     * number, the queue and 10:02:00, and dropped if it cannot leave by then.
     * Tapping it opens that queue in the app.
     */
    public function testACalledCarIsToldTheDeadline(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        [$message] = $this->messages();
        $this->assertSame('⚠️ Cadê você?', $message['titulo']);
        $this->assertSame('Sua senha 1 da fila ICTS foi chamada. Você tem até as 10:02:00 para se apresentar na entrada da prova.', $message['texto']);
        $this->assertSame(['fila', '96BR', '[10]'], [$message['tipo'], $message['evento_id'], $message['equipes']]);
        $this->assertSame(Url::subdomain('app', '/fila?evt=96BR&fila=1'), $message['link']);
        $this->assertSame(120_000, $message['vale_ate'] - $message['criada_em']);
    }

    /** With no deadline a call is worth 5 minutes, and "sua vez" 10. */
    public function testForHowLongANoticeIsWorthSending(): void
    {
        $this->configure(['tempo_espera' => null]);
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::AT_DOOR);
        $lasts = [];
        foreach ($this->messages() as $message) {
            $lasts[$message['titulo']] = ($message['vale_ate'] - $message['criada_em']) / 60_000;
        }
        $this->assertEquals(['⚠️ Cadê você?' => 5, '🏁 Sua vez está chegando!' => 10], $lasts);
    }

    /**
     * SITUATION: a car is called and the manager undoes it before the notice
     * went out.
     * EXPECTED: the team is not told to come.
     */
    public function testANoticeThatIsNoLongerTrueIsNotSent(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $this->set(1, Status::WAITING);
        $this->assertSame([], array_filter($this->messages(), static fn(array $m): bool => str_contains($m['titulo'], 'Cadê')));
    }

    /** What already reached the phone cannot be taken back, and the page goes on saying that it was sent. */
    public function testANoticeThatWasSentStaysSent(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $this->becomes(['aparelhos' => 1, 'entregues' => 1]);
        $this->set(1, Status::WAITING);
        $this->assertContains('chamada 1', $this->inTable());
    }

    /** A refused action tells nobody anything: its notice was never stored. */
    public function testARefusedActionSendsNothing(): void
    {
        $this->take(10);
        $old = $this->seen(1);
        $this->set(1, Status::ABSENT);
        $before = $this->inTable();
        $this->assertRefused(Refused::CHANGED, fn() => $this->queues->setStatus(self::EVENT, self::QUEUE, 1, Status::ATTENDED, $old, false, $this->ana));
        $this->assertSame($before, $this->inTable());
    }

    /** @return array{string, ?array<string, mixed>} the state the manager's page shows for number 1's call, and the page's next look */
    private function shown(?string $state = null): array
    {
        $view = $this->view->forManager(self::EVENT, self::QUEUE, $state);
        $mine = array_values(array_filter($view['content']['notices'] ?? [], static fn(array $n): bool => $n['number'] === 1 && $n['kind'] === 'called'));
        return [$mine[0]['state'] ?? 'nothing new', $view['state']];
    }

    /**
     * SITUATION: the worker sent the notice, or could not, or nobody follows
     * the car.
     * EXPECTED: the manager's page says which, without the queue changing.
     */
    public function testTheManagerSeesWhatBecameOfIt(): void
    {
        $cases = [
            'sent' => ['aparelhos' => 3, 'entregues' => 1, 'falharam' => 2],
            'no_subscriber' => ['aparelhos' => 0],
            'failed' => ['aparelhos' => 1, 'falharam' => 1],
            'captured' => ['aparelhos' => 2, 'capturados' => 2],
        ];
        $this->take(10);
        foreach ($cases as $expected => $counts) {
            $this->set(1, Status::AT_DOOR);
            [$before, $state] = $this->shown();
            $this->assertSame('pending', $before);
            $this->assertSame('nothing new', $this->shown($state)[0]);
            $this->becomes($counts);
            $this->assertSame($expected, $this->shown($state)[0], 'the page learns of it');
            $this->set(1, Status::WAITING);
        }
        // Gone too late, and only phones that no longer exist.
        $this->set(1, Status::AT_DOOR);
        $this->becomes(['aparelhos' => 1, 'descartados' => 1]);
        $this->assertSame('failed', $this->shown()[0]);
        $this->con->exec("UPDATE push_mensagem SET descartados = 0, removidos = 1 WHERE evento_id = '96BR'");
        $this->con->exec("UPDATE push_mensagem SET entregues = 0, falharam = 0, capturados = 0 WHERE evento_id = '96BR'");
        $this->assertSame('no_subscriber', $this->shown()[0]);
    }

    /**
     * SITUATION: the worker is stopped.
     * EXPECTED: the notice is "pending" for 15 seconds and then "late", never
     * "sent". The page learns of the change although nothing else happened.
     */
    public function testWithTheWorkerStoppedItNeverLooksSent(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        [$first, $state] = $this->shown();
        $this->assertSame('pending', $first);
        $this->clock->moveTo('2099-03-01 10:00:14');
        $this->assertSame('nothing new', $this->shown($state)[0]);
        $this->clock->moveTo('2099-03-01 10:00:16');
        $this->assertSame('late', $this->shown($state)[0]);
        $this->clock->moveTo('2099-03-01 11:00:00');
        $this->assertSame('late', $this->shown()[0]);
    }

    /**
     * SITUATION: 200 phones follow car 1, and their push service takes 20
     * seconds to answer each request.
     * EXPECTED: calling the car takes no longer than with no phone at all,
     * and the push service hears nothing: that is the worker's job.
     */
    public function testAPushServiceInTroubleDoesNotSlowTheQueue(): void
    {
        $this->take(1);
        $this->take(2);
        $phones = PushWorld::start();
        for ($i = 0; $i < 200; $i++) {
            $phones->phone($this->con, 'slow', [['96BR', 1]]);
        }
        $start = hrtime(true);
        $this->set(1, Status::AT_DOOR);
        $ms = (hrtime(true) - $start) / 1e6;
        $this->con->exec("DELETE FROM push_aparelho WHERE servico = 'teste'");

        $this->assertContains('chamada 1', $this->inTable());
        $this->assertSame(0, $phones->requests());
        $this->assertLessThan(500, $ms, 'the slowest acceptable, on a busy test machine; 5 to 20 ms is usual');
    }
}
