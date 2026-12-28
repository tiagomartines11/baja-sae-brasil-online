<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Rbac\Clock;
use Baja\Rbac\SystemClock;
use DateTimeImmutable;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * What each screen shows of a queue. It changes nothing.
 *
 * Each read is one transaction, so its numbers, its version and what is at
 * the door are of the same moment. Every answer carries the version, which
 * goes up with each change, and the server's time, by which the screens count
 * down: a phone's own clock may be minutes off.
 */
final class QueueView
{
    /** The history the manager's page shows. */
    private const HISTORY_LINES = 200;

    public function __construct(
        private ConnectionInterface $con,
        private Clock $clock = new SystemClock(),
    ) {
    }

    public static function forRequest(): self
    {
        return new self(Propel::getWriteConnection('resultados'));
    }

    /**
     * For everybody: numbers, cars and teams, never who did what.
     *
     * @return ?array<string, mixed> null when there is no such queue
     */
    public function publicly(string $eventoId, int $filaId): ?array
    {
        return $this->reading($eventoId, $filaId, function (Queue $queue, DateTimeImmutable $now): array {
            $waiting = [];
            $atDoor = [];
            $called = null;
            foreach ($this->rows($queue, 'AND (s.status IN (0, 2) OR s.chamada_em = (SELECT MAX(chamada_em) FROM senha WHERE evento_id = s.evento_id AND fila_id = s.fila_id))') as $row) {
                $car = ['number' => (int) $row['senha'], 'car' => (int) $row['equipe_id'], 'team' => $row['equipe']];
                $status = Status::from((int) $row['status']);
                if ($status === Status::WAITING) {
                    $waiting[] = $car;
                } elseif ($status === Status::AT_DOOR) {
                    $atDoor[] = $car + ['called_at_ms' => self::int($row['chamada_em']), 'until_ms' => self::int($row['espera_ate'])];
                }
                if ($row['chamada_em'] !== null && ($called === null || (int) $row['chamada_em'] >= $called['called_at_ms'])) {
                    $called = $car + ['called_at_ms' => (int) $row['chamada_em']];
                }
            }
            return $this->heading($queue, $now) + ['called' => $called, 'at_door' => $atDoor, 'waiting' => $waiting];
        });
    }

    /**
     * For who manages the queue: every number, who did what, and the
     * notifications that did not go out.
     *
     * @param ?string $state the "state" of the last answer: when nothing changed since, the answer is only that
     * @return ?array<string, mixed> null when there is no such queue
     */
    public function forManager(string $eventoId, int $filaId, ?string $state = null): ?array
    {
        return $this->reading($eventoId, $filaId, function (Queue $queue, DateTimeImmutable $now) use ($state): array {
            $nowMs = QueueChange::milliseconds($now);
            $place = [$queue->eventoId, $queue->id];
            $stale = $nowMs - Notices::STALE_MS;
            // Sending a notice does not change the queue, so it has marks of its own.
            [$finished, $pending, $overdue] = $this->select(
                'SELECT COALESCE(MAX(terminado_em), 0), COALESCE(SUM(estado = \'pendente\'), 0), COALESCE(SUM(estado = \'pendente\' AND criado_em < ?), 0) FROM fila_aviso WHERE evento_id = ? AND fila_id = ?',
                [$stale, ...$place], PDO::FETCH_NUM
            )[0];
            $current = implode('-', [$queue->version, (int) $queue->isOpenAt($now), $finished, $pending, $overdue]);
            $heading = $this->heading($queue, $now) + ['state' => $current];
            if ($state === $current) {
                return $heading + ['content' => null];
            }

            $numbers = array_map(static fn(array $row): array => [
                'number' => (int) $row['senha'],
                'car' => (int) $row['equipe_id'],
                'team' => $row['equipe'],
                'status' => Status::from((int) $row['status'])->word(),
                'seen' => (int) $row['ts_status'],
                'taken_at_ms' => self::int($row['ts_requisicao']),
                'called_at_ms' => self::int($row['chamada_em']),
                'until_ms' => self::int($row['espera_ate']),
            ], $this->rows($queue));

            $history = array_map(self::historyLine(...), $this->select(
                'SELECT * FROM fila_historico WHERE evento_id = ? AND fila_id = ? ORDER BY id DESC LIMIT ' . self::HISTORY_LINES, $place
            ));

            // The last notice of each number and kind.
            $notices = array_map(static fn(array $row): array => [
                'number' => (int) $row['senha'],
                'kind' => $row['tipo'] === Notices::CALLED ? 'called' : 'coming_up',
                'state' => Notices::WORDS[$row['estado'] === Notices::PENDING && (int) $row['criado_em'] < $stale ? Notices::FAILED : $row['estado']],
                'at_ms' => (int) $row['criado_em'],
            ], $this->select(
                'SELECT a.* FROM fila_aviso a
                   JOIN (SELECT MAX(id) AS id FROM fila_aviso WHERE evento_id = ? AND fila_id = ? AND estado <> \'cancelado\' GROUP BY senha, tipo) last USING (id)
                   JOIN senha s ON s.evento_id = a.evento_id AND s.fila_id = a.fila_id AND s.senha = a.senha AND s.status IN (0, 2)
                  ORDER BY a.senha, a.id', $place
            ));

            $teams = array_map(static fn(array $row): array => ['car' => (int) $row['equipe_id'], 'team' => $row['equipe']],
                $this->select('SELECT equipe_id, equipe FROM equipe WHERE evento_id = ? ORDER BY equipe_id', [$queue->eventoId]));

            return $heading + ['content' => ['numbers' => $numbers, 'history' => $history, 'notices' => $notices, 'teams' => $teams]];
        });
    }

    /**
     * For a team: its own open numbers, as the server has them now.
     *
     * @return ?array<string, mixed> null when there is no such queue
     */
    public function forTeam(string $eventoId, int $filaId, int $car): ?array
    {
        return $this->reading($eventoId, $filaId, function (Queue $queue, DateTimeImmutable $now) use ($car): array {
            $numbers = [];
            $last = null;
            foreach ($this->rows($queue, 'AND s.equipe_id = ?', [$car]) as $row) {
                $status = Status::from((int) $row['status']);
                $number = [
                    'number' => (int) $row['senha'],
                    'status' => $status->word(),
                    'seen' => (int) $row['ts_status'],
                    'until_ms' => self::int($row['espera_ate']),
                ];
                if ($status->isOpen()) {
                    $numbers[] = $number;
                } elseif ($last === null || $number['seen'] >= $last['seen']) {
                    $last = $number;
                }
            }
            $team = $this->select('SELECT equipe FROM equipe WHERE evento_id = ? AND equipe_id = ?', [$queue->eventoId, $car])[0]['equipe'] ?? null;
            return $this->heading($queue, $now) + ['car' => $car, 'team' => $team, 'numbers' => $numbers, 'last_ended' => $last];
        });
    }

    /**
     * The queues of these events that are open or will open, for the public
     * list; or every queue of one event.
     *
     * @param list<string> $programas SitePrograma::programas(); not used with $eventoId
     * @return list<array<string, mixed>>
     */
    public function list(array $programas, ?string $eventoId = null): array
    {
        $now = $this->clock->now();
        [$where, $values] = $eventoId !== null
            ? ['f.evento_id = ?', [$eventoId]]
            : ['f.status <> 0 AND COALESCE(e.finalizado, 0) = 0 AND e.programa_id IN (' . implode(',', array_fill(0, count($programas), '?')) . ')', $programas];
        $list = [];
        foreach ($this->select(
            "SELECT f.*, e.titulo, e.finalizado FROM fila f JOIN evento e USING (evento_id) WHERE $where ORDER BY e.em_andamento DESC, e.ano DESC, e.titulo, f.evento_id, f.fila_id",
            $values
        ) as $row) {
            $queue = Queue::fromRow($row, (string) $row['titulo'], (bool) $row['finalizado']);
            if ($eventoId !== null || $queue->isOpenAt($now) || $queue->schedule->willOpenAt($now) !== null) {
                $list[] = $this->describe($queue, $now);
            }
        }
        return $list;
    }

    /**
     * How many cars each queue of an event has in line and at the door, for
     * the event's page. A queue without any is not in the answer.
     *
     * @return array<int, array{waiting: int, at_door: int}> by the queue's id
     */
    public function counts(string $eventoId): array
    {
        $counts = [];
        foreach ($this->select(
            'SELECT fila_id, SUM(status = ?) AS waiting, SUM(status = ?) AS at_door FROM senha WHERE evento_id = ? AND status IN (?, ?) GROUP BY fila_id',
            [Status::WAITING->value, Status::AT_DOOR->value, $eventoId, Status::WAITING->value, Status::AT_DOOR->value]
        ) as $row) {
            $counts[(int) $row['fila_id']] = ['waiting' => (int) $row['waiting'], 'at_door' => (int) $row['at_door']];
        }
        return $counts;
    }

    /** Who changed this number last, to say so to whom was refused. @return ?array<string, mixed> */
    public function lastChange(string $eventoId, int $filaId, ?int $number): ?array
    {
        $rows = $number === null
            ? $this->select('SELECT * FROM fila_historico WHERE evento_id = ? AND fila_id = ? ORDER BY id DESC LIMIT 1', [$eventoId, $filaId])
            : $this->select('SELECT * FROM fila_historico WHERE evento_id = ? AND fila_id = ? AND senha = ? ORDER BY id DESC LIMIT 1', [$eventoId, $filaId, $number]);
        return $rows === [] ? null : self::historyLine($rows[0]);
    }

    /** @return array<string, mixed> */
    public function describe(Queue $queue, DateTimeImmutable $now): array
    {
        $ms = static fn(?DateTimeImmutable $time): ?int => $time === null ? null : QueueChange::milliseconds($time);
        return [
            'event' => ['id' => $queue->eventoId, 'title' => $queue->eventTitle, 'finished' => $queue->eventFinished],
            'id' => $queue->id,
            'name' => $queue->name,
            'open' => $queue->isOpenAt($now),
            'opens_at_ms' => $queue->eventFinished ? null : $ms($queue->schedule->willOpenAt($now)),
            'closes_at_ms' => $queue->eventFinished ? null : $ms($queue->schedule->willCloseAt($now)),
            'allows_swap' => $queue->allowsSwap,
            'allows_multiple' => $queue->allowsMultiple,
            'calls_while_waiting' => $queue->callsWhileWaiting,
            'wait_seconds' => $queue->waitSeconds,
        ];
    }

    /** @return array<string, mixed> */
    private function heading(Queue $queue, DateTimeImmutable $now): array
    {
        return [
            'queue' => $this->describe($queue, $now),
            'version' => $queue->version,
            'server_time_ms' => QueueChange::milliseconds($now),
        ];
    }

    /**
     * @template T
     * @param callable(Queue, DateTimeImmutable): T $read
     * @return ?T
     */
    private function reading(string $eventoId, int $filaId, callable $read): mixed
    {
        $this->con->beginTransaction();
        try {
            $queue = Queue::find($this->con, $eventoId, $filaId);
            // After the first read, which is the moment the answer shows.
            return $queue === null ? null : $read($queue, $this->clock->now());
        } finally {
            $this->con->commit();
        }
    }

    /** @param list<mixed> $values @return list<array<string, mixed>> */
    private function rows(Queue $queue, string $and = '', array $values = []): array
    {
        return $this->select(
            "SELECT s.*, e.equipe FROM senha s LEFT JOIN equipe e ON e.evento_id = s.evento_id AND e.equipe_id = s.equipe_id
              WHERE s.evento_id = ? AND s.fila_id = ? $and ORDER BY s.senha",
            [$queue->eventoId, $queue->id, ...$values]
        );
    }

    /** @param list<mixed> $values @return list<array<mixed>> */
    private function select(string $sql, array $values, int $mode = PDO::FETCH_ASSOC): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll($mode);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function historyLine(array $row): array
    {
        $status = static fn(mixed $value): ?string => $value === null ? null : Status::from((int) $value)->word();
        $details = json_decode((string) $row['detalhes'], true) ?? [];
        return [
            'id' => (int) $row['id'],
            'at_ms' => (int) $row['quando'],
            'who' => $row['usuario'],
            'action' => History::WORDS[$row['acao']] ?? 'other',
            'number' => self::int($row['senha']),
            'car' => self::int($row['equipe_id']),
            'from' => $status($row['de']),
            'to' => $status($row['para']),
            'new_number' => self::int($details['nova'] ?? null),
        ];
    }

    private static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
