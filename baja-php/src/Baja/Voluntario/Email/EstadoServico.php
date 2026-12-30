<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Rbac\Clock;

/**
 * How the service that sends the e-mails is, for HR to see, and for the next
 * process of the service to go on from (table voluntario_email_servico, one
 * row). The service says every few seconds that it is there; who reads
 * notices when it stopped saying so.
 */
final class EstadoServico
{
    public const FUNCIONANDO = 'funcionando';
    public const PARADO = 'parado';
    /** This server may write to nobody (Permitidos), so the service sends nothing. */
    public const NINGUEM = 'ninguem';
    /** It runs, but the mail server refuses everything. */
    public const RECUSADO = 'recusado';
    /** It runs, but today's limit was reached: ours (CotaDiaria), or the mail server's. */
    public const LIMITE_DO_DIA = 'limite_do_dia';
    /** What is left of today is only for the urgent ones. */
    public const SO_URGENTES = 'so_urgentes';

    /** In the column "limite", next to the ones of CotaDiaria: the mail server said that it was reached. */
    public const LIMITE_DO_SERVIDOR = 'servidor';
    private const SITUACOES = [self::LIMITE_DO_SERVIDOR => self::LIMITE_DO_DIA, CotaDiaria::ESGOTADA => self::LIMITE_DO_DIA, CotaDiaria::RESERVA => self::SO_URGENTES];

    /** Seconds of silence. More than a restart takes, so that a new version does not alarm HR. */
    private const SILENCIO = 120;

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /** @return array{situacao: string, desde: ?string} desde: null when it works, was never started here, or may write to nobody */
    public function ler(): array
    {
        if (Permitidos::ninguem()) { // Before anything else: starting the service would not help.
            return ['situacao' => self::NINGUEM, 'desde' => null];
        }
        $linha = $this->linha();
        if ($linha === null || $this->calado($linha)) {
            return ['situacao' => self::PARADO, 'desde' => $linha['visto_em'] ?? null];
        }
        $limite = self::SITUACOES[$linha['limite']] ?? null;
        return match (true) {
            $limite === self::LIMITE_DO_DIA => ['situacao' => $limite, 'desde' => $linha['limite_desde']],
            $linha['recusando_desde'] !== null => ['situacao' => self::RECUSADO, 'desde' => $linha['recusando_desde']],
            $limite !== null => ['situacao' => $limite, 'desde' => $linha['limite_desde']],
            default => ['situacao' => self::FUNCIONANDO, 'desde' => null],
        };
    }

    /**
     * What the process before this one left, which may be long ago.
     *
     * @return array{recusando: bool, limite: bool, esperar: int} limite: the mail server's; esperar: seconds until the next try
     */
    public function retomar(): array
    {
        $linha = $this->linha();
        $esperar = ($linha['tentar_em'] ?? null) === null ? 0 : max(0, strtotime($linha['tentar_em']) - $this->relogio->now()->getTimestamp());
        $recente = $linha !== null && !$this->calado($linha);
        return [
            'recusando' => $recente && $linha['recusando_desde'] !== null,
            'limite' => ($linha['limite'] ?? null) === self::LIMITE_DO_SERVIDOR && ($recente || $esperar > 0),
            'esperar' => $esperar,
        ];
    }

    /**
     * Said by the service. The dates of the first refusal, and of when the
     * limit was reached, stay while that lasts.
     *
     * @param string|null $limite LIMITE_DO_SERVIDOR, one of CotaDiaria, or null
     * @param int|null $esperar seconds until it tries again, after LIMITE_DO_SERVIDOR
     */
    public function estouAqui(bool $recusando, ?string $limite = null, ?int $esperar = null): void
    {
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $tentarEm = $esperar === null ? null : $this->relogio->now()->modify("+$esperar seconds")->format('Y-m-d H:i:s');
        // MySQL does these from left to right: limite_desde still sees the old "limite".
        $this->banco->executar(
            'INSERT INTO voluntario_email_servico (servico_id, visto_em, recusando_desde, limite, limite_desde, tentar_em) VALUES (1, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE visto_em = ?, recusando_desde = IF(?, COALESCE(recusando_desde, ?), NULL),
                limite_desde = IF(limite <=> ?, limite_desde, ?), limite = ?, tentar_em = ?',
            [
                $agora, $recusando ? $agora : null, $limite, $limite === null ? null : $agora, $tentarEm,
                $agora, (int) $recusando, $agora, $limite, $limite === null ? null : $agora, $limite, $tentarEm,
            ]
        );
    }

    /** @return array<string, ?string>|null */
    private function linha(): ?array
    {
        return $this->banco->linha('SELECT visto_em, recusando_desde, limite, limite_desde, tentar_em FROM voluntario_email_servico WHERE servico_id = 1');
    }

    /** @param array<string, ?string> $linha */
    private function calado(array $linha): bool
    {
        return $linha['visto_em'] < $this->relogio->now()->modify('-' . self::SILENCIO . ' seconds')->format('Y-m-d H:i:s');
    }
}
