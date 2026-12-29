<?php
declare(strict_types=1);

namespace Baja\Validacao;

/**
 * What came out of checking one thing a person typed (BAJAAPP-135).
 *
 * Either $erro says what is wrong and how to fix it, or $guardado is what to
 * store and $mostrado what to show. $sugestao is a version that looks more
 * right ("ANA SILVA" => "Ana Silva"): the page may offer it, and nobody ever
 * applies it by itself.
 *
 * docs/validation-cases.json has the cases, for these classes and for the
 * browser's: both test suites read it.
 */
final class Valor
{
    private function __construct(public readonly ?string $guardado, public readonly ?string $mostrado, public readonly ?string $erro, public readonly ?string $sugestao)
    {
    }

    public static function certo(#[\SensitiveParameter] string $guardado, #[\SensitiveParameter] ?string $mostrado = null, #[\SensitiveParameter] ?string $sugestao = null): self
    {
        return new self($guardado, $mostrado ?? $guardado, null, $sugestao);
    }

    /** @param string $erro in words for the person. Never with what they typed */
    public static function errado(string $erro): self
    {
        return new self(null, null, $erro, null);
    }
}
