<?php
declare(strict_types=1);

namespace Baja\Push;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * The queue of messages in MySQL, as the worker uses it:
 *
 *   expand()   a new message becomes one row (push_envio) for each device
 *   claim()    takes the next rows to send, for a minute
 *   finish()   says how each one went
 *   sweep()    drops what is late or was cancelled
 *
 * TWO PROCESSES NEVER TAKE THE SAME ROW: claim() locks what it reads and
 * skips what another process has locked. Nothing is lost when one dies: its
 * rows are free again when the minute is over. What it had already sent and
 * not yet written down is then sent again, and the phone shows the second in
 * the place of the first (avisos-worker.js).
 *
 * WHAT NEVER LEAVES. In "captura", rows are only made for the devices marked
 * de_verdade; and in any mode, never for a device of another VAPID pair.
 * claim() asks both again, should the .env change in between.
 */
final class Outbox
{
    /** For how long a claimed row is that process's. Longer than any request may take. */
    public const LEASE_MS = 60_000;

    /** After the first, second and third failure. After the fourth it is given up. */
    public const RETRY_AFTER_MS = [10_000, 60_000, 300_000];

    /** Address::host(), in SQL. */
    private const HOST = "SUBSTRING_INDEX(SUBSTRING_INDEX(a.endereco, '/', 3), '/', -1)";

    /** A result may still arrive just after the message's time is over. */
    private const SWEEP_GRACE_MS = 15_000;

    /** @param \Closure(): int $nowMs */
    public function __construct(private ConnectionInterface $con, private Settings $settings, private \Closure $nowMs)
    {
    }

    /**
     * Prepares every new message of this priority.
     *
     * @param int $olderThanMs leaves the ones that have waited less to another process
     */
    public function expand(int $priority, int $olderThanMs = 0): int
    {
        $count = 0;
        while (Transaction::run($this->con, fn(): bool => $this->expandNext($priority, $olderThanMs))) {
            $count++;
        }
        return $count;
    }

    private function expandNext(int $priority, int $olderThanMs): bool
    {
        $now = ($this->nowMs)();
        $message = $this->rows(
            "SELECT * FROM push_mensagem WHERE estado = 'nova' AND prioridade = ? AND criada_em <= ? ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED",
            [$priority, $now - $olderThanMs]
        )[0] ?? null;
        if ($message === null) {
            return false;
        }
        [$from, $values] = Audience::ofMessage($message)->sql((string) $message['programa_id']);
        $pair = $this->settings->pair();
        ['total' => $total, 'ours' => $ours] = $this->rows("SELECT COUNT(DISTINCT a.id) AS total, COUNT(DISTINCT IF(a.par = ?, a.id, NULL)) AS ours $from", [$pair, ...$values])[0];

        $isLate = (int) $message['vale_ate'] <= $now;
        $rows = $isLate ? 0 : $this->execute(
            "INSERT IGNORE INTO push_envio (mensagem_id, aparelho_id, prioridade, servico, proxima_em)
             SELECT DISTINCT ?, a.id, ?, a.servico, ? $from AND a.par = ?" . ($this->settings->isReal() ? '' : ' AND a.de_verdade = 1'),
            // Due since it was written: how long it has waited counts from there.
            [$message['id'], $priority, $message['criada_em'], ...$values, $pair]
        );
        $this->execute(
            'UPDATE push_mensagem SET estado = ?, terminada_em = ?, modo = ?, aparelhos = ?, outro_par = ?, capturados = ?, descartados = ? WHERE id = ?',
            [
                $rows > 0 ? 'enviando' : 'terminada', $rows > 0 ? null : $now, $this->settings->mode,
                $total, $total - $ours, $isLate ? 0 : max(0, $ours - $rows), $isLate ? $ours : 0, $message['id'],
            ]
        );
        return true;
    }

    /**
     * The next rows to send, this process's for LEASE_MS.
     *
     * @param list<string> $pausedHosts hosts of push services that are not answering (Delivery::paused())
     * @param int $olderThanMs leaves the ones that have waited less to another process
     * @return list<array<string, mixed>> with the message and the device
     */
    public function claim(int $priority, int $limit, array $pausedHosts = [], int $olderThanMs = 0): array
    {
        if (!$this->settings->canSend()) {
            return [];
        }
        return Transaction::run($this->con, function () use ($priority, $limit, $pausedHosts, $olderThanMs): array {
            $now = ($this->nowMs)();
            $rows = $this->rows(
                "SELECT v.mensagem_id, v.aparelho_id, v.tentativas, m.tipo, m.titulo, m.texto, m.link, m.vale_ate, a.endereco, a.p256dh, a.auth, a.servico
                   FROM push_envio v JOIN push_mensagem m ON m.id = v.mensagem_id JOIN push_aparelho a ON a.id = v.aparelho_id
                  WHERE v.prioridade = ? AND v.proxima_em <= ?" . str_repeat(' AND ' . self::HOST . ' <> ?', count($pausedHosts)) . "
                    AND m.estado = 'enviando' AND m.vale_ate > ? AND a.par = ?" . ($this->settings->isReal() ? '' : ' AND a.de_verdade = 1') . "
                  ORDER BY v.proxima_em LIMIT $limit FOR UPDATE OF v SKIP LOCKED",
                [$priority, $now - $olderThanMs, ...$pausedHosts, $now, $this->settings->pair()]
            );
            if ($rows !== []) {
                $keys = array_merge(...array_map(static fn(array $row): array => [$row['mensagem_id'], $row['aparelho_id']], $rows));
                $this->execute(
                    'UPDATE push_envio SET proxima_em = ?, tentativas = tentativas + 1 WHERE (mensagem_id, aparelho_id) IN (' . implode(',', array_fill(0, count($rows), '(?,?)')) . ')',
                    [$now + self::LEASE_MS, ...$keys]
                );
            }
            return $rows;
        });
    }

    /** @param list<Result> $results */
    public function finish(array $results): void
    {
        if ($results === []) {
            return;
        }
        Transaction::run($this->con, function () use ($results): void {
            $now = ($this->nowMs)();
            $counts = $arrived = $failed = [];
            foreach ($results as $result) {
                $column = $result->outcome->column();
                if ($result->outcome === Outcome::TRY_AGAIN) {
                    $wait = max($result->retryAfterMs, self::RETRY_AFTER_MS[$result->attempt - 1] ?? PHP_INT_MAX);
                    if ($wait < $result->expiresAtMs - $now) {
                        $this->execute('UPDATE push_envio SET proxima_em = ? WHERE mensagem_id = ? AND aparelho_id = ?', [$now + $wait, $result->messageId, $result->deviceId]);
                        continue;
                    }
                }
                if ($result->outcome === Outcome::GONE) {
                    // The device goes, and with it what other messages had for it.
                    foreach ($this->rows('SELECT mensagem_id FROM push_envio WHERE aparelho_id = ?', [$result->deviceId]) as $row) {
                        $counts[$row['mensagem_id']][$column] = ($counts[$row['mensagem_id']][$column] ?? 0) + 1;
                    }
                    $this->execute('DELETE FROM push_aparelho WHERE id = ?', [$result->deviceId]);
                    continue;
                }
                if ($result->outcome === Outcome::DELIVERED) {
                    $arrived[] = $result->deviceId;
                } elseif ($result->outcome === Outcome::TRY_AGAIN) {
                    $failed[] = $result->deviceId;
                }
                // 0 when somebody else already finished it: then it is counted already.
                $counts[$result->messageId][$column] = ($counts[$result->messageId][$column] ?? 0)
                    + $this->execute('DELETE FROM push_envio WHERE mensagem_id = ? AND aparelho_id = ?', [$result->messageId, $result->deviceId]);
            }
            $this->remember($arrived, $failed, $now);
            ksort($counts);
            foreach ($counts as $messageId => $columns) {
                $set = implode(', ', array_map(static fn(string $column): string => "$column = $column + ?", array_keys($columns)));
                $this->execute("UPDATE push_mensagem SET $set WHERE id = ?", [...array_values($columns), $messageId]);
                $this->closeIfDone((int) $messageId);
            }
        });
    }

    /**
     * When each device last got a message, how many in a row did not reach it
     * since, and when the first of those failed.
     * One that arrives starts it again. Cleanup removes who fails for long.
     *
     * @param list<int> $arrived devices
     * @param list<int> $failed devices whose message was given up
     */
    private function remember(array $arrived, array $failed, int $now): void
    {
        $in = static fn(array $ids): string => implode(',', array_fill(0, count($ids), '?'));
        // In order, so that two workers never wait for each other.
        sort($arrived);
        sort($failed);
        if ($arrived !== []) {
            $this->execute("UPDATE push_aparelho SET falhas = 0, falha_desde = NULL, recebeu_em = ? WHERE id IN ({$in($arrived)}) ORDER BY id", [$now, ...$arrived]);
        }
        if ($failed !== []) {
            $this->execute("UPDATE push_aparelho SET falhas = LEAST(falhas + 1, 1000), falha_desde = COALESCE(falha_desde, ?) WHERE id IN ({$in($failed)}) ORDER BY id", [$now, ...$failed]);
        }
    }

    /** Drops what is not worth sending any more. */
    public function sweep(): void
    {
        $now = ($this->nowMs)();
        $over = $this->rows(
            "SELECT id FROM push_mensagem WHERE (estado = 'enviando' AND vale_ate < ?) OR (estado = 'cancelada' AND terminada_em IS NULL) ORDER BY id LIMIT 100",
            [$now - self::SWEEP_GRACE_MS]
        );
        foreach ($over as ['id' => $id]) {
            Transaction::run($this->con, function () use ($id, $now): void {
                // What was tried and never arrived is a failure of its device.
                $this->remember([], array_map(intval(...), array_column($this->rows('SELECT aparelho_id FROM push_envio WHERE mensagem_id = ? AND tentativas > 0', [$id]), 'aparelho_id')), $now);
                $dropped = $this->execute('DELETE FROM push_envio WHERE mensagem_id = ?', [$id]);
                $this->execute(
                    "UPDATE push_mensagem SET estado = IF(estado = 'cancelada', estado, 'terminada'), terminada_em = ?, descartados = descartados + ? WHERE id = ?",
                    [$now, $dropped, $id]
                );
            });
        }
    }

    /**
     * Drops the rows that this worker may not send: made before PUSH_MODO or
     * the keys changed, or come with a copy of another environment's
     * database. Once, when a process starts.
     */
    public function dropForeign(): void
    {
        $where = 'a.par <> ?' . ($this->settings->isReal() ? '' : ' OR a.de_verdade = 0');
        $messages = $this->rows("SELECT DISTINCT v.mensagem_id AS id FROM push_envio v JOIN push_aparelho a ON a.id = v.aparelho_id WHERE $where ORDER BY id", [$this->settings->pair()]);
        foreach ($messages as ['id' => $id]) {
            Transaction::run($this->con, function () use ($id, $where): void {
                $pair = $this->settings->pair();
                $others = $this->execute('DELETE v FROM push_envio v JOIN push_aparelho a ON a.id = v.aparelho_id WHERE v.mensagem_id = ? AND a.par <> ?', [$id, $pair]);
                $captured = $this->execute("DELETE v FROM push_envio v JOIN push_aparelho a ON a.id = v.aparelho_id WHERE v.mensagem_id = ? AND ($where)", [$id, $pair]);
                $this->execute('UPDATE push_mensagem SET outro_par = outro_par + ?, capturados = capturados + ? WHERE id = ?', [$others, $captured, $id]);
                $this->closeIfDone((int) $id);
            });
        }
    }

    private function closeIfDone(int $messageId): void
    {
        $this->execute(
            "UPDATE push_mensagem m SET estado = 'terminada', terminada_em = ?
              WHERE id = ? AND estado = 'enviando' AND NOT EXISTS (SELECT 1 FROM push_envio v WHERE v.mensagem_id = m.id)",
            [($this->nowMs)(), $messageId]
        );
    }

    /**
     * When the next row of these priorities is due: null when there is none.
     *
     * @param list<int> $priorities
     */
    public function nextAt(array $priorities): ?int
    {
        $next = null;
        foreach ($priorities as $priority) {
            $at = $this->rows('SELECT MIN(proxima_em) AS at FROM push_envio WHERE prioridade = ?', [$priority])[0]['at'];
            $next = $at === null ? $next : min($next ?? PHP_INT_MAX, (int) $at);
        }
        return $next;
    }

    /** @param list<mixed> $values @return list<array<string, mixed>> */
    private function rows(string $sql, array $values): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $values */
    private function execute(string $sql, array $values): int
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->rowCount();
    }
}
