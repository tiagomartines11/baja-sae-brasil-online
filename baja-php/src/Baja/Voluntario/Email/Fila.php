<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Util\Entrega;

/**
 * The queue of volunteer e-mails (table voluntario_email, BAJAAPP-119).
 *
 * Pages and commands only put messages in the queue. One scheduled command
 * takes them out, slowly, because the relay does not accept hundreds at once.
 *
 * NEVER TWICE. Two rules do it:
 *   - "chave" says what the message is ("convite:12:345"). A second one with
 *     the same key is not added.
 *   - a row is marked "enviando", and saved, BEFORE it goes to the relay. If
 *     the program dies there, nobody knows whether it went, so the row
 *     becomes "incerto" and is not tried again by itself.
 *
 *     pendente -> enviando -> enviado
 *                          -> pendente, later (the relay refused it, up to 5 times)
 *                          -> falhou      (5 times, or no such address)
 *                          -> incerto     (may have gone)
 *                          -> bloqueado   (address not on this server's list)
 *                          -> cancelado   (no longer makes sense)
 *
 * The row has no address and no text. Both are worked out on sending, so a
 * corrected address is used and a deleted person gets nothing.
 */
final class Fila
{
    public const ESTADOS = ['pendente', 'enviando', 'enviado', 'incerto', 'falhou', 'bloqueado', 'cancelado'];
    /** Minutes to wait after the 1st, 2nd... refusal. After the last one it gives up. */
    private const ESPERAS = [5, 30, 120, 720];
    /** Refusals in a row that mean the relay is down, and not that something is wrong with a message. */
    private const DESISTIR_APOS = 3;
    private const TRAVA = 'baja_voluntario_email';

    public function __construct(private Banco $banco, private Clock $relogio, private Modelos $modelos, private Mensagens $mensagens)
    {
    }

    /**
     * @param string $chave what makes it the same message
     * @param array{email_id?: ?int, campanha_id?: ?int, candidatura_id?: ?int, pendente_id?: ?int} $mais email_id: this address and not the person's main one; pendente_id: one that they did not prove yet (EmailsPessoa)
     * @return bool false when this message was already in the queue, sent or not
     */
    public function colocar(string $chave, string $modelo, string $programaId, int $pessoaId, array $mais = []): bool
    {
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        // They had left when its turn came, and now they are back: it was never sent.
        $this->banco->executar("DELETE FROM voluntario_email WHERE chave = ? AND estado = 'cancelado' AND erro = ?", [$chave, Mensagens::DESISTIU]);
        return $this->banco->executar(
            'INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, email_id, campanha_id, candidatura_id, pendente_id, estado, enviar_apos, criado_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE chave = chave',
            [$chave, $this->modelos->id($programaId, $modelo, $mais['campanha_id'] ?? null), $pessoaId, $mais['email_id'] ?? null, $mais['campanha_id'] ?? null, $mais['candidatura_id'] ?? null, $mais['pendente_id'] ?? null, 'pendente', $agora, $agora]
        ) === 1;
    }

    /**
     * The same message to many people, about one campaign.
     *
     * @param array<string, array{pessoa_id: int, candidatura_id: int}> $para by "chave"
     */
    public function colocarVarios(string $modelo, string $programaId, int $campanhaId, array $para): void
    {
        $modeloId = $this->modelos->id($programaId, $modelo, $campanhaId); // Also with nobody to write to: a missing text is noticed now.
        $agora = $this->agora();
        foreach (array_chunk($para, 200, true) as $parte) {
            $valores = [];
            foreach ($parte as $chave => $p) {
                array_push($valores, $chave, $modeloId, $p['pessoa_id'], $campanhaId, $p['candidatura_id'], $agora, $agora);
            }
            $this->banco->executar(
                'INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, campanha_id, candidatura_id, estado, enviar_apos, criado_em) VALUES ' . implode(', ', array_fill(0, count($parte), "(?, ?, ?, ?, ?, 'pendente', ?, ?)"))
                . ' ON DUPLICATE KEY UPDATE chave = chave',
                $valores
            );
        }
    }

    /** Is an e-mail of this kind, about this campaign, still waiting to go to this person? */
    public function temPendente(string $modelo, int $pessoaId, int $campanhaId): bool
    {
        return $this->banco->valor(
            "SELECT 1 FROM voluntario_email e JOIN voluntario_email_modelo m USING (modelo_id) WHERE m.codigo = ? AND e.pessoa_id = ? AND e.campanha_id = ? AND e.estado = 'pendente' LIMIT 1",
            [$modelo, $pessoaId, $campanhaId]
        ) !== null;
    }

    /** @return array<string, int> state => how many, for the command to show */
    public function contagem(): array
    {
        $linhas = array_column($this->banco->linhas('SELECT estado, COUNT(*) AS quantos FROM voluntario_email GROUP BY estado'), 'quantos', 'estado');
        return array_map(static fn(string $e) => (int) ($linhas[$e] ?? 0), array_combine(self::ESTADOS, self::ESTADOS));
    }

    /** Since when the oldest waiting message should have gone; null when none is due. The sending command runs every few minutes, so an old date means it stopped. */
    public function atrasadoDesde(): ?string
    {
        return $this->banco->valor("SELECT MIN(enviar_apos) FROM voluntario_email WHERE estado = 'pendente' AND enviar_apos <= ?", [$this->agora()]);
    }

    /**
     * Sends what is due, oldest first.
     *
     * @param callable(float): void $dormir waits this many seconds
     * @return array<string, int>|null state => how many went to it now; null when another run is still sending
     */
    public function enviar(Carteiro $carteiro, int $maximo, int $porMinuto, callable $dormir): ?array
    {
        if ($maximo < 1 || $porMinuto < 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O máximo e o número por minuto precisam ser 1 ou mais.');
        }
        if ((int) $this->banco->valor('SELECT GET_LOCK(?, 0)', [self::TRAVA]) !== 1) {
            return null;
        }
        try {
            // Nobody else is sending, so whatever is "enviando" is from a run that died.
            $contagem = array_fill_keys(self::ESTADOS, 0);
            $contagem['incerto'] += $this->banco->executar("UPDATE voluntario_email SET estado = 'incerto', erro = 'interrompido' WHERE estado = 'enviando'");
            $vencidas = $this->banco->coluna("SELECT email_fila_id FROM voluntario_email WHERE estado = 'pendente' AND enviar_apos <= ? ORDER BY enviar_apos, email_fila_id LIMIT $maximo", [$this->agora()]);
            $recusasSeguidas = 0;
            $foiAoServidor = false;
            foreach ($vencidas as $id) {
                if ($foiAoServidor) {
                    $dormir(60 / $porMinuto);
                }
                [$estado, $entrega] = $this->enviarUma((int) $id, $carteiro);
                $foiAoServidor = $entrega !== null;
                $contagem[$estado]++;
                $recusasSeguidas = $entrega === Entrega::RECUSADA ? $recusasSeguidas + 1 : 0;
                if ($recusasSeguidas === self::DESISTIR_APOS) {
                    break;
                }
            }
            return $contagem;
        } finally {
            $this->banco->valor('SELECT RELEASE_LOCK(?)', [self::TRAVA]);
        }
    }

    /** @return array{0: string, 1: Entrega|null} the state it ended in, and what the relay said, if it was asked */
    private function enviarUma(int $id, Carteiro $carteiro): array
    {
        $linha = $this->banco->linha('SELECT * FROM voluntario_email WHERE email_fila_id = ?', [$id]);
        if ($linha === null || $this->banco->executar("UPDATE voluntario_email SET estado = 'enviando', tentativas = tentativas + 1 WHERE email_fila_id = ? AND estado = 'pendente'", [$id]) !== 1) {
            return ['cancelado', null]; // Erased with the person, or cancelled, in the meantime.
        }
        $tentativa = (int) $linha['tentativas'] + 1;
        try {
            $mensagem = $this->mensagens->montar($linha);
        } catch (Recusado $e) {
            return [$this->guardar($id, 'falhou', $e->motivo), null];
        }
        if (is_string($mensagem)) {
            return [$this->guardar($id, $mensagem === Mensagens::NAO_PERMITIDO ? 'bloqueado' : 'cancelado', $mensagem), null];
        }
        $entrega = $carteiro->entregar($mensagem['para'], $mensagem['assunto'], $mensagem['corpo'], $mensagem['remetente']);
        if ($entrega === Entrega::RECUSADA || $entrega === Entrega::ENDERECO_RECUSADO) {
            $this->mensagens->desfazer($mensagem); // Nobody received the link in it.
        }
        $estado = match ($entrega) {
            Entrega::ACEITA => $this->guardar($id, 'enviado', null),
            Entrega::INCERTA => $this->guardar($id, 'incerto', 'sem_resposta'),
            Entrega::ENDERECO_RECUSADO => $this->guardar($id, 'falhou', 'endereco_recusado'),
            Entrega::RECUSADA => isset(self::ESPERAS[$tentativa - 1])
                ? $this->guardar($id, 'pendente', 'recusado', self::ESPERAS[$tentativa - 1])
                : $this->guardar($id, 'falhou', 'recusado'),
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

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
