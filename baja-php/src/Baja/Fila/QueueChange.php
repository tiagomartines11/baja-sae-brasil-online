<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Evento\EventLock;
use Baja\Evento\EventLocked;
use PDO;
use PDOException;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\StatementInterface;
use Throwable;

/**
 * One change of one queue, done whole or not at all.
 *
 * run() takes the queue's row and keeps it until the change is saved. A second
 * change of the same queue waits there, then sees the result of the first. So
 * inside the work given to run() nothing about the queue can move: what it
 * reads is true until it finishes. Other queues are not held up.
 *
 * Keep the work short, and never call another server from it.
 */
final class QueueChange
{
    public const ATTEMPTS = 5;

    private function __construct(
        public readonly ConnectionInterface $con,
        public readonly Queue $queue,
        public readonly \DateTimeImmutable $now,
        /** The same moment, in milliseconds since 1970, as `senha` keeps them. */
        public readonly int $nowMs,
    ) {
    }

    /**
     * @template T
     * @param callable(self): T $work throws Refused to change nothing
     * @return T
     * @throws Refused
     */
    public static function run(ConnectionInterface $con, \Baja\Rbac\Clock $clock, string $eventoId, int $filaId, callable $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $con->beginTransaction();
            try {
                $queue = Queue::lock($con, $eventoId, $filaId) ?? throw Refused::noSuchQueue();
                // Read after the wait for the lock, so that times follow the order of the changes.
                $now = $clock->now();
                $result = $work(new self($con, $queue, $now, self::milliseconds($now)));
                $con->prepare('UPDATE fila SET versao = versao + 1 WHERE evento_id = ? AND fila_id = ?')->execute([$eventoId, $filaId]);
                $con->commit();
                return $result;
            } catch (Throwable $error) {
                $con->rollBack();
                if ($attempt < self::ATTEMPTS && self::isPassing($error)) {
                    usleep(random_int(5_000, 40_000));
                    continue;
                }
                throw $error;
            }
        }
    }

    /**
     * Nothing about a queue changes after its event ends (Baja\Evento\EventLock).
     *
     * @throws Refused
     */
    public function holdEvent(): void
    {
        self::holdEventOf($this->queue->eventoId);
    }

    /** @throws Refused */
    public static function holdEventOf(string $eventoId): void
    {
        try {
            EventLock::hold($eventoId);
        } catch (EventLocked) {
            throw new Refused(Refused::EVENT_FINISHED, 'Este evento já terminou.');
        }
    }

    public static function milliseconds(\DateTimeImmutable $moment): int
    {
        return (int) $moment->format('Uv');
    }

    /** @param list<mixed> $values */
    public function sql(string $sql, array $values = []): StatementInterface|\PDOStatement
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    /** One number of this queue. @return array<string, mixed> */
    public function number(int $number): array
    {
        return $this->sql('SELECT * FROM senha WHERE evento_id = ? AND fila_id = ? AND senha = ?', [$this->queue->eventoId, $this->queue->id, $number])
            ->fetchAll(PDO::FETCH_ASSOC)[0] ?? throw Refused::noSuchNumber();
    }

    /** @param array<string, mixed> $details */
    public function record(Actor $actor, string $action, ?int $number, ?int $car, ?Status $from, ?Status $to, array $details = [], ?int $at = null): void
    {
        $this->sql(
            'INSERT INTO fila_historico (evento_id, fila_id, senha, equipe_id, quando, user_id, usuario, acao, de, para, detalhes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $this->queue->eventoId, $this->queue->id, $number, $car, $at ?? $this->nowMs, $actor->userId, $actor->name, $action,
                $from?->value, $to?->value,
                $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]
        );
    }

    /** A deadlock or a lock that took too long: the same work may succeed right after. */
    public static function isPassing(Throwable $error): bool
    {
        for (; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof PDOException && in_array($error->errorInfo[1] ?? null, [1205, 1213], true)) {
                return true;
            }
        }
        return false;
    }
}
