<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Delivery;
use Baja\Push\Encryptor;
use Baja\Push\Health;
use Baja\Push\Kind;
use Baja\Push\Outbox;
use Baja\Push\Worker;
use Baja\Tests\Push\Support\PushWorld;

/** The queue of messages: the order, what is too late, and what goes wrong. */
final class QueueTest extends PushDbTestCase
{
    /**
     * SITUATION: the organisers write to everybody, then a score is
     * published, then a car is called.
     * EXPECTED: the phone gets the score before the general message. The
     * car's turn has a process of its own; the other one takes it only after
     * five seconds, in case the first is in trouble.
     */
    public function testTheMostUrgentGoesFirst(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 0], ['96BR', 7]]);
        $this->send(Audience::event('96BR'), 'geral');
        $this->send(Audience::teams('96BR', [7]), 'nota', Kind::SCORE);
        $this->send(Audience::teams('96BR', [7]), 'fila', Kind::QUEUE);

        $outbox = $this->outbox();
        $outbox->expand(2);
        $outbox->expand(3);
        $this->assertSame([2], array_map(fn(array $message): int => $message['prioridade'], $this->rows("SELECT prioridade FROM push_envio ORDER BY prioridade LIMIT 1")));
        $this->work();
        $this->assertEqualsCanonicalizing(['nota', 'geral'], $this->titles($phone));
        $this->work(worker: $this->worker(process: Worker::QUEUES));
        $this->assertContains('fila', $this->titles($phone));

        $this->send(Audience::teams('96BR', [7]), 'fila 2', Kind::QUEUE);
        $this->work();
        $this->assertNotContains('fila 2', $this->titles($phone));
        $this->ahead += 6 * self::SECOND;
        $this->work();
        $this->assertContains('fila 2', $this->titles($phone));
    }

    /**
     * SITUATION: 100 phones wait for a general message when a score comes.
     * EXPECTED: the score is the next thing sent, not the 101st.
     */
    public function testAScoreDoesNotWaitForALongMessageToEnd(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->phones->phone($this->con, 'fast', [['96BR', 0]]);
        }
        $phone = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $general = $this->send(Audience::event('96BR'));
        $worker = $this->worker();
        $worker->work();
        $this->send(Audience::teams('96BR', [7]), 'nota', Kind::SCORE);
        for ($i = 0; $this->phones->received($phone) === [] && $i < 200; $i++) {
            $worker->work();
        }
        $this->assertLessThan(100, (int) $this->message($general)['entregues']);
        $this->work(worker: $worker);
        $this->assertSame('terminada', $this->message($general)['estado']);
    }

    /**
     * SITUATION: a title and a text pasted with characters that show nothing,
     * as long as they may be. In JSON each would take six bytes, and the
     * message would be too long for a push service.
     * EXPECTED: it arrives, without them. The line break stays.
     */
    public function testCharactersThatShowNothingAreLeftOut(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $this->notifications->send(Audience::event('96BR'), "Bo\x01xes" . str_repeat("\x02", 115), "um\ndois" . str_repeat("\x1f", 393), '/evento?evt=96BR');
        $this->work();
        $this->assertSame([['Boxes', "um\ndois"]], array_map(fn(array $message): array => [$message['title'], $message['text']], $this->phones->received($phone)));

        $this->expectException(\InvalidArgumentException::class);
        $this->notifications->send(Audience::event('96BR'), "\x01", 'Texto', '/evento?evt=96BR');
    }

    /** Each kind is worth sending for its own time, and dropped after it. */
    public function testWhatIsLateIsDropped(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        foreach ([[Kind::QUEUE, 5], [Kind::SCORE, 120], [Kind::GENERAL, 360]] as [$kind, $minutes]) {
            $id = $this->send(Audience::teams('96BR', [7]), "tarde {$kind->value}", $kind);
            $this->ahead += $minutes * self::MINUTE + self::SECOND;
            $this->work();
            $this->assertSame(['aparelhos' => 1, 'descartados' => 1], $this->counts($id));

            $this->send(Audience::teams('96BR', [7]), "a tempo {$kind->value}", $kind);
            $this->ahead += $minutes * self::MINUTE - self::MINUTE;
            $this->work();
        }
        $this->assertSame(['a tempo fila', 'a tempo nota', 'a tempo geral'], $this->titles($phone));
    }

    /**
     * SITUATION: the worker took 3 phones' messages and was killed before
     * sending. (Or after sending and before writing it down: it cannot be
     * known which.)
     * EXPECTED: nothing for a minute, in case it is only slow; then another
     * one sends them. Nothing is lost.
     */
    public function testAWorkerKilledHalfWay(): void
    {
        $phones = array_map(fn(): int => $this->phones->phone($this->con, follows: [['96BR', 0]]), range(1, 3));
        $id = $this->send(Audience::event('96BR'));
        $killed = $this->outbox();
        $killed->expand(3);
        $this->assertCount(3, $killed->claim(3, 10));

        $this->work();
        $this->assertSame(0, $this->phones->requests());
        $this->ahead += Outbox::LEASE_MS + self::SECOND;
        $this->work();
        foreach ($phones as $phone) {
            $this->assertCount(1, $this->phones->received($phone));
        }
        $this->assertSame(['aparelhos' => 3, 'entregues' => 3], $this->counts($id));
        $this->assertSame('terminada', $this->message($id)['estado']);
    }

    /** What was being prepared when it was killed is prepared again: MySQL undid it. */
    public function testAWorkerKilledWhilePreparing(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $this->send(Audience::event('96BR'));
        $this->con->beginTransaction();
        $this->outbox()->expand(3);
        $this->con->rollBack();
        $this->work();
        $this->assertCount(1, $this->phones->received($phone));
    }

    /**
     * SITUATION: the real program, scripts/push-worker.php, runs twice at the
     * same time (somebody started a second one by hand), with 300 phones.
     * EXPECTED: each phone gets each message exactly once. And when told to
     * stop, both stop within 20 seconds.
     *
     * WHY 20 SECONDS, when one worker alone stops at once: a process with
     * nothing to do sleeps in Redis, and a worker that is told to stop wakes
     * its processes with a tap (Baja\Push\Wake). Two workers share the taps,
     * and each tap wakes only one process. It may wake one of the other
     * worker, which was not told to stop yet and goes back to sleep; or the
     * two taps may become one. Then a process sleeps on until it looks by
     * itself, after 15 seconds (Worker::SAFETY_SECONDS).
     *
     * That is fine: Docker waits 20 seconds before it kills the worker
     * (stop_grace_period in docker-compose.yml), and normally only one runs.
     */
    public function testTwoWorkersAtOnce(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->phones->phone($this->con, 'fast', [['96BR', 0]]);
        }
        $watched = array_map(fn(): int => $this->phones->phone($this->con, follows: [['96BR', 0]]), range(1, 5));
        $ids = [$this->send(Audience::event('96BR'), 'um'), $this->send(Audience::event('96BR'), 'dois')];

        $settings = PushWorld::settings();
        $env = ['PUSH_MODO' => 'real', 'PUSH_VAPID_PUBLIC_KEY' => $settings->publicKey, 'PUSH_VAPID_PRIVATE_KEY' => $settings->privateKey, 'PUSH_CONTACT' => $settings->contact] + getenv();
        $log = tempnam(sys_get_temp_dir(), 'push');
        $start = fn() => proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/scripts/push-worker.php'], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env);
        $processes = [$start(), $start()];
        $isDone = fn(): bool => $this->rows("SELECT 1 FROM push_mensagem WHERE evento_id = '96BR' AND estado <> 'terminada'") === [];
        for ($i = 0; $i < 300 && !$isDone(); $i++) {
            usleep(100_000);
        }
        $stoppedAt = microtime(true);
        array_map(fn($process) => proc_terminate($process, SIGTERM), $processes);
        for ($i = 0; $i < 200 && array_filter($processes, fn($process): bool => proc_get_status($process)['running']) !== []; $i++) {
            usleep(100_000);
        }
        $tookToStop = microtime(true) - $stoppedAt;
        array_map(fn($process) => proc_terminate($process, SIGKILL), $processes);

        $said = (string) file_get_contents($log);
        unlink($log);
        $this->assertSame(610, $this->phones->requests(), $said);
        foreach ($ids as $id) {
            $this->assertSame(['aparelhos' => 305, 'entregues' => 305], $this->counts($id), $said);
        }
        foreach ($watched as $phone) {
            $this->assertEqualsCanonicalizing(['um', 'dois'], $this->titles($phone));
        }
        $this->assertLessThan(20, $tookToStop, $said);
    }

    /**
     * SITUATION: the push service is down.
     * EXPECTED: tried again after 10 s, 1 min and 5 min, then given up. The
     * phone is kept: it is not its fault.
     */
    public function testAPushServiceThatIsDown(): void
    {
        $phone = $this->phones->phone($this->con, 'down', [['96BR', 0]]);
        $id = $this->send(Audience::event('96BR'));
        $this->work();
        $this->assertSame(1, $this->phones->requests());
        foreach ([[9, 1], [2, 2], [58, 2], [3, 3], [297, 3], [4, 4]] as [$seconds, $requests]) {
            $this->ahead += $seconds * self::SECOND;
            $this->work();
            $this->assertSame($requests, $this->phones->requests(), "after $seconds s more");
        }
        $this->assertSame(['aparelhos' => 1, 'falharam' => 1], $this->counts($id));
        $this->assertSame('terminada', $this->message($id)['estado']);
        $this->assertTrue($this->exists($phone));
    }

    /** It works the second time; and one that says "in 2 s" is asked again no earlier than our own 10 s. */
    public function testAPushServiceThatRecovers(): void
    {
        $flaky = $this->phones->phone($this->con, 'flaky', [['96BR', 0]]);
        $busy = $this->phones->phone($this->con, 'busy', [['96BR', 0]]);
        $id = $this->send(Audience::event('96BR'));
        $this->work();
        $this->assertSame([], $this->phones->received($flaky));
        $this->ahead += 11 * self::SECOND;
        $this->work();
        $this->assertCount(1, $this->phones->received($flaky));
        $this->assertCount(1, $this->phones->received($busy));
        $this->assertSame(['aparelhos' => 2, 'entregues' => 2], $this->counts($id));
    }

    /**
     * SITUATION: 200 phones, and their push service is down.
     * EXPECTED: after some failures in a row it is left alone for 30 s,
     * instead of getting 200 requests that cannot work.
     */
    public function testAServiceThatKeepsFailingIsLeftAlone(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->phones->phone($this->con, 'down', [['96BR', 0]]);
        }
        $this->send(Audience::event('96BR'));
        $worker = $this->worker();
        $this->work(worker: $worker);
        $this->assertLessThan(100, $first = $this->phones->requests());
        $this->work(worker: $worker);
        $this->assertSame($first, $this->phones->requests());
        $this->ahead += 31 * self::SECOND;
        $this->work(worker: $worker);
        $this->assertGreaterThan($first, $this->phones->requests());
    }

    /**
     * SITUATION: two phones of the same push service, at different hosts. One
     * host does not answer, ten times in a row.
     * EXPECTED: that host rests. The other one's messages go on being taken.
     */
    public function testAHostThatFailsHoldsUpNoOther(): void
    {
        // Nothing listens there, so each request fails at once.
        PushWorld::env('PUSH_FAKE_SERVICE', 'http://127.0.0.1:1');
        $delivery = new Delivery(Encryptor::with(PushWorld::settings()), 2, $this->now(...), function (string $line): void {
            $this->log[] = $line;
        });
        $browser = $this->phones->browser();
        $row = ['mensagem_id' => 1, 'aparelho_id' => 1, 'tentativas' => 0, 'tipo' => 'geral', 'titulo' => 'T', 'texto' => 'T', 'link' => '/', 'vale_ate' => $this->now() + self::MINUTE,
            'endereco' => 'http://127.0.0.1:1/send/ok/1', 'p256dh' => $browser['p256dh'], 'auth' => $browser['auth'], 'servico' => 'apple'];
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame([], $delivery->paused());
            $delivery->send($row);
            for ($over = [], $j = 0; $over === [] && $j < 200; $j++) {
                $over = $delivery->tick();
            }
            $this->assertCount(1, $over);
        }
        $this->assertSame(['127.0.0.1:1'], $delivery->paused());

        [$resting, $fine] = [$this->phones->phone($this->con, follows: [['96BR', 0]]), $this->phones->phone($this->con, follows: [['96BR', 0]])];
        foreach ([$resting => 'zz-one', $fine => 'zz-two'] as $id => $host) {
            $this->con->exec("UPDATE push_aparelho SET endereco = 'https://$host.push.apple.com/zz-teste-$id' WHERE id = $id");
        }
        $this->send(Audience::event('96BR'));
        $outbox = new Outbox($this->con, PushWorld::settings(), $this->now(...));
        $outbox->expand(Kind::GENERAL->priority());
        $claimed = $outbox->claim(Kind::GENERAL->priority(), 10, ['zz-one.push.apple.com']);
        $this->assertSame([$fine], array_map(intval(...), array_column($claimed, 'aparelho_id')));
    }

    /** A push service that takes 20 s is given 8, and holds up nobody else's message. */
    public function testASlowPushService(): void
    {
        $slow = $this->phones->phone($this->con, 'slow', [['96BR', 7]]);
        $fine = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $worker = $this->worker();
        $held = $this->send(Audience::teams('96BR', [7]), 'presa');
        // Until the request is there: the made-up service then has one process
        // less, and gives what comes next to another one.
        for ($i = 0; $this->phones->requests() === 0 && $i < 100; $i++) {
            $worker->work();
        }
        $start = microtime(true);
        $id = $this->send(Audience::event('96BR'));
        while ($this->phones->received($fine) === [] && microtime(true) - $start < 5) {
            $worker->work();
        }
        $this->assertLessThan(3, microtime(true) - $start);
        $this->work(worker: $worker);
        $this->assertLessThan(12, microtime(true) - $start);
        $this->assertSame(['aparelhos' => 1, 'entregues' => 1], $this->counts($id));
        $this->assertSame('enviando', $this->message($held)['estado'], 'to be tried again');
        $this->assertTrue($this->exists($slow));
    }

    /** The alarm: when a process is dead, or something waits too long. */
    public function testTheAlarm(): void
    {
        $problems = fn(): array => (new Health($this->con, $this->now()))->problems();
        $this->con->exec('DELETE FROM push_processo');
        $this->assertCount(2, $problems(), 'neither process ever ran');
        $alive = function (): void {
            (new Health($this->con, $this->now()))->seen(Worker::QUEUES);
            (new Health($this->con, $this->now()))->seen(Worker::GENERAL);
        };
        $alive();
        $this->assertSame([], $problems());

        $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $this->send(Audience::teams('96BR', [7]), kind: Kind::QUEUE);
        $this->send(Audience::teams('96BR', [7]), kind: Kind::SCORE);
        $this->ahead += 61 * self::SECOND;
        $this->assertCount(3, $problems(), 'both processes silent for a minute, and a car waits for its notice');
        $alive();
        $this->assertSame(['1 message(s) waiting for more than 1 min (queues)'], $problems());
        $this->ahead += 10 * self::MINUTE;
        $alive();
        $this->assertCount(2, $problems());
    }

    private function outbox(): Outbox
    {
        return new Outbox($this->con, PushWorld::settings(), $this->now(...));
    }
}
