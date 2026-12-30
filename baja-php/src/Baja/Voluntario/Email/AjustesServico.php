<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Env;
use Baja\Util\Mailer;

/**
 * What the .env says to the service that sends the volunteer e-mails.
 *
 *   VOLUNTARIO_EMAIL_POR_MINUTO   how many a minute, from 1 to 600. Missing:
 *                                 NOTHING IS SENT, and the messages wait in
 *                                 the queue.
 *   VOLUNTARIO_EMAIL_POR_DIA      how many in 24 hours, from 1 to 10000.
 *                                 Missing: 1500. See CotaDiaria.
 *   VOLUNTARIO_EMAIL_PERMITIDOS   who may receive: see Permitidos. Missing:
 *                                 nobody, so NOTHING IS SENT, and the messages
 *                                 wait until somebody says who may.
 *
 * Misspelled, either of the numbers: nothing is sent.
 */
final class AjustesServico
{
    /** Google Workspace accepts 2000 from an account; the forums and the certificates may use the same one. */
    public const POR_DIA = 1500;
    private const MAXIMO_POR_MINUTO = 600;
    private const MAXIMO_POR_DIA = 10000;

    /** @param list<string> $problemas why nothing can be sent, for the log; empty when it can */
    private function __construct(public readonly int $porMinuto, public readonly int $porDia, public readonly array $problemas)
    {
    }

    public static function doAmbiente(): self
    {
        $problemas = [];
        $porMinuto = self::numero('VOLUNTARIO_EMAIL_POR_MINUTO', self::MAXIMO_POR_MINUTO, null, $problemas);
        $porDia = self::numero('VOLUNTARIO_EMAIL_POR_DIA', self::MAXIMO_POR_DIA, self::POR_DIA, $problemas);
        if (!Mailer::configurado()) {
            $problemas[] = 'SMTP_HOST, SMTP_PORT or SMTP_FROM_EMAIL is missing: nothing is sent';
        }
        if (Permitidos::ninguem()) {
            $problemas[] = 'VOLUNTARIO_EMAIL_PERMITIDOS is empty, so nobody may receive: nothing is sent';
        }
        return new self($porMinuto, $porDia, $problemas);
    }

    /**
     * @param int|null $seFaltar null: it may not be missing
     * @param list<string> $problemas what is wrong is added here
     */
    private static function numero(string $nome, int $maximo, ?int $seFaltar, array &$problemas): int
    {
        $escrito = trim((string) Env::get($nome, ''));
        if ($escrito === '' && $seFaltar !== null) {
            return $seFaltar;
        }
        if (preg_match('/^\d{1,5}$/D', $escrito) === 1 && (int) $escrito >= 1 && (int) $escrito <= $maximo) {
            return (int) $escrito;
        }
        $problemas[] = $escrito === '' ? "$nome is missing: nothing is sent" : "$nome is \"$escrito\", which is not a number from 1 to $maximo: nothing is sent";
        return 0;
    }
}
