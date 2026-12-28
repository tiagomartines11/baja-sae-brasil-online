<?php
declare(strict_types=1);

namespace Baja\Push;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/** Whether messages are leaving: for the alarm, and for "Notificações enviadas". */
final class Health
{
    /** Each process says it is alive this often... */
    public const SEEN_EVERY_MS = 20_000;
    /** ...and is taken for dead after this. */
    public const DEAD_AFTER_MS = 60_000;
    /** A car's turn cannot wait; the rest is late after a while. */
    private const LATE_AFTER_MS = ['fila' => 60_000, 'outras' => 600_000];

    public function __construct(private ConnectionInterface $con, private int $nowMs)
    {
    }

    public function seen(string $process): void
    {
        $this->con->prepare('INSERT INTO push_processo (nome, visto_em) VALUES (?, ?) ON DUPLICATE KEY UPDATE visto_em = VALUES(visto_em)')
            ->execute([$process, $this->nowMs]);
    }

    /** Whether the process that sends this kind is alive. */
    public function isAlive(string $process): bool
    {
        $rows = $this->rows('SELECT visto_em FROM push_processo WHERE nome = ?', [$process]);
        return $rows !== [] && (int) $rows[0]['visto_em'] > $this->nowMs - self::DEAD_AFTER_MS;
    }

    /** @return list<string> what is wrong, in English: it goes to whoever keeps the server */
    public function problems(): array
    {
        $problems = [];
        foreach ([Worker::QUEUES, Worker::GENERAL] as $process) {
            if (!$this->isAlive($process)) {
                $problems[] = "the process \"$process\" is not running";
            }
        }
        foreach (['fila' => '= 1', 'outras' => '> 1'] as $which => $priority) {
            $limit = $this->nowMs - self::LATE_AFTER_MS[$which];
            $late = (int) $this->rows("SELECT COUNT(*) AS n FROM push_mensagem WHERE estado = 'nova' AND prioridade $priority AND criada_em < ?", [$limit])[0]['n']
                + (int) $this->rows("SELECT COUNT(DISTINCT mensagem_id) AS n FROM push_envio WHERE prioridade $priority AND proxima_em < ?", [$limit])[0]['n'];
            if ($late > 0) {
                $problems[] = "$late message(s) waiting for more than " . intdiv(self::LATE_AFTER_MS[$which], 60_000) . ' min' . ($which === 'fila' ? ' (queues)' : '');
            }
        }
        return $problems;
    }

    /** @param list<mixed> $values @return list<array<string, mixed>> */
    private function rows(string $sql, array $values): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
