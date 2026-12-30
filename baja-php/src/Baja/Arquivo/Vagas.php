<?php
declare(strict_types=1);

namespace Baja\Arquivo;

use Baja\Pessoa\Banco;

/**
 * Lets only a few requests at a time do something that takes much memory,
 * such as opening a photo. The others wait for their turn.
 *
 *     3 people send a photo in the same second, and there are 2 places:
 *
 *     1st   opens it ---------- done
 *     2nd   opens it -------- done
 *     3rd   waits ........... opens it ---------- done
 *
 * Each place is a lock of MySQL with a name (GET_LOCK), because the requests
 * are different processes and MySQL is what they share. It belongs to the
 * connection: if the program dies, the place is free again.
 */
final class Vagas
{
    /** Seconds between two looks at whether a place is free. */
    private const OLHAR_A_CADA = 0.1;

    /** @var callable(float): void */
    private $dormir;

    /**
     * @param float $esperar seconds until it gives up. A photo takes less than one, so this is for a long line
     * @param callable(float): void|null $dormir for tests, which do not wait
     */
    public function __construct(private Banco $banco, private string $nome, private int $quantas, private float $esperar, ?callable $dormir = null)
    {
        $this->dormir = $dormir ?? static fn(float $segundos) => usleep((int) ($segundos * 1_000_000));
    }

    /**
     * @template T
     * @param callable(): T $trabalho
     * @param callable(): \Throwable $semVaga what to throw when no place was free in all that time
     * @return T
     */
    public function usar(callable $trabalho, callable $semVaga): mixed
    {
        $vaga = $this->tomar() ?? throw $semVaga();
        try {
            return $trabalho();
        } finally {
            $this->banco->valor('SELECT RELEASE_LOCK(?)', [$vaga]);
        }
    }

    /** @return string|null the lock this request has now; null: all were taken until the end */
    private function tomar(): ?string
    {
        $ate = microtime(true) + $this->esperar;
        while (true) {
            for ($n = 1; $n <= $this->quantas; $n++) {
                $vaga = "baja_{$this->nome}_$n";
                if ((int) $this->banco->valor('SELECT GET_LOCK(?, 0)', [$vaga]) === 1) {
                    return $vaga;
                }
            }
            if (microtime(true) >= $ate) {
                return null;
            }
            ($this->dormir)(self::OLHAR_A_CADA);
        }
    }
}
