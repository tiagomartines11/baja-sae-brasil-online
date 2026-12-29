<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Util;

/** Starts the made-up mail server (smtp-falso.php) for one message, and tells the Mailer where it is. */
final class ServidorFalso
{
    /**
     * @template T
     * @param array<string, ?string> $respostas command => what it answers, as smtp-falso.php explains
     * @param callable(): T $mandar sends one message
     * @return array{0: T, 1: string} what $mandar said, and the message the server received
     */
    public static function comRespostas(array $respostas, callable $mandar): array
    {
        $processo = proc_open([PHP_BINARY, __DIR__ . '/smtp-falso.php', json_encode($respostas)], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $canos);
        putenv('SMTP_PORT=' . trim(fgets($canos[1])));
        $disse = $mandar();
        $recebida = stream_get_contents($canos[1]);
        proc_close($processo);
        return [$disse, $recebida];
    }
}
