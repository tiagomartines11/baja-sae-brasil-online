<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Rbac\Clock;
use Baja\Rbac\SystemClock;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The rules of the queues (BAJAAPP-149, docs/filas.md): every number is given,
 * called, given up, swapped and corrected here, and nowhere else.
 *
 * It does not ask who may do it: the API did (Baja\Api\App\Queue...Endpoints). It does
 * ask, for whatever is changed, what the person was looking at ("seen"). When
 * that is no longer how things are, the change is refused and nothing
 * happens, so two managers cannot act on the same car without knowing of each
 * other, and a button pressed twice acts once.
 *
 * "Seen", for a number, is its senha.ts_status: every change of the number
 * gives it a higher one.
 */
final class QueueService
{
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
     * The next number, for a car.
     *
     * @param array<int, int> $seen the car's open numbers, as the person saw them: number => seen
     * @return int the number given
     * @throws Refused
     */
    public function take(string $eventoId, int $filaId, int $car, array $seen, Actor $actor): int
    {
        return $this->change($eventoId, $filaId, function (QueueChange $change) use ($car, $seen, $actor): int {
            $this->requireOpen($change);
            $this->requireTeam($change, $car);
            $open = $this->requireSeen($change, $car, $seen);
            if ($open !== [] && !$change->queue->allowsMultiple) {
                throw new Refused(Refused::HAS_NUMBER, 'Este carro já tem uma senha nesta fila.', array_key_first($open));
            }
            $number = $this->give($change, $car, $actor);
            (new Notices())->plan($change);
            return $number;
        });
    }

    /**
     * A team leaves the queue. Also with the queue closed.
     *
     * @param int $seen see the class
     * @throws Refused
     */
    public function giveUp(string $eventoId, int $filaId, int $car, int $number, int $seen, Actor $actor): void
    {
        $this->change($eventoId, $filaId, function (QueueChange $change) use ($car, $number, $seen, $actor): void {
            $this->requireEventRunning($change);
            $row = $this->requireOpenNumberOf($change, $car, $number, $seen);
            $at = $this->write($change, $row, Status::GAVE_UP, self::intOrNull($row['chamada_em']), null);
            $change->record($actor, History::GAVE_UP, $number, $car, Status::from((int) $row['status']), Status::GAVE_UP, at: $at);
            (new Notices())->plan($change);
        });
    }

    /**
     * Exchanges a number for one at the end of the queue. The old one is given
     * up only together with the new one being given. As often as the team
     * wants, and also when it was already called.
     *
     * @return int the new number
     * @throws Refused
     */
    public function swap(string $eventoId, int $filaId, int $car, int $number, int $seen, Actor $actor): int
    {
        return $this->change($eventoId, $filaId, function (QueueChange $change) use ($car, $number, $seen, $actor): int {
            $this->requireOpen($change);
            if (!$change->queue->allowsSwap) {
                throw new Refused(Refused::SWAP_OFF, 'Esta fila não permite trocar de senha.');
            }
            $this->requireTeam($change, $car);
            $row = $this->requireOpenNumberOf($change, $car, $number, $seen);
            $at = $this->write($change, $row, Status::GAVE_UP, self::intOrNull($row['chamada_em']), null);
            $new = $this->nextNumber($change);
            $change->record($actor, History::SWAPPED, $number, $car, Status::from((int) $row['status']), Status::GAVE_UP, ['nova' => $new], $at);
            $this->give($change, $car, $actor, ['anterior' => $number]);
            (new Notices())->plan($change);
            return $new;
        });
    }

    /**
     * A manager calls a number, says what became of it, or corrects it. Also
     * with the queue closed: who has a number is still attended.
     *
     * @param bool $asNext the manager pressed "next": refused when this is no longer the first in line
     * @throws Refused
     */
    public function setStatus(string $eventoId, int $filaId, int $number, Status $to, int $seen, bool $asNext, Actor $actor): void
    {
        $this->change($eventoId, $filaId, function (QueueChange $change) use ($number, $to, $seen, $asNext, $actor): void {
            $this->requireEventRunning($change);
            $row = $change->number($number);
            if ((int) $row['ts_status'] !== $seen) {
                throw Refused::changed($number);
            }
            $from = Status::from((int) $row['status']);
            if (!$from->mayBecome($to)) {
                throw new Refused(Refused::NOT_ALLOWED, 'Esta mudança não é possível. Devolva a senha à fila primeiro.', $number);
            }
            if ($asNext && $number !== $this->firstWaiting($change)) {
                throw new Refused(Refused::NOT_NEXT, 'Esta senha não é mais a próxima.', $number);
            }
            if ($from === Status::WAITING && ($to === Status::AT_DOOR || $to === Status::ATTENDED)) {
                $this->requireDoorFree($change, $number);
            }
            if ($to === Status::WAITING) {
                $this->requireNoOtherOpen($change, $row);
            }

            $calledAt = self::intOrNull($row['chamada_em']);
            if ($to === Status::WAITING) {
                $calledAt = null;
            } elseif ($to->wasCalled()) {
                $calledAt ??= $change->nowMs;
            }
            $waitUntil = null;
            if ($to === Status::AT_DOOR && $change->queue->waitSeconds !== null) {
                $waitUntil = $change->nowMs + $change->queue->waitSeconds * 1000;
            }

            $at = $this->write($change, $row, $to, $calledAt, $waitUntil);
            // What undo() needs to put back.
            $change->record($actor, History::STATUS, $number, (int) $row['equipe_id'], $from, $to, [
                'chamada_em' => self::intOrNull($row['chamada_em']),
                'espera_ate' => self::intOrNull($row['espera_ate']),
            ], $at);
            $notices = new Notices();
            if ($to === Status::AT_DOOR) {
                $notices->called($change, $number, (int) $row['equipe_id'], $waitUntil);
            }
            $notices->plan($change);
        });
    }

    /**
     * Puts a number back as it was before a manager's change, as if it had
     * not been made: the deadline at the door is the same as before. Only
     * while nothing else happened to the number.
     *
     * @param int $historyId the line of the history that is undone
     * @throws Refused
     */
    public function undo(string $eventoId, int $filaId, int $historyId, Actor $actor): void
    {
        $this->change($eventoId, $filaId, function (QueueChange $change) use ($historyId, $actor): void {
            $this->requireEventRunning($change);
            $line = $change->sql(
                'SELECT * FROM fila_historico WHERE id = ? AND evento_id = ? AND fila_id = ? AND acao = ?',
                [$historyId, $change->queue->eventoId, $change->queue->id, History::STATUS]
            )->fetchAll(PDO::FETCH_ASSOC)[0] ?? throw new Refused(Refused::NOT_ALLOWED, 'Isto não pode ser desfeito.');
            $number = (int) $line['senha'];
            $row = $change->number($number);
            if ((int) $row['ts_status'] !== (int) $line['quando'] || (int) $row['status'] !== (int) $line['para']) {
                throw Refused::changed($number);
            }
            $to = Status::from((int) $line['de']);
            if ($to->isOpen()) {
                $this->requireNoOtherOpen($change, $row);
            }
            if ($to === Status::AT_DOOR) {
                $this->requireDoorFree($change, $number);
            }
            $before = json_decode((string) $line['detalhes'], true) ?? [];
            $at = $this->write($change, $row, $to, self::intOrNull($before['chamada_em'] ?? null), self::intOrNull($before['espera_ate'] ?? null));
            $change->record($actor, History::UNDONE, $number, (int) $row['equipe_id'], Status::from((int) $row['status']), $to, ['linha' => $historyId], $at);
            (new Notices())->plan($change);
        });
    }

    /**
     * A manager notifies one car again: that its turn is coming, or that it is
     * being waited for.
     *
     * @throws Refused
     */
    public function notify(string $eventoId, int $filaId, int $number, int $seen): void
    {
        $this->change($eventoId, $filaId, function (QueueChange $change) use ($number, $seen): void {
            $this->requireEventRunning($change);
            $row = $change->number($number);
            if ((int) $row['ts_status'] !== $seen) {
                throw Refused::changed($number);
            }
            match (Status::from((int) $row['status'])) {
                Status::WAITING => (new Notices())->comingUp($change, [$number]),
                Status::AT_DOOR => (new Notices())->called($change, $number, (int) $row['equipe_id'], self::intOrNull($row['espera_ate'])),
                default => throw new Refused(Refused::NOT_ALLOWED, 'Esta senha não está mais na fila.', $number),
            };
        });
    }

    /**
     * A manager notifies the first ones in line, again if they already were.
     *
     * @return int how many
     * @throws Refused
     */
    public function notifyNext(string $eventoId, int $filaId): int
    {
        return $this->change($eventoId, $filaId, function (QueueChange $change): int {
            $this->requireEventRunning($change);
            return (new Notices())->comingUp($change, null);
        });
    }

    /** @param callable(QueueChange): mixed $work */
    private function change(string $eventoId, int $filaId, callable $work): mixed
    {
        return QueueChange::run($this->con, $this->clock, $eventoId, $filaId, $work);
    }

    // The rules, one by one.

    private function requireEventRunning(QueueChange $change): void
    {
        if ($change->queue->eventFinished) {
            throw new Refused(Refused::EVENT_FINISHED, 'Este evento já terminou.');
        }
    }

    private function requireOpen(QueueChange $change): void
    {
        $this->requireEventRunning($change);
        if (!$change->queue->isOpenAt($change->now)) {
            throw new Refused(Refused::CLOSED, 'A fila está fechada.');
        }
    }

    private function requireTeam(QueueChange $change, int $car): void
    {
        if ($change->sql('SELECT 1 FROM equipe WHERE evento_id = ? AND equipe_id = ?', [$change->queue->eventoId, $car])->fetchAll() === []) {
            throw new Refused(Refused::NO_SUCH_CAR, "O carro $car não é deste evento.");
        }
    }

    /**
     * @param array<int, int> $seen
     * @return array<int, int> the car's open numbers now
     */
    private function requireSeen(QueueChange $change, int $car, array $seen): array
    {
        $open = [];
        foreach ($change->sql(
            'SELECT senha, ts_status FROM senha WHERE evento_id = ? AND fila_id = ? AND equipe_id = ? AND status IN (0, 2) ORDER BY senha',
            [$change->queue->eventoId, $change->queue->id, $car]
        )->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $open[(int) $row['senha']] = (int) $row['ts_status'];
        }
        ksort($seen);
        if ($open !== $seen) {
            throw Refused::changed(array_key_last($open));
        }
        return $open;
    }

    /** @return array<string, mixed> the number's row */
    private function requireOpenNumberOf(QueueChange $change, int $car, int $number, int $seen): array
    {
        $row = $change->number($number);
        if ((int) $row['equipe_id'] !== $car) {
            throw Refused::noSuchNumber();
        }
        if ((int) $row['ts_status'] !== $seen || !Status::from((int) $row['status'])->isOpen()) {
            throw Refused::changed($number);
        }
        return $row;
    }

    /** @param array<string, mixed> $row the number that would come back to the queue */
    private function requireNoOtherOpen(QueueChange $change, array $row): void
    {
        if ($change->queue->allowsMultiple) {
            return;
        }
        $other = $change->sql(
            'SELECT senha FROM senha WHERE evento_id = ? AND fila_id = ? AND equipe_id = ? AND status IN (0, 2) AND senha <> ? ORDER BY senha LIMIT 1',
            [$change->queue->eventoId, $change->queue->id, $row['equipe_id'], $row['senha']]
        )->fetchAll(PDO::FETCH_COLUMN)[0] ?? null;
        if ($other !== null) {
            throw new Refused(Refused::HAS_NUMBER, "Este carro já tem outra senha na fila: a $other.", (int) $other);
        }
    }

    private function requireDoorFree(QueueChange $change, int $except): void
    {
        if ($change->queue->callsWhileWaiting) {
            return;
        }
        $other = $change->sql(
            'SELECT senha FROM senha WHERE evento_id = ? AND fila_id = ? AND status = 2 AND senha <> ? ORDER BY senha LIMIT 1',
            [$change->queue->eventoId, $change->queue->id, $except]
        )->fetchAll(PDO::FETCH_COLUMN)[0] ?? null;
        if ($other !== null) {
            throw new Refused(Refused::SOMEONE_AT_DOOR, "A senha $other ainda está em espera. Resolva-a antes de chamar outra.", (int) $other);
        }
    }

    private function firstWaiting(QueueChange $change): ?int
    {
        return self::intOrNull($change->sql(
            'SELECT MIN(senha) FROM senha WHERE evento_id = ? AND fila_id = ? AND status = 0',
            [$change->queue->eventoId, $change->queue->id]
        )->fetchAll(PDO::FETCH_COLUMN)[0]);
    }

    private function nextNumber(QueueChange $change): int
    {
        return 1 + (int) $change->sql(
            'SELECT MAX(senha) FROM senha WHERE evento_id = ? AND fila_id = ?',
            [$change->queue->eventoId, $change->queue->id]
        )->fetchAll(PDO::FETCH_COLUMN)[0];
    }

    /** @param array<string, mixed> $details */
    private function give(QueueChange $change, int $car, Actor $actor, array $details = []): int
    {
        $number = $this->nextNumber($change);
        $change->sql(
            'INSERT INTO senha (evento_id, fila_id, senha, equipe_id, status, ts_requisicao, ts_status) VALUES (?, ?, ?, ?, 0, ?, ?)',
            [$change->queue->eventoId, $change->queue->id, $number, $car, $change->nowMs, $change->nowMs]
        );
        $change->record($actor, History::TAKEN, $number, $car, null, Status::WAITING, $details);
        return $number;
    }

    /**
     * @param array<string, mixed> $row the number as it was
     * @return int its new "seen": now, or just above the old one when the clock did not move on
     */
    private function write(QueueChange $change, array $row, Status $to, ?int $calledAt, ?int $waitUntil): int
    {
        $at = max($change->nowMs, (int) $row['ts_status'] + 1);
        $change->sql(
            'UPDATE senha SET status = ?, ts_status = ?, chamada_em = ?, espera_ate = ? WHERE evento_id = ? AND fila_id = ? AND senha = ?',
            [$to->value, $at, $calledAt, $waitUntil, $change->queue->eventoId, $change->queue->id, $row['senha']]
        );
        (new Notices())->cancelOutdated($change, (int) $row['senha'], $to);
        return $at;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
