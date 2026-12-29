<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Env;

/**
 * Who may receive volunteer e-mails from this server (BAJAAPP-119).
 *
 * A copy of the production database on a test server has real addresses. So:
 *
 *     VOLUNTARIO_EMAIL_PERMITIDOS set     only those addresses, on any server
 *     not set, and ENV is "prod"          everybody
 *     not set, and anything else          nobody
 *
 * A server that does not say what it is (no ENV) sends to nobody. That is
 * the opposite of Env::isProduction(), because here the harm is in sending.
 *
 * The list is separated by commas: ana@example.org, or @example.org for a
 * whole domain.
 */
final class Permitidos
{
    public static function pode(#[\SensitiveParameter] string $email): bool
    {
        $email = mb_strtolower($email);
        $lista = array_filter(array_map(static fn(string $e) => mb_strtolower(trim($e)), explode(',', (string) Env::get('VOLUNTARIO_EMAIL_PERMITIDOS', ''))));
        if ($lista === []) {
            return Env::get('ENV') === 'prod';
        }
        return in_array($email, $lista, true) || in_array(strrchr($email, '@'), $lista, true);
    }
}
