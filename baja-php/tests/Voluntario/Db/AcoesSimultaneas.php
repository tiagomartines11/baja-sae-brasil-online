<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;

/**
 * Buttons pressed at the same instant (BAJAAPP-119). Each one is pressed in a
 * process of its own, as on the server, because inside one process nothing
 * happens at the same time. For tests with a user called $rh.
 */
trait AcoesSimultaneas
{
    /**
     * @param list<array{0: string, 1: string, 2: array, 3?: User}> $acoes service, function, arguments ("@": the user), who (the test's $rh)
     * @param callable|null $enquanto what this test does meanwhile, once all of them are waiting for the instant
     * @return array<string, int> how each one ended => how many
     */
    private function aoMesmoTempo(array $acoes, ?callable $enquanto = null): array
    {
        $comeca = (string) (microtime(true) + 1); // Time for all of them to be ready.
        $processos = [];
        foreach ($acoes as $acao) {
            $canos = [];
            $processo = proc_open([PHP_BINARY, __DIR__ . '/Support/acao.php', $comeca, (string) ($acao[3] ?? $this->rh)->getUserId()], [['pipe', 'r'], ['pipe', 'w'], STDERR], $canos);
            $this->assertIsResource($processo);
            fwrite($canos[0], json_encode(array_slice($acao, 0, 3), JSON_THROW_ON_ERROR));
            fclose($canos[0]);
            $processos[] = [$processo, $canos[1]];
        }
        $enquanto === null || $enquanto();
        $fim = [];
        foreach ($processos as [$processo, $cano]) {
            $fim[] = (string) stream_get_contents($cano);
            fclose($cano);
            proc_close($processo);
        }
        $quantos = array_count_values($fim);
        ksort($quantos);
        return $quantos;
    }
}
