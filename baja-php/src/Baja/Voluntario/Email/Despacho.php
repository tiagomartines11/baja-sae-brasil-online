<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Util\Entrega;

/**
 * Takes messages out of the queue (Fila) and hands them to the relay.
 *
 * NEVER TWICE, also when the power goes in the middle. Each message takes
 * three steps, each saved before the next one:
 *
 *     1. "enviando", with the note "preparando": its text is being written
 *     2. the note goes away: from here on, the relay may have it
 *     3. how it ended
 *
 * Whoever comes after a program that died looks at what it left. Stopped in
 * step 1: it certainly did not go, so it waits again. In step 2: nobody
 * knows, so it becomes "incerto", and is not sent again by itself.
 *
 * A REFUSAL COSTS AN ATTEMPT ONLY WHEN IT MAY BE ABOUT THE MESSAGE. When the
 * relay does not serve us, or the day's limit was reached (Entrega), the
 * message goes back to the queue as if nobody had tried it.
 */
final class Despacho
{
    /** Minutes to wait after the 1st, 2nd... refusal. After the last one it gives up: both about 27 hours later, because Google may refuse an account for 24. */
    private const ESPERAS = [5, 30, 120, 720, 720];
    private const ESPERAS_URGENTES = [1, 3, 10, 30, 120, 720, 720];
    /** The same when the relay does not serve us, which costs no attempt. More than the minute between two tries then (Expedidor), so that each try is another message. */
    private const ESPERA_SEM_SERVICO = 5;
    private const ESPERA_SEM_SERVICO_URGENTE = 2;
    /** Minutes between two tries after the relay said that the day's limit was reached. */
    public const ESPERA_LIMITE = 15;
    /** Refusals in a row that mean the relay is down, and not that something is wrong with a message. */
    public const RELAY_FORA_APOS = 3;
    private const PREPARANDO = 'preparando';
    /** A message that kills the program each time it is written must not stop the others forever. */
    private const PREPAROS = 5;
    private const TRAVA = 'baja_voluntario_email';

    public function __construct(private Banco $banco, private Clock $relogio, private Mensagens $mensagens, private CotaDiaria $cota)
    {
    }

    /**
     * Only one may send at a time: the service, or the command by hand. The
     * lock belongs to the connection, so it goes with a program that dies.
     *
     * @return int|null how many the last one left halfway and may have gone ("incerto" now); null: another one is sending
     */
    public function tomarVez(): ?int
    {
        if ((int) $this->banco->valor('SELECT GET_LOCK(?, 0)', [self::TRAVA]) !== 1) {
            return null;
        }
        $this->banco->executar(
            "UPDATE voluntario_email SET estado = IF(tentativas >= ?, 'falhou', 'pendente'), erro = 'interrompido' WHERE estado = 'enviando' AND erro = ?",
            [self::PREPAROS, self::PREPARANDO]
        );
        return $this->banco->executar("UPDATE voluntario_email SET estado = 'incerto', erro = 'interrompido' WHERE estado = 'enviando'");
    }

    public function largarVez(): void
    {
        $this->banco->valor('SELECT RELEASE_LOCK(?)', [self::TRAVA]);
    }

    /**
     * Sends the most urgent one that is due. Only for who has tomarVez().
     *
     * @param int|null $porDia how many may go in 24 hours (CotaDiaria); null: as many as there are, where nothing goes to a real relay
     * @param bool $limiteDoServidor the relay said that the day's limit was reached: this is only a try, so no refusal costs an attempt
     * @return array{0: string, 1: Entrega|null}|null the state it ended in, and what the relay said, if it was asked; null when none is due, or may go today
     */
    public function enviarProxima(Carteiro $carteiro, ?int $porDia, bool $limiteDoServidor = false): ?array
    {
        $linha = $this->proxima();
        if ($linha !== null && $linha['pendente_id'] !== null && $porDia !== null && !$this->cota->permiteConfirmacao($porDia)) {
            $linha = $this->proxima('AND pendente_id IS NULL'); // The confirmations used their share, and wait. They don't hold the others.
        }
        if ($linha === null || ($porDia !== null && !$this->cota->permite((int) $linha['prioridade'], $porDia))) {
            return null; // The most urgent one may not go, so none may.
        }
        return $this->enviarUma($linha, $carteiro, $limiteDoServidor);
    }

    /**
     * The most urgent one that is due.
     *
     * @param string $quais SQL written here, never from outside: only among these
     * @return array<string, mixed>|null its row
     */
    private function proxima(string $quais = ''): ?array
    {
        return $this->banco->linha("SELECT * FROM voluntario_email WHERE estado = 'pendente' AND enviar_apos <= ? $quais ORDER BY prioridade, enviar_apos, email_fila_id LIMIT 1", [$this->relogio->now()->format('Y-m-d H:i:s')]);
    }

    /** @return string|null what is left of today: see CotaDiaria */
    public function cota(int $porDia): ?string
    {
        return $this->cota->situacao($porDia);
    }

    /**
     * Sends what is due, and ends. The service (Expedidor) does the same
     * without ending.
     *
     * @param callable(float): void $dormir waits this many seconds
     * @param int|null $porDia as in enviarProxima()
     * @return array<string, int>|null state => how many went to it now; null when another one is sending
     */
    public function enviar(Carteiro $carteiro, int $maximo, int $porMinuto, callable $dormir, ?int $porDia = null): ?array
    {
        if ($maximo < 1 || $porMinuto < 1 || ($porDia !== null && $porDia < 1)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O máximo e os números por minuto e por dia precisam ser 1 ou mais.');
        }
        $incertas = $this->tomarVez();
        if ($incertas === null) {
            return null;
        }
        try {
            $contagem = array_fill_keys(Fila::ESTADOS, 0);
            $contagem['incerto'] = $incertas;
            $recusasSeguidas = 0;
            $foiAoServidor = false;
            for ($n = 0; $n < $maximo && $recusasSeguidas < self::RELAY_FORA_APOS; $n++) {
                if ($foiAoServidor && $this->haVencida()) {
                    $dormir(60 / $porMinuto);
                }
                $fim = $this->enviarProxima($carteiro, $porDia);
                if ($fim === null) {
                    break;
                }
                [$estado, $entrega] = $fim;
                $contagem[$estado]++;
                if ($entrega === Entrega::LIMITE_DIARIO) {
                    break; // It would refuse every other one.
                }
                $foiAoServidor = $entrega !== null;
                $recusasSeguidas = self::talvezDoServidor($entrega) ? $recusasSeguidas + 1 : 0;
            }
            return $contagem;
        } finally {
            $this->largarVez();
        }
    }

    /** Refused in a way that may be about the relay, and not about this message. */
    public static function talvezDoServidor(?Entrega $entrega): bool
    {
        return in_array($entrega, [Entrega::RECUSADA, Entrega::NAO_ATENDE], true);
    }

    private function haVencida(): bool
    {
        return $this->banco->valor("SELECT 1 FROM voluntario_email WHERE estado = 'pendente' AND enviar_apos <= ? LIMIT 1", [$this->relogio->now()->format('Y-m-d H:i:s')]) !== null;
    }

    /**
     * @param array<string, mixed> $linha of voluntario_email
     * @return array{0: string, 1: Entrega|null} the state it ended in, and what the relay said, if it was asked
     */
    private function enviarUma(array $linha, Carteiro $carteiro, bool $limiteDoServidor): array
    {
        $id = (int) $linha['email_fila_id'];
        if ($this->banco->executar("UPDATE voluntario_email SET estado = 'enviando', erro = ?, tentativas = tentativas + 1 WHERE email_fila_id = ? AND estado = 'pendente'", [self::PREPARANDO, $id]) !== 1) {
            return ['cancelado', null]; // Erased with the person, or cancelled, in the meantime.
        }
        try {
            $mensagem = $this->mensagens->montar($linha);
        } catch (Recusado $e) {
            if ($e->motivo === Recusado::BANCO) {
                throw $e; // The database, not the message, is the problem: it stays "preparando", and waits again.
            }
            return [$this->guardar($id, 'falhou', $e->motivo), null];
        }
        if (is_string($mensagem)) {
            return [$this->guardar($id, $mensagem === Mensagens::NAO_PERMITIDO ? 'bloqueado' : 'cancelado', $mensagem), null];
        }
        if ($this->banco->executar("UPDATE voluntario_email SET erro = NULL WHERE email_fila_id = ? AND estado = 'enviando'", [$id]) !== 1) {
            $this->mensagens->desfazer($mensagem);
            return ['cancelado', null];
        }
        $entrega = $carteiro->entregar($mensagem['para'], $mensagem['assunto'], $mensagem['corpo'], $mensagem['remetente']);
        if ($entrega !== Entrega::ACEITA && $entrega !== Entrega::INCERTA) {
            $this->mensagens->desfazer($mensagem); // Nobody received the link in it.
        }
        $urgente = (int) $linha['prioridade'] <= Fila::URGENTE;
        if ($entrega === Entrega::LIMITE_DIARIO || ($limiteDoServidor && self::talvezDoServidor($entrega))) {
            return [$this->devolver($linha, 'limite_diario', self::ESPERA_LIMITE), $entrega];
        }
        if ($entrega === Entrega::NAO_ATENDE) {
            return [$this->devolver($linha, 'recusado', $urgente ? self::ESPERA_SEM_SERVICO_URGENTE : self::ESPERA_SEM_SERVICO), $entrega];
        }
        $esperas = $urgente ? self::ESPERAS_URGENTES : self::ESPERAS;
        $espera = $esperas[(int) $linha['tentativas']] ?? null;
        $estado = match ($entrega) {
            Entrega::ACEITA => $this->guardar($id, 'enviado', null),
            Entrega::INCERTA => $this->guardar($id, 'incerto', 'sem_resposta'),
            Entrega::ENDERECO_RECUSADO => $this->guardar($id, 'falhou', 'endereco_recusado'),
            Entrega::RECUSADA => $espera === null ? $this->guardar($id, 'falhou', 'recusado') : $this->guardar($id, 'pendente', 'recusado', $espera),
        };
        return [$estado, $entrega];
    }

    /** Back to the queue, with as many attempts as it had before this one. */
    private function devolver(array $linha, string $erro, int $esperarMinutos): string
    {
        $this->banco->executar('UPDATE voluntario_email SET tentativas = ? WHERE email_fila_id = ?', [$linha['tentativas'], $linha['email_fila_id']]);
        return $this->guardar((int) $linha['email_fila_id'], 'pendente', $erro, $esperarMinutos);
    }

    private function guardar(int $id, string $estado, ?string $erro, int $esperarMinutos = 0): string
    {
        $agora = $this->relogio->now();
        $this->banco->executar(
            'UPDATE voluntario_email SET estado = ?, erro = ?, enviado_em = ?, enviar_apos = ? WHERE email_fila_id = ?',
            [$estado, $erro, $estado === 'enviado' ? $agora->format('Y-m-d H:i:s') : null, $agora->modify("+$esperarMinutos minutes")->format('Y-m-d H:i:s'), $id]
        );
        return $estado;
    }
}
