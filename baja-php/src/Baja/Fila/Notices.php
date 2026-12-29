<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Push\Audience;
use Baja\Push\Kind;
use Baja\Push\Notifications;
use PDO;

/**
 * The phone notifications of a queue.
 *
 * A notice is written to fila_aviso, and its message put in the queue of
 * phone notifications (Baja\Push\Notifications), in the transaction of the
 * change that causes it: they exist only if the change does. The worker sends
 * the message; the queue waits for nobody. What became of a notice is what
 * became of its message: state().
 *
 * They reach who follows that car in this event, as every other notification.
 */
final class Notices
{
    /** "Sua vez está chegando". */
    public const COMING_UP = 'vez';
    /** "Cadê você?". */
    public const CALLED = 'chamada';

    /** How many at the head of the line are told that their turn is coming. */
    private const HEAD = 5;

    /**
     * The first ones are told by themselves only while cars are being called.
     * Teams take numbers the night before, and nobody is to be sent to the
     * entrance then.
     */
    private const MOVING_MS = 3_600_000;

    /** "Cadê você?" where the queue gives no deadline. */
    private const CALLED_LASTS_MS = 300_000;
    private const COMING_UP_LASTS_MS = 600_000;

    /** A notice that has not left after this is shown as late: is the worker running? */
    private const LATE_AFTER_MS = 15_000;

    private ?Notifications $notifications = null;

    /** After any change: tells whoever reached the head of the line, once per number. */
    public function plan(QueueChange $change): void
    {
        $lastCall = (int) $change->sql(
            'SELECT MAX(chamada_em) FROM senha WHERE evento_id = ? AND fila_id = ?',
            [$change->queue->eventoId, $change->queue->id]
        )->fetchAll(PDO::FETCH_COLUMN)[0];
        if ($lastCall > $change->nowMs - self::MOVING_MS) {
            foreach ($this->head($change) as $i => $row) {
                if ($row['aviso_vez_em'] === null) {
                    $this->addComingUp($change, $row, $i + 1);
                }
            }
        }
    }

    /**
     * The manager asked: also for numbers that were already told.
     *
     * @param ?list<int> $numbers null for the head of the line
     * @return int how many numbers were waiting
     */
    public function comingUp(QueueChange $change, ?array $numbers): int
    {
        $count = 0;
        foreach ($numbers === null ? $this->head($change) : $this->waiting($change) as $i => $row) {
            if ($numbers === null || in_array((int) $row['senha'], $numbers, true)) {
                $this->addComingUp($change, $row, $i + 1);
                $count++;
            }
        }
        return $count;
    }

    public function called(QueueChange $change, int $number, int $car, ?int $waitUntil): void
    {
        $deadline = $waitUntil === null
            ? 'Apresente-se na entrada da prova.'
            : 'Você tem até as ' . (new \DateTimeImmutable('@' . intdiv($waitUntil, 1000)))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('H:i:s') . ' para se apresentar na entrada da prova.';
        $this->add($change, $number, $car, self::CALLED, '⚠️ Cadê você?', "Sua senha $number da fila {$change->queue->name} foi chamada. $deadline",
            // After its deadline it would only confuse. Told again after that, it counts from now.
            $waitUntil !== null && $waitUntil > $change->nowMs ? $waitUntil : $change->nowMs + self::CALLED_LASTS_MS);
    }

    /** A notice still to be sent that would no longer be true. */
    public function cancelOutdated(QueueChange $change, int $number, Status $now): void
    {
        foreach ([self::COMING_UP, self::CALLED] as $kind) {
            $isTrue = $kind === ($now === Status::WAITING ? self::COMING_UP : ($now === Status::AT_DOOR ? self::CALLED : null));
            if (!$isTrue) {
                $this->cancel($change, $number, $kind);
            }
        }
    }

    /**
     * What the manager's page says of a notice. Only "sent" when a push
     * service took it: a message that waits never looks as if it had left.
     *
     * @param array<string, mixed> $row of fila_aviso, with the columns of its push_mensagem
     */
    public static function state(array $row, int $nowMs): string
    {
        return match (true) {
            // From before our own notifications.
            $row['mensagem_id'] === null => $row['estado'] === 'enviado' ? 'sent' : ($row['estado'] === 'sem_inscrito' ? 'no_subscriber' : 'failed'),
            (int) $row['entregues'] > 0 => 'sent',
            in_array($row['mensagem_estado'], ['nova', 'enviando'], true) => (int) $row['criado_em'] < $nowMs - self::LATE_AFTER_MS ? 'late' : 'pending',
            (int) $row['falharam'] + (int) $row['descartados'] > 0, $row['mensagem_estado'] === null => 'failed',
            (int) $row['capturados'] > 0 => 'captured',
            default => 'no_subscriber',
        };
    }

    /** @return list<array<string, mixed>> */
    private function head(QueueChange $change): array
    {
        return array_slice($this->waiting($change), 0, self::HEAD);
    }

    /** @return list<array<string, mixed>> */
    private function waiting(QueueChange $change): array
    {
        return $change->sql(
            'SELECT senha, equipe_id, aviso_vez_em FROM senha WHERE evento_id = ? AND fila_id = ? AND status = 0 ORDER BY senha',
            [$change->queue->eventoId, $change->queue->id]
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $row */
    private function addComingUp(QueueChange $change, array $row, int $place): void
    {
        $number = (int) $row['senha'];
        $this->add($change, $number, (int) $row['equipe_id'], self::COMING_UP, '🏁 Sua vez está chegando!',
            "Sua senha $number é a {$place}ª da fila {$change->queue->name}. Dirija-se para a entrada da prova.", $change->nowMs + self::COMING_UP_LASTS_MS);
        $change->sql(
            'UPDATE senha SET aviso_vez_em = ? WHERE evento_id = ? AND fila_id = ? AND senha = ?',
            [$change->nowMs, $change->queue->eventoId, $change->queue->id, $number]
        );
    }

    private function add(QueueChange $change, int $number, int $car, string $kind, string $title, string $text, int $expiresAtMs): void
    {
        // A second press before the first was sent adds nothing.
        $this->cancel($change, $number, $kind);
        // Tapping it opens the queue in the app.
        $page = '/fila?' . http_build_query(['evt' => $change->queue->eventoId, 'fila' => $change->queue->id]);
        $this->notifications ??= new Notifications($change->con);
        $message = $this->notifications->send(
            Audience::teams($change->queue->eventoId, [$car]), $title, $text, $page, Kind::QUEUE, $expiresAtMs, nowMs: $change->nowMs
        );
        $change->sql(
            'INSERT INTO fila_aviso (evento_id, fila_id, senha, equipe_id, tipo, titulo, texto, criado_em, mensagem_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$change->queue->eventoId, $change->queue->id, $number, $car, $kind, $title, $text, $change->nowMs, $message]
        );
    }

    /** Stops the notice of this kind, if it reached nobody yet. */
    private function cancel(QueueChange $change, int $number, string $kind): void
    {
        $waiting = $change->sql(
            "SELECT id, mensagem_id FROM fila_aviso WHERE evento_id = ? AND fila_id = ? AND senha = ? AND tipo = ? AND estado = 'pendente' AND mensagem_id IS NOT NULL",
            [$change->queue->eventoId, $change->queue->id, $number, $kind]
        )->fetchAll(PDO::FETCH_NUM);
        foreach ($waiting as [$id, $message]) {
            $stopped = $change->sql(
                "UPDATE push_mensagem SET estado = 'cancelada' WHERE id = ? AND estado IN ('nova', 'enviando') AND entregues = 0", [$message]
            )->rowCount();
            if ($stopped === 1) {
                $change->sql("UPDATE fila_aviso SET estado = 'cancelado', terminado_em = ? WHERE id = ?", [$change->nowMs, $id]);
            }
        }
    }
}
