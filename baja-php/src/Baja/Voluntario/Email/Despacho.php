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
 */
final class Despacho
{
    /** Minutes to wait after the 1st, 2nd... refusal. After the last one it gives up: both about 15 hours later, so that a night without the relay loses nothing. */
    private const ESPERAS = [5, 30, 120, 720];
    private const ESPERAS_URGENTES = [1, 3, 10, 30, 120, 720];
    /** Refusals in a row that mean the relay is down, and not that something is wrong with a message. */
    public const RELAY_FORA_APOS = 3;
    private const PREPARANDO = 'preparando';
    /** A message that kills the program each time it is written must not stop the others forever. */
    private const PREPAROS = 5;
    private const TRAVA = 'baja_voluntario_email';

    public function __construct(private Banco $banco, private Clock $relogio, private Mensagens $mensagens)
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
     * @return array{0: string, 1: Entrega|null}|null the state it ended in, and what the relay said, if it was asked; null when none is due
     */
    public function enviarProxima(Carteiro $carteiro): ?array
    {
        $linha = $this->banco->linha("SELECT * FROM voluntario_email WHERE estado = 'pendente' AND enviar_apos <= ? ORDER BY prioridade, enviar_apos, email_fila_id LIMIT 1", [$this->relogio->now()->format('Y-m-d H:i:s')]);
        return $linha === null ? null : $this->enviarUma($linha, $carteiro);
    }

    /**
     * Sends what is due, and ends. The service (Expedidor) does the same
     * without ending.
     *
     * @param callable(float): void $dormir waits this many seconds
     * @return array<string, int>|null state => how many went to it now; null when another one is sending
     */
    public function enviar(Carteiro $carteiro, int $maximo, int $porMinuto, callable $dormir): ?array
    {
        if ($maximo < 1 || $porMinuto < 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O máximo e o número por minuto precisam ser 1 ou mais.');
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
                $fim = $this->enviarProxima($carteiro);
                if ($fim === null) {
                    break;
                }
                [$estado, $entrega] = $fim;
                $contagem[$estado]++;
                $foiAoServidor = $entrega !== null;
                $recusasSeguidas = $entrega === Entrega::RECUSADA ? $recusasSeguidas + 1 : 0;
            }
            return $contagem;
        } finally {
            $this->largarVez();
        }
    }

    private function haVencida(): bool
    {
        return $this->banco->valor("SELECT 1 FROM voluntario_email WHERE estado = 'pendente' AND enviar_apos <= ? LIMIT 1", [$this->relogio->now()->format('Y-m-d H:i:s')]) !== null;
    }

    /**
     * @param array<string, mixed> $linha of voluntario_email
     * @return array{0: string, 1: Entrega|null} the state it ended in, and what the relay said, if it was asked
     */
    private function enviarUma(array $linha, Carteiro $carteiro): array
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
        if ($entrega === Entrega::RECUSADA || $entrega === Entrega::ENDERECO_RECUSADO) {
            $this->mensagens->desfazer($mensagem); // Nobody received the link in it.
        }
        $esperas = (int) $linha['prioridade'] <= Fila::URGENTE ? self::ESPERAS_URGENTES : self::ESPERAS;
        $espera = $esperas[(int) $linha['tentativas']] ?? null;
        $estado = match ($entrega) {
            Entrega::ACEITA => $this->guardar($id, 'enviado', null),
            Entrega::INCERTA => $this->guardar($id, 'incerto', 'sem_resposta'),
            Entrega::ENDERECO_RECUSADO => $this->guardar($id, 'falhou', 'endereco_recusado'),
            Entrega::RECUSADA => $espera === null ? $this->guardar($id, 'falhou', 'recusado') : $this->guardar($id, 'pendente', 'recusado', $espera),
        };
        return [$estado, $entrega];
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
