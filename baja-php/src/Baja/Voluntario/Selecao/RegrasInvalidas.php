<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use RuntimeException;

/** A definition of rules that cannot be saved (BAJAAPP-119), with what is wrong in each block. Not a Recusado: the page shows each message next to its block. */
final class RegrasInvalidas extends RuntimeException
{
    /** @param array<string, string> $erros where ("prioridades.2") => what to correct, in words */
    public function __construct(public readonly array $erros)
    {
        parent::__construct('Confira as regras: ' . implode(' ', $erros));
    }
}
