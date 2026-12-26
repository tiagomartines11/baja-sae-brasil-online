<?php
declare(strict_types=1);

namespace Robos;

use Baja\Pessoa\Banco;

/**
 * How busy the database and PHP are, on opening day. It only reads counters
 * that both keep anyway, and nothing about anybody.
 */
final class Medidor
{
    private const CONTADORES = ['Threads_connected', 'Threads_running', 'Slow_queries', 'Innodb_row_lock_waits'];
    /** Of the lap counting: asks each PHP pool how many workers are busy and how many requests wait for one. */
    private const FILA_DO_PHP = '/var/www/html/scripts/contagem-fpm-status.php';

    public function __construct(private Banco $banco)
    {
    }

    /** @param callable(array<string, mixed>): void $mostrar */
    public function ate(callable $parar, callable $mostrar): void
    {
        for (; !$parar(); usleep(2_000_000)) {
            $mostrar($this->agora());
        }
        $mostrar($this->agora());
    }

    /** @return array{banco: array<string, int>, php: ?array<string, int>} php is null when it does not say */
    public function agora(): array
    {
        $nomes = "'" . implode("', '", self::CONTADORES) . "'";
        $banco = array_map('intval', array_column($this->banco->linhas("SHOW GLOBAL STATUS WHERE Variable_name IN ($nomes)"), 'Value', 'Variable_name'));
        $banco['max_connections'] = (int) $this->banco->valor('SELECT @@max_connections');
        $php = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . self::FILA_DO_PHP . ' 2>/dev/null'), true)['www'] ?? null;
        return ['banco' => $banco, 'php' => is_array($php) ? array_filter($php, 'is_int') : null];
    }
}
