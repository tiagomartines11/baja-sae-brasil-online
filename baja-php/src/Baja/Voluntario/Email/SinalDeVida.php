<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

/**
 * Tells the monitor (Uptime Kuma), once a minute, that e-mails are leaving.
 * As with the backups (docs/backup-restore.md), silence is the alarm: when
 * the service is down, or something is wrong, nothing is said.
 *
 * The same as the phone notifications' Baja\Push\Heartbeat, which is not in
 * this branch yet: once both are together, one of them can go.
 */
final class SinalDeVida
{
    private const TEMPO_LIMITE = 5;

    /** @var list<string> */
    private array $ultimos = [];

    /** @param \Closure(string): void $anotar writes a line in the log */
    public function __construct(#[\SensitiveParameter] private string $url, private \Closure $anotar)
    {
    }

    /** @param list<string> $problemas */
    public function dar(array $problemas): void
    {
        if ($problemas !== $this->ultimos) {
            ($this->anotar)($problemas === [] ? 'all is well again' : 'NO HEARTBEAT WHILE THIS LASTS: ' . implode('; ', $problemas));
            $this->ultimos = $problemas;
        }
        if ($problemas !== [] || $this->url === '') {
            return;
        }
        $endereco = $this->url . (str_contains($this->url, '?') ? '&' : '?') . 'status=up&msg=OK&ping=';
        // Its warning would quote the address, and whoever knows the address can silence the alarm.
        if (@file_get_contents($endereco, false, stream_context_create(['http' => ['timeout' => self::TEMPO_LIMITE]])) === false) {
            ($this->anotar)('the monitor did not answer');
        }
    }
}
