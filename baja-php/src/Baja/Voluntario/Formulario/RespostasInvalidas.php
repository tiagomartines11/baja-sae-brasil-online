<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use RuntimeException;

/** Some answers cannot be accepted. $erros says which, in words for the person: question code => message. It never has what they typed. */
final class RespostasInvalidas extends RuntimeException
{
    /** @param array<string, string> $erros */
    public function __construct(public readonly array $erros)
    {
        parent::__construct('Há ' . count($erros) . ' resposta(s) para corrigir.');
    }
}
