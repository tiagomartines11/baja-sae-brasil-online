<?php
declare(strict_types=1);

namespace Robos;

use Baja\Pessoa\Banco;
use Throwable;

/**
 * Goes and looks at the server, for Guarda to judge. It only reads.
 *
 * Anything it cannot find out stays null, and Guarda refuses null.
 */
final class Ambiente
{
    /** @return array<string, mixed> */
    public static function fatos(Banco $banco): array
    {
        $smtp = self::env('SMTP_HOST');
        $forum = self::forum($banco);
        $mailpit = $smtp === 'mailpit' ? self::mailpit() : null;
        return [
            'marca' => self::env('ROBOS_PERMITIDOS'),
            'dominio' => self::env('BAJA_DOMAIN'),
            'env' => self::env('ENV'),
            'modo' => self::env('LISTEN_MODE'),
            'emails_permitidos' => self::env('VOLUNTARIO_EMAIL_PERMITIDOS'),
            'smtp' => $smtp,
            // Any web server can answer 200. Only Mailpit has this answer.
            'mailpit_responde' => is_string($mailpit['info']['Version'] ?? null) && isset($mailpit['info']['Messages']),
            'mailpit_repassa' => self::repassa($mailpit['webui'] ?? null),
            'forum_cookie' => $forum['cookie_domain'] ?? null,
            'forum_email' => match (true) {
                $forum === [] => null,
                ($forum['email_enable'] ?? '') === '0' => 'desligado',
                ($forum['smtp_delivery'] ?? '') === '1' => $forum['smtp_host'] ?? null,
                default => 'servidor', // PHP's own mail().
            },
        ];
    }

    /**
     * Straight from the environment, not through Baja\Util\Env: an empty
     * value must be seen as empty, never replaced by a default.
     */
    private static function env(string $nome): ?string
    {
        $valor = getenv($nome);
        return $valor === false || $valor === '' ? null : $valor;
    }

    /** @return array<string, string> */
    private static function forum(Banco $banco): array
    {
        try {
            return array_column($banco->linhas(
                "SELECT config_name, config_value FROM phpbb_baja.phpbb_config WHERE config_name IN ('cookie_domain', 'email_enable', 'smtp_delivery', 'smtp_host')"
            ), 'config_value', 'config_name');
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{info: ?array<string, mixed>, webui: ?array<string, mixed>} */
    private static function mailpit(): array
    {
        $ler = static function (string $caminho): ?array {
            $corpo = @file_get_contents("http://mailpit:8025/api/v1/$caminho", false, stream_context_create(['http' => ['timeout' => 5]]));
            $dados = $corpo === false ? null : json_decode($corpo, true);
            return is_array($dados) ? $dados : null;
        };
        return ['info' => $ler('info'), 'webui' => $ler('webui')];
    }

    /**
     * Mailpit can be told to pass messages on to a real server, by hand
     * ("release") or by itself. Not known counts as "it does" for Guarda.
     *
     * @param array<string, mixed>|null $webui
     */
    private static function repassa(?array $webui): ?bool
    {
        $rele = $webui['MessageRelay'] ?? null;
        return is_array($rele) && is_bool($rele['Enabled'] ?? null) ? $rele['Enabled'] : null;
    }
}
