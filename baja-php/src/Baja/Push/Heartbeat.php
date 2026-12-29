<?php
declare(strict_types=1);

namespace Baja\Push;

use GuzzleHttp\Client;
use Throwable;

/**
 * Tells the monitor, once a minute, that messages are leaving. As with the
 * backups (docs/backup-restore.md), silence is the alarm: when the worker is
 * down, or something is wrong, nothing is said, and the monitor warns.
 */
final class Heartbeat
{
    /** @var list<string> */
    private array $last = [];

    /** @param \Closure(string): void $log */
    public function __construct(private string $url, private \Closure $log)
    {
    }

    /** @param list<string> $problems */
    public function beat(array $problems): void
    {
        if ($problems !== $this->last) {
            ($this->log)($problems === [] ? 'all is well again' : 'NO HEARTBEAT WHILE THIS LASTS: ' . implode('; ', $problems));
            $this->last = $problems;
        }
        if ($problems !== [] || $this->url === '') {
            return;
        }
        try {
            (new Client())->get($this->url, ['query' => ['status' => 'up', 'msg' => 'OK', 'ping' => ''], 'timeout' => 5, 'connect_timeout' => 3]);
        } catch (Throwable $error) {
            ($this->log)('the monitor did not answer: ' . Address::hide($error->getMessage()));
        }
    }
}
