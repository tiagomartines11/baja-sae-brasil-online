<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Env;
use Baja\Util\Mailer;

/**
 * What the .env says to the service that sends the volunteer e-mails.
 *
 *   VOLUNTARIO_EMAIL_POR_MINUTO   how many a minute the relay accepts, from 1
 *                                 to 600. Missing or misspelled: NOTHING IS
 *                                 SENT, and the messages wait in the queue.
 *
 * Who may receive is another setting: see Permitidos.
 */
final class AjustesServico
{
    private const MAXIMO = 600;

    /** @param list<string> $problemas why nothing can be sent, for the log; empty when it can */
    private function __construct(public readonly int $porMinuto, public readonly array $problemas)
    {
    }

    public static function doAmbiente(): self
    {
        $escrito = trim((string) Env::get('VOLUNTARIO_EMAIL_POR_MINUTO', ''));
        $vale = preg_match('/^\d{1,3}$/D', $escrito) === 1 && (int) $escrito >= 1 && (int) $escrito <= self::MAXIMO;
        return new self($vale ? (int) $escrito : 0, array_keys(array_filter([
            'VOLUNTARIO_EMAIL_POR_MINUTO is missing: nothing is sent' => $escrito === '',
            "VOLUNTARIO_EMAIL_POR_MINUTO is \"$escrito\", which is not a number from 1 to " . self::MAXIMO . ': nothing is sent' => $escrito !== '' && !$vale,
            'SMTP_HOST, SMTP_PORT or SMTP_FROM_EMAIL is missing: nothing is sent' => !Mailer::configurado(),
        ])));
    }
}
