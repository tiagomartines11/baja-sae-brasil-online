<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Rbac\Clock;

/**
 * How many volunteer e-mails may still leave today. "Today" is always the
 * last 24 hours, because that is how Google counts: nothing begins again at
 * midnight.
 *
 * THE LAST 300 ARE FOR WHAT IS URGENT. With 1500 a day:
 *
 *     sent in the last 24 hours    0 ......... 1200 ......... 1500
 *     who may go                      everybody  |  urgent ones  |  nobody
 *
 * So 2000 invitations on the eve of an event never take the place of the
 * notice to somebody whose activity changed.
 *
 * CONFIRMATIONS OF AN ADDRESS HAVE A SMALL SHARE. They go to whatever address
 * somebody typed on a page, so they are the only ones whose number is not
 * ours to decide. At most 100 a day, and none of the last 300. The others
 * wait, and everything else goes on.
 *
 * It counts only what this queue sent. The forums and the certificates may
 * use the same account, so VOLUNTARIO_EMAIL_POR_DIA stays below its limit.
 */
final class CotaDiaria
{
    /** Nothing may go. */
    public const ESGOTADA = 'cota';
    /** Only the urgent ones may. */
    public const RESERVA = 'reserva';
    private const PARA_URGENTES = 300;
    private const CONFIRMACOES = 100;

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /** @return string|null ESGOTADA, RESERVA, or null when everybody may go */
    public function situacao(int $porDia): ?string
    {
        // With a very low number a day, 300 would leave nothing for the others.
        $reserva = min(self::PARA_URGENTES, intdiv($porDia, 2));
        $enviados = $this->enviados();
        return $enviados >= $porDia ? self::ESGOTADA : ($enviados >= $porDia - $reserva ? self::RESERVA : null);
    }

    public function permite(int $prioridade, int $porDia): bool
    {
        return match ($this->situacao($porDia)) {
            self::ESGOTADA => false,
            self::RESERVA => $prioridade <= Fila::URGENTE,
            null => true,
        };
    }

    /** The same for the confirmation of an address, which has less than the others. */
    public function permiteConfirmacao(int $porDia): bool
    {
        // On a server with a low number a day, a tenth of it, and at least one.
        $parte = max(1, min(self::CONFIRMACOES, intdiv($porDia, 10)));
        return $this->situacao($porDia) === null && $this->enviados('AND pendente_id IS NOT NULL') < $parte;
    }

    /**
     * With the ones that may have gone: the relay may have counted them.
     *
     * @param string $quais SQL written here, never from outside: only these messages
     */
    private function enviados(string $quais = ''): int
    {
        $desde = $this->relogio->now()->modify('-24 hours')->format('Y-m-d H:i:s');
        return (int) $this->banco->valor(
            "SELECT (SELECT COUNT(*) FROM voluntario_email WHERE enviado_em > ? $quais) + (SELECT COUNT(*) FROM voluntario_email WHERE estado = 'incerto' AND enviar_apos > ? $quais)",
            [$desde, $desde]
        );
    }
}
