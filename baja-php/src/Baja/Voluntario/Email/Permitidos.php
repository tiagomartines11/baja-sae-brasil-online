<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Env;

/**
 * Who may receive volunteer e-mails from this server (BAJAAPP-119).
 *
 * A copy of the production database on a test server has real addresses. So
 * each server says who it may write to, in VOLUNTARIO_EMAIL_PERMITIDOS:
 *
 *     *                                everybody: production
 *     ana@example.org, @example.org    only this address, and this whole domain
 *     empty                            NOBODY, on any server
 *
 * It does not matter what the server says it is (ENV): staging says "prod"
 * too. With nobody allowed the messages wait in the queue (AjustesServico);
 * with a list, one for somebody who is not on it is given up ("bloqueado").
 */
final class Permitidos
{
    private const TODOS = '*';

    public static function pode(#[\SensitiveParameter] string $email): bool
    {
        $email = mb_strtolower($email);
        return array_intersect([self::TODOS, $email, strrchr($email, '@')], self::lista()) !== [];
    }

    /** Can nobody at all receive? */
    public static function ninguem(): bool
    {
        return self::lista() === [];
    }

    /** For the service's log: who may, without anybody's address. */
    public static function descricao(): string
    {
        $lista = self::lista();
        $dominios = array_filter($lista, static fn(string $e) => $e[0] === '@');
        return match (true) {
            $lista === [] => 'NOBODY, because VOLUNTARIO_EMAIL_PERMITIDOS is empty',
            in_array(self::TODOS, $lista, true) => 'everybody',
            default => 'only ' . implode(', ', [...$dominios, count($lista) - count($dominios) . ' other address(es)']),
        };
    }

    /** @return string[] what can match somebody. Anything else, like "todos" or "*@example.org", is left out */
    private static function lista(): array
    {
        $escritos = array_map(static fn(string $e) => mb_strtolower(trim($e)), explode(',', (string) Env::get('VOLUNTARIO_EMAIL_PERMITIDOS', '')));
        return array_filter($escritos, static fn(string $e) => $e === self::TODOS || (str_contains($e, '@') && !str_contains($e, self::TODOS)));
    }
}
