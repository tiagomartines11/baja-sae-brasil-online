<?php
declare(strict_types=1);

namespace Baja\Push;

use Propel\Runtime\Connection\ConnectionInterface;
use Throwable;

/**
 * One of the two processes that send (scripts/push-worker.php starts both):
 *
 *   fila    only the cars' turns, so that nothing else ever stands in front
 *   geral   everything else: scores first, then what the organisers write.
 *           Takes a turn too, if it has waited, should "fila" be in trouble.
 *
 * WAITING COSTS ALMOST NOTHING. With nothing to do, a process sleeps in
 * Redis until Wake::tap(). A tap may be lost, so MySQL is also asked every
 * SAFETY_SECONDS; and when Redis is down, every NO_REDIS_SECONDS, because
 * the queue must work without it. docs/notificacoes.md has the measures.
 */
final class Worker
{
    public const QUEUES = 'fila';
    public const GENERAL = 'geral';

    private const SAFETY_SECONDS = 15;
    private const NO_REDIS_SECONDS = 2;
    /** While sending, how often to look for something newer and more urgent. */
    private const LOOK_EVERY_MS = 250;
    /** "geral" leaves a car's turn to "fila" for this long. */
    private const HELP_AFTER_MS = 5_000;
    private const SWEEP_EVERY_MS = 30_000;
    private const DAY_MS = 86_400_000;

    private Outbox $outbox;
    private Delivery $delivery;
    private bool $stops = false;
    /** @var array<string, int> job => when it was last done */
    private array $doneAt = [];

    /** @param \Closure(string): void $log */
    public function __construct(
        private string $name,
        private ConnectionInterface $con,
        private Settings $settings,
        private Wake $wake,
        private \Closure $log,
        /** Called about once a minute by "geral", with what is wrong. */
        private ?Heartbeat $heartbeat = null,
        /** @var ?\Closure(): int the tests have a clock of their own */
        private ?\Closure $nowMs = null,
    ) {
        $this->nowMs ??= Notifications::nowMs(...);
        $this->outbox = new Outbox($con, $settings, $this->nowMs);
        if ($settings->canSend()) {
            $this->delivery = new Delivery(Encryptor::with($settings), $name === self::QUEUES ? 5 : 8, $this->nowMs, $log);
        }
    }

    /** Finishes what is on its way, takes nothing new. */
    public function stop(): void
    {
        $this->stops = true;
    }

    /** Works until this time, or until stop(). */
    public function run(int $untilMs): void
    {
        $this->outbox->dropForeign();
        while (!$this->stops && ($this->nowMs)() < $untilMs) {
            $this->chores();
            if (!$this->work()) {
                $this->wait($untilMs);
            }
        }
        while (isset($this->delivery) && $this->delivery->inFlight() > 0) {
            $this->outbox->finish($this->delivery->tick());
        }
    }

    /**
     * One round.
     *
     * @return bool whether there may be more to do right away
     */
    public function work(): bool
    {
        $taken = 0;
        if ($this->isDue('look', self::LOOK_EVERY_MS) || !$this->isBusy()) {
            foreach ($this->priorities() as $priority => $olderThanMs) {
                $taken += $this->outbox->expand($priority, $olderThanMs);
            }
        }
        if (!isset($this->delivery)) {
            return false;
        }
        // Refilled when half empty: one query for many rows, not one for each.
        $atOnce = $this->name === self::QUEUES ? 20 : 40;
        if ($this->delivery->inFlight() <= intdiv($atOnce, 2)) {
            foreach ($this->priorities() as $priority => $olderThanMs) {
                $free = $atOnce - $this->delivery->inFlight();
                if ($free < 1) {
                    break;
                }
                $rows = $this->outbox->claim($priority, $free, $this->delivery->paused(), $olderThanMs);
                $taken += count($rows);
                array_walk($rows, fn(array $row) => $this->delivery->send($row));
            }
        }
        $over = $this->delivery->tick();
        $this->outbox->finish($over);
        // Something ended: there is room, and nobody has looked for more yet.
        return $taken > 0 || $over !== [] || $this->isBusy();
    }

    private function isBusy(): bool
    {
        return isset($this->delivery) && $this->delivery->inFlight() > 0;
    }

    /** @return array<int, int> priority => how long a message must have waited for this process to take it */
    private function priorities(): array
    {
        return $this->name === self::QUEUES ? [1 => 0] : [1 => self::HELP_AFTER_MS, 2 => 0, 3 => 0];
    }

    private function wait(int $untilMs): void
    {
        $now = ($this->nowMs)();
        $ms = min(self::SAFETY_SECONDS * 1000, $untilMs - $now);
        $next = isset($this->delivery) ? $this->outbox->nextAt(array_keys($this->priorities())) : null;
        if ($next !== null) {
            // A repeat is due soon. At least a second: what is due already and
            // was not taken belongs to a push service that is resting.
            $ms = min($ms, max(1000, $next - $now));
        }
        if ($ms <= 0) {
            return;
        }
        if (!$this->wake->wait($this->name, max(1, (int) ceil($ms / 1000)))) {
            usleep(1000 * min($ms, self::NO_REDIS_SECONDS * 1000));
        }
    }

    private function chores(): void
    {
        $health = new Health($this->con, ($this->nowMs)());
        if ($this->isDue('seen', Health::SEEN_EVERY_MS)) {
            $health->seen($this->name);
        }
        if ($this->isDue('sweep', self::SWEEP_EVERY_MS)) {
            $this->outbox->sweep();
        }
        if ($this->name !== self::GENERAL) {
            return;
        }
        if ($this->isDue('heartbeat', 60_000) && $this->heartbeat !== null) {
            $this->heartbeat->beat([...$this->settings->problems(), ...$health->problems()]);
        }
        if ($this->isDue('cleanup', self::DAY_MS)) {
            // Each new process does it once; it finds nothing, at no cost.
            $deleted = (new Cleanup($this->con, ($this->nowMs)()))->run();
            if (array_sum($deleted) > 0) {
                ($this->log)('cleaned: ' . json_encode($deleted));
            }
        }
    }

    private function isDue(string $job, int $everyMs): bool
    {
        $now = ($this->nowMs)();
        if ($now - ($this->doneAt[$job] ?? 0) < $everyMs) {
            return false;
        }
        $this->doneAt[$job] = $now;
        return true;
    }
}
