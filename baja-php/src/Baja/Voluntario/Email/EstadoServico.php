<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Rbac\Clock;

/**
 * Whether the service that sends the e-mails is running, for HR to see
 * (table voluntario_email_servico, one row). The service says every few
 * seconds that it is there; who reads notices when it stopped saying so.
 */
final class EstadoServico
{
    public const FUNCIONANDO = 'funcionando';
    public const PARADO = 'parado';
    /** It runs, but the mail server refuses everything. */
    public const RECUSADO = 'recusado';
    /** Seconds of silence. More than a restart takes, so that a new version does not alarm HR. */
    private const SILENCIO = 120;

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /** @return array{situacao: string, desde: ?string} desde: null when it works, or was never started here */
    public function ler(): array
    {
        $linha = $this->banco->linha('SELECT visto_em, recusando_desde FROM voluntario_email_servico WHERE servico_id = 1');
        if ($linha === null || $linha['visto_em'] < $this->relogio->now()->modify('-' . self::SILENCIO . ' seconds')->format('Y-m-d H:i:s')) {
            return ['situacao' => self::PARADO, 'desde' => $linha['visto_em'] ?? null];
        }
        return ['situacao' => $linha['recusando_desde'] === null ? self::FUNCIONANDO : self::RECUSADO, 'desde' => $linha['recusando_desde']];
    }

    /** Said by the service. The date of the first refusal stays while it is refused. */
    public function estouAqui(bool $recusando): void
    {
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $this->banco->executar(
            'INSERT INTO voluntario_email_servico (servico_id, visto_em, recusando_desde) VALUES (1, ?, ?)
             ON DUPLICATE KEY UPDATE visto_em = ?, recusando_desde = IF(?, COALESCE(recusando_desde, ?), NULL)',
            [$agora, $recusando ? $agora : null, $agora, $recusando, $agora]
        );
    }
}
