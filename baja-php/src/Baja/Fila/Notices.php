<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Site\OneSignalClient;
use Baja\Url;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * The phone notifications of a queue, in two steps.
 *
 *   1. While the change is being saved, the notices it causes are written to
 *      fila_aviso, as "pendente". They exist only if the change does.
 *   2. After the answer went out and the queue is free again, send() hands
 *      them to OneSignal. When OneSignal is slow or down the queue goes on,
 *      and the manager's page shows the notice as failed.
 *
 * They reach who subscribed to that car on the results site, as every other
 * notification (Baja\Site\PushAudience).
 */
final class Notices
{
    /** "Sua vez está chegando". */
    public const COMING_UP = 'vez';
    /** "Cadê você?". */
    public const CALLED = 'chamada';

    public const PENDING = 'pendente';
    public const SENT = 'enviado';
    /** Nobody asked for this car's notifications. */
    public const NO_SUBSCRIBER = 'sem_inscrito';
    public const FAILED = 'falhou';
    public const CANCELLED = 'cancelado';

    /** The words the API uses. */
    public const WORDS = [
        self::PENDING => 'pending',
        self::SENT => 'sent',
        self::NO_SUBSCRIBER => 'no_subscriber',
        self::FAILED => 'failed',
        self::CANCELLED => 'cancelled',
    ];

    /** How many at the head of the line are told that their turn is coming. */
    private const HEAD = 5;

    /**
     * The first ones are told by themselves only while cars are being called.
     * Teams take numbers the night before, and nobody is to be sent to the
     * entrance then.
     */
    private const MOVING_MS = 3_600_000;

    /** A notice that waited longer than this is no longer true. */
    public const STALE_MS = 120_000;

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
        $this->add($change, $number, $car, self::CALLED, '⚠️ Cadê você?', "Sua senha $number da fila {$change->queue->name} foi chamada. $deadline");
    }

    /** A notice still to be sent that would no longer be true. */
    public function cancelOutdated(QueueChange $change, int $number, Status $now): void
    {
        $change->sql(
            "UPDATE fila_aviso SET estado = 'cancelado', terminado_em = ?
             WHERE evento_id = ? AND fila_id = ? AND senha = ? AND estado = 'pendente' AND tipo <> ?",
            [$change->nowMs, $change->queue->eventoId, $change->queue->id, $number, match ($now) {
                Status::WAITING => self::COMING_UP,
                Status::AT_DOOR => self::CALLED,
                default => '',
            }]
        );
    }

    /**
     * Sends what is pending. Call it after the answer, never inside a change.
     *
     * One process at a time for each queue, so nothing goes out twice. Who
     * finds another one sending leaves: that one looks again before it stops.
     */
    public static function send(ConnectionInterface $con, string $eventoId, int $filaId): void
    {
        $lock = "fila_aviso:$eventoId:$filaId";
        $value = static function (string $sql, array $values) use ($con): mixed {
            $statement = $con->prepare($sql);
            $statement->execute($values);
            return $statement->fetchAll(PDO::FETCH_NUM)[0] ?? null;
        };
        // "Cadê você?" first: somebody has two minutes to arrive.
        $next = static fn(): ?array => $value(
            "SELECT id, equipe_id, titulo, texto, criado_em FROM fila_aviso
             WHERE evento_id = ? AND fila_id = ? AND estado = 'pendente' ORDER BY tipo = 'chamada' DESC, id LIMIT 1",
            [$eventoId, $filaId]
        );
        while ($next() !== null) {
            if ((int) $value('SELECT GET_LOCK(?, 0)', [$lock])[0] !== 1) {
                return;
            }
            try {
                while (($notice = $next()) !== null) {
                    [$id, $car, $title, $text, $createdAt] = $notice;
                    $isStale = (int) $createdAt < self::nowMs() - self::STALE_MS;
                    $state = $isStale ? self::FAILED : self::deliver($eventoId, $filaId, (string) $car, $title, $text);
                    $con->prepare('UPDATE fila_aviso SET estado = ?, terminado_em = ? WHERE id = ?')->execute([$state, self::nowMs(), $id]);
                }
            } finally {
                $value('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    /** What OneSignal's answer means. */
    public static function outcome(mixed $answer): string
    {
        $body = is_string($answer) ? json_decode($answer, true) : $answer;
        if (!is_array($body)) {
            return self::FAILED;
        }
        if (($body['id'] ?? '') !== '') {
            return self::SENT;
        }
        $errors = json_encode($body['errors'] ?? '');
        return str_contains((string) $errors, 'not subscribed') ? self::NO_SUBSCRIBER : self::FAILED;
    }

    /** Tapping the notice opens the queue in the app. */
    private static function deliver(string $eventoId, int $filaId, string $car, string $title, string $text): string
    {
        $queue = Url::subdomain('app', '/fila?' . http_build_query(['evt' => $eventoId, 'fila' => $filaId]));
        try {
            return self::outcome(OneSignalClient::sendMessage($title, $text, $queue, $car, $eventoId));
        } catch (\Throwable $error) {
            error_log('Fila: notification not sent: ' . $error->getMessage());
            return self::FAILED;
        }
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
            "Sua senha $number é a {$place}ª da fila {$change->queue->name}. Dirija-se para a entrada da prova.");
        $change->sql(
            'UPDATE senha SET aviso_vez_em = ? WHERE evento_id = ? AND fila_id = ? AND senha = ?',
            [$change->nowMs, $change->queue->eventoId, $change->queue->id, $number]
        );
    }

    private function add(QueueChange $change, int $number, int $car, string $kind, string $title, string $text): void
    {
        // A second press before the first was sent adds nothing.
        $change->sql(
            "UPDATE fila_aviso SET estado = 'cancelado', terminado_em = ?
             WHERE evento_id = ? AND fila_id = ? AND senha = ? AND tipo = ? AND estado = 'pendente'",
            [$change->nowMs, $change->queue->eventoId, $change->queue->id, $number, $kind]
        );
        $change->sql(
            'INSERT INTO fila_aviso (evento_id, fila_id, senha, equipe_id, tipo, titulo, texto, criado_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$change->queue->eventoId, $change->queue->id, $number, $car, $kind, $title, $text, $change->nowMs]
        );
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
