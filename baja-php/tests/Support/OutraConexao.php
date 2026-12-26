<?php
declare(strict_types=1);

namespace Baja\Tests\Support;

use RuntimeException;

/**
 * Somebody else using the database at the same time: another PHP process,
 * with a connection of its own. For the tests about two transactions that get
 * in each other's way, which one connection cannot show.
 *
 *     $outra = new OutraConexao($prende, $quer);   has changed the rows of $prende, and holds them
 *     $outra->pedir();                             now also wants the rows of $quer
 *     $outra->largar();                            lets go of everything; nothing it did stays
 */
final class OutraConexao
{
    /** @var resource */
    private $processo;
    /** @var array<int, resource> */
    private array $canos = [];

    public function __construct(string $prende, string $quer)
    {
        $this->processo = proc_open([PHP_BINARY, __DIR__ . '/outra-conexao.php', $prende, $quer], [['pipe', 'r'], ['pipe', 'w'], STDERR], $this->canos) ?: throw new RuntimeException('No second process.');
        $this->esperar('preso');
    }

    public function pedir(): void
    {
        fwrite($this->canos[0], "pedir\n");
    }

    public function largar(): void
    {
        $this->esperar('conseguiu');
        fwrite($this->canos[0], "largar\n");
        $this->esperar('largou');
        array_map(fclose(...), $this->canos);
        proc_close($this->processo);
    }

    private function esperar(string $palavra): void
    {
        $leu = trim((string) fgets($this->canos[1]));
        if ($leu !== $palavra) {
            throw new RuntimeException("The second process should have said \"$palavra\", and said \"$leu\".");
        }
    }
}
