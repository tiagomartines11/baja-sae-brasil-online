<?php
declare(strict_types=1);

namespace Robos;

use RuntimeException;

/**
 * Makes several people of HR call from the waitlist at the same instant.
 *
 * Inside one PHP program things happen one after the other. So each call is a
 * program of its own: it gets ready, says so, and waits. When all of them are
 * ready, all are told to go.
 */
final class AoMesmoTempo
{
    /**
     * @param list<array{0: string, 1: int, 2: int}> $chamadas HR's account, candidacy, demand line
     * @return list<bool> which ones worked
     */
    public static function chamar(array $chamadas): array
    {
        $programas = array_map(static function (array $c): array {
            $processo = proc_open([PHP_BINARY, __DIR__ . '/robos.php', 'chamar-uma', ...array_map(strval(...), $c)], [['pipe', 'r'], ['pipe', 'w'], STDERR], $canos);
            return is_resource($processo) ? [$processo, ...$canos] : throw new RuntimeException('Não consegui começar outro programa.');
        }, $chamadas);
        foreach ($programas as [, , $saida]) {
            fgets($saida) === "pronto\n" || throw new RuntimeException('Um dos programas não ficou pronto.');
        }
        foreach ($programas as [, $entrada]) {
            fwrite($entrada, "vai\n");
        }
        return array_map(static function (array $p): bool {
            [$processo, $entrada, $saida] = $p;
            $resposta = fgets($saida);
            fclose($entrada);
            fclose($saida);
            proc_close($processo);
            return match ($resposta) {
                "conseguiu\n" => true,
                "recusado\n" => false,
                default => throw new RuntimeException('Um dos programas parou no meio.'),
            };
        }, $programas);
    }
}
