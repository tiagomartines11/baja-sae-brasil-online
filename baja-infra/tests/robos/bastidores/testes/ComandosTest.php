<?php
declare(strict_types=1);

namespace Robos\Testes;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * GuardaTest says that the refusal is right. This says that nobody can go
 * around it: each command is run for real, as robos.sh runs it, on a server
 * that does not have the mark, and must stop before touching anything.
 */
final class ComandosTest extends ComBanco
{
    /** @return list<array{string}> */
    public static function comandos(): array
    {
        // Read from the program itself, so that a command added later is tested too.
        preg_match_all("/case '([a-z-]+)':/", (string) file_get_contents(dirname(__DIR__) . '/robos.php'), $p);
        return array_map(static fn(string $comando): array => [$comando], $p[1]);
    }

    public function testThereAreCommandsToTest(): void
    {
        self::assertContains(['apagar'], self::comandos());
        self::assertCount(7, self::comandos());
    }

    #[DataProvider('comandos')]
    public function testStopsWhereRobotsMayNotRun(string $comando): void
    {
        $this->robos();
        $antes = $this->fotografia();
        foreach ([[], ['ROBOS_PERMITIDOS' => 'staging', 'BAJA_DOMAIN' => 'bajasaebrasil.net', 'ENV' => 'prod', 'LISTEN_MODE' => 'listen-tls']] as $servidor) {
            $processo = proc_open([PHP_BINARY, dirname(__DIR__) . '/robos.php', $comando, '--autor=superadmin'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $canos, null, $servidor + getenv());
            $disse = stream_get_contents($canos[1]) . stream_get_contents($canos[2]);
            self::assertSame(3, proc_close($processo), $disse);
            self::assertStringContainsString('OS ROBÔS NÃO RODAM AQUI', $disse);
        }
        self::assertSame($antes, $this->fotografia());
    }
}
