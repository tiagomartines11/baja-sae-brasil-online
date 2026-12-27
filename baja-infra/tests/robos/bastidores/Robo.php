<?php
declare(strict_types=1);

namespace Robos;

/**
 * How we recognise what is ours (BAJAAPP-133).
 *
 * An account is a robot's only when BOTH are true: its name is robo-NNN and
 * its address ends in @robos.invalid. ".invalid" can never be registered, so
 * no real person can have such an address.
 */
final class Robo
{
    public const NOME = '/^robo-\d{3}$/';
    /** The same, as MySQL writes it. */
    public const NOME_SQL = '^robo-[0-9]{3}$';
    public const DOMINIO = '@robos.invalid';
    public const PROGRAMA = 'BAJA';
    /** The only event the robots may touch. */
    public const EVENTO = 'teste-robos';
    /** The two people of HR, as in robos/pessoas.ts. */
    public const RH = ['robo-901', 'robo-902'];

    public static function ehConta(string $nome, string $email): bool
    {
        return self::ehNome($nome) && self::ehEmail($email);
    }

    public static function ehNome(string $nome): bool
    {
        return preg_match(self::NOME . 'D', $nome) === 1;
    }

    public static function ehEmail(string $email): bool
    {
        return str_ends_with(strtolower($email), self::DOMINIO);
    }
}
