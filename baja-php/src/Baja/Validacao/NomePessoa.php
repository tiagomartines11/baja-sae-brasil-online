<?php
declare(strict_types=1);

namespace Baja\Validacao;

use Baja\Certificado\Insercao\Texto;

/**
 * A person's full name (BAJAAPP-135): two words or more, and no digits. A
 * name all in capitals, or all in small letters, gets a suggestion.
 */
final class NomePessoa
{
    private const MAXIMO = 200;

    public static function validar(#[\SensitiveParameter] string $digitado): Valor
    {
        $nome = Texto::limpar(Texto::normalizarEspacos($digitado));
        $erro = match (true) {
            $nome === '' => 'Escreva o seu nome completo.',
            preg_match('/\d/', $nome) === 1 => 'O nome não pode ter números.',
            preg_match('/^[\p{L}\p{M}\s.\x27\x{2018}\x{2019}-]+$/u', $nome) !== 1 => 'O nome só pode ter letras. Confira se há algum símbolo.',
            preg_match('/\p{L}.*\s.*\p{L}/u', $nome) !== 1 => 'Falta o sobrenome.',
            mb_strlen($nome) > self::MAXIMO => 'O nome pode ter até ' . self::MAXIMO . ' letras.',
            default => null,
        };
        if ($erro !== null) {
            return Valor::errado($erro);
        }
        $melhor = Texto::caixaUniforme($nome) === null ? $nome : Texto::caixaDeNome($nome);
        return Valor::certo($nome, null, $melhor === $nome ? null : $melhor);
    }
}
