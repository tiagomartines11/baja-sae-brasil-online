<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use RuntimeException;

/** Not an error: it undoes a transaction whose answer is still wanted, as in an ensaio (BAJAAPP-119). Whoever throws it catches it. */
final class Desfeito extends RuntimeException
{
    /** @param array<string, mixed> $feito what it would have done */
    public function __construct(#[\SensitiveParameter] public readonly array $feito)
    {
        parent::__construct('Undone on purpose.');
    }
}
