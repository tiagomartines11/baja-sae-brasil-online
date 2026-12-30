<?php
declare(strict_types=1);

namespace Baja\Fila;

use DateTimeImmutable;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/** One queue as it is stored, with what its event says about it. */
final class Queue
{
    public function __construct(
        public readonly string $eventoId,
        public readonly int $id,
        public readonly string $name,
        public readonly Schedule $schedule,
        /** A team may exchange its number for one at the end of the queue. */
        public readonly bool $allowsSwap,
        /** A car may hold more than one number at a time. */
        public readonly bool $allowsMultiple,
        /** The next car may be called while another is still awaited at the door. */
        public readonly bool $callsWhileWaiting,
        /** How long a called car has to arrive; null for no limit. */
        public readonly ?int $waitSeconds,
        public readonly int $version,
        public readonly string $eventTitle,
        public readonly bool $eventFinished,
        public readonly bool $eventIsTest,
    ) {
    }

    public static function find(ConnectionInterface $con, string $eventoId, int $id): ?self
    {
        return self::read($con, $eventoId, $id, '');
    }

    /**
     * The queue, held until the transaction ends: whoever else wants to change
     * it waits here. It must be the transaction's FIRST statement. MySQL shows
     * a transaction the database as it was at its first plain read, and that
     * has to happen after the waiting, or two teams would get the same number.
     */
    public static function lock(ConnectionInterface $con, string $eventoId, int $id): ?self
    {
        return self::read($con, $eventoId, $id, ' FOR UPDATE');
    }

    public function isOpenAt(DateTimeImmutable $now): bool
    {
        return !$this->eventFinished && $this->schedule->isOpenAt($now);
    }

    private static function read(ConnectionInterface $con, string $eventoId, int $id, string $lock): ?self
    {
        $statement = $con->prepare("SELECT * FROM fila WHERE evento_id = ? AND fila_id = ?$lock");
        $statement->execute([$eventoId, $id]);
        $row = $statement->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;
        // MySQL finds 26BR when asked for 26br; an address is written one way only.
        if ($row === null || $row['evento_id'] !== $eventoId) {
            return null;
        }
        $statement = $con->prepare('SELECT titulo, finalizado, teste FROM evento WHERE evento_id = ?');
        $statement->execute([$eventoId]);
        $event = $statement->fetchAll(PDO::FETCH_ASSOC)[0];
        return self::fromRow($row, (string) $event['titulo'], (bool) $event['finalizado'], (bool) $event['teste']);
    }

    /** @param array<string, mixed> $row a row of `fila` */
    public static function fromRow(array $row, string $eventTitle, bool $eventFinished, bool $eventIsTest): self
    {
        $time = static fn(?string $stored): ?DateTimeImmutable => $stored === null ? null : new DateTimeImmutable($stored);
        $wait = (int) ($row['tempo_espera'] ?? 0);
        return new self(
            (string) $row['evento_id'],
            (int) $row['fila_id'],
            (string) $row['nome'],
            new Schedule((int) $row['status'], $time($row['abertura_programada']), $time($row['fechamento_programado'])),
            (bool) $row['permite_troca'],
            (bool) $row['permite_multiplas'],
            (bool) $row['permite_chamada_espera'],
            $wait > 0 ? $wait : null,
            (int) $row['versao'],
            $eventTitle,
            $eventFinished,
            $eventIsTest,
        );
    }
}
