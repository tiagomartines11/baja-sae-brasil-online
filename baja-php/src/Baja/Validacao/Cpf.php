<?php
declare(strict_types=1);

namespace Baja\Validacao;

use Baja\Certificado\Documento;

/**
 * A CPF somebody typed (BAJAAPP-135).
 *
 * Stricter than CofreCpf::normalizar(), which puts back a zero that a
 * spreadsheet ate. Here a person is typing, so ten digits is a digit missing.
 */
final class Cpf
{
    public static function validar(#[\SensitiveParameter] string $digitado): Valor
    {
        $cpf = (string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}.\x{2010}-\x{2015}-]+/u', '', $digitado);
        if ($cpf === '') {
            return Valor::errado('Escreva o seu CPF.');
        }
        if (preg_match('/^\d+$/', $cpf) !== 1) {
            return Valor::errado('O CPF só tem números. Confira o que você digitou.');
        }
        $diferenca = Documento::CPF_LENGTH - strlen($cpf);
        return match (true) {
            $diferenca === 1 => Valor::errado('Falta 1 número no CPF.'),
            $diferenca > 1 => Valor::errado("Faltam $diferenca números no CPF."),
            $diferenca === -1 => Valor::errado('Há 1 número a mais no CPF.'),
            $diferenca < -1 => Valor::errado('Há ' . -$diferenca . ' números a mais no CPF.'),
            !Documento::isValidCpf($cpf) => Valor::errado('Este CPF não existe. Confira se algum número está trocado.'),
            default => Valor::certo($cpf, self::mostrar($cpf)),
        };
    }

    /** @param string $cpf eleven digits, or dots in the place of the ones to hide */
    public static function mostrar(#[\SensitiveParameter] string $cpf): string
    {
        return mb_substr($cpf, 0, 3) . '.' . mb_substr($cpf, 3, 3) . '.' . mb_substr($cpf, 6, 3) . '-' . mb_substr($cpf, 9);
    }
}
