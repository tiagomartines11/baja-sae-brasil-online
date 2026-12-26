<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Pessoa\Recusado;

/** A definition of rules that cannot be saved (BAJAAPP-119), with what is wrong in each block. */
final class RegrasInvalidas extends Recusado
{
    /** @param array<string, string> $erros where ("prioridades.2") => what to correct, in words */
    public function __construct(public readonly array $erros)
    {
        parent::__construct(self::VALOR_INVALIDO, 'Confira as regras: ' . implode(' ', $erros));
    }
}
