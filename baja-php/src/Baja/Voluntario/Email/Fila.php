<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Rbac\Clock;

/**
 * The queue of volunteer e-mails (table voluntario_email, BAJAAPP-119).
 *
 * Pages and commands only put messages in the queue. One service takes them
 * out within seconds (Despacho, Expedidor), as many a minute as the relay
 * accepts.
 *
 * WHO GOES FIRST. Each time, the most urgent one that is due: 300 invitations
 * in the queue make nobody else wait.
 *
 *     1  somebody is in front of the page, waiting for this link
 *     2  what cannot wait: where to work changed, a call from the waitlist, a late inclusion, an address that was corrected
 *     3  results and confirmations
 *     4  invitations and reminders
 *
 * NEVER TWICE. Two rules do it:
 *   - "chave" says what the message is ("convite:12:345"). A second one with
 *     the same key is not added.
 *   - a row is marked "enviando", and saved, BEFORE it goes to the relay. If
 *     the program dies there, nobody knows whether it went, so the row
 *     becomes "incerto" and is not tried again by itself (Despacho).
 *
 *     pendente -> enviando -> enviado
 *                          -> pendente, later (the relay refused it, or the day's limit was reached: see Despacho)
 *                          -> falhou      (refused too many times, or no such address)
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
    public const ESPERANDO_LINK = 1;
    public const URGENTE = 2;
    public const NORMAL = 3;
    public const SEM_PRESSA = 4;
    /** Of each template; the others are NORMAL. A call from the waitlist uses the text of a result, so it says that it is urgent. */
    private const PRIORIDADES = [
        Modelos::LINK_CONTA => self::ESPERANDO_LINK, Modelos::CONFIRMAR_EMAIL => self::ESPERANDO_LINK,
        Modelos::ALOCACAO => self::URGENTE, Modelos::INCLUSAO => self::URGENTE, Modelos::EMAIL_CORRIGIDO => self::URGENTE,
        Modelos::CONVITE => self::SEM_PRESSA, Modelos::LEMBRETE => self::SEM_PRESSA,
    ];
    /** Seconds before it goes. HR often corrects a place right after telling somebody: then only the second message goes (Mensagens). */
    private const ANTES_DE_IR = [Modelos::ALOCACAO => 30];

    public function __construct(private Banco $banco, private Clock $relogio, private Modelos $modelos)
    {
    }

    /**
     * @param string $chave what makes it the same message
     * @param array{email_id?: ?int, campanha_id?: ?int, candidatura_id?: ?int, pendente_id?: ?int, prioridade?: int, esperar?: int} $mais email_id: this address and not the person's main one; pendente_id: one that they did not prove yet (EmailsPessoa); prioridade: when it is not its template's; esperar: seconds before it goes, when they are not its template's
     * @return bool false when this message was already in the queue, sent or not
     */
    public function colocar(string $chave, string $modelo, string $programaId, int $pessoaId, array $mais = []): bool
    {
        // They had left when its turn came, and now they are back: it was never sent.
        $this->banco->executar("DELETE FROM voluntario_email WHERE chave = ? AND estado = 'cancelado' AND erro = ?", [$chave, Mensagens::DESISTIU]);
        return $this->banco->executar(
            'INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, email_id, campanha_id, candidatura_id, pendente_id, estado, prioridade, enviar_apos, criado_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE chave = chave',
            [
                $chave, $this->modelos->id($programaId, $modelo, $mais['campanha_id'] ?? null), $pessoaId, $mais['email_id'] ?? null, $mais['campanha_id'] ?? null, $mais['candidatura_id'] ?? null, $mais['pendente_id'] ?? null,
                'pendente', $mais['prioridade'] ?? self::prioridade($modelo), $this->daquiA($mais['esperar'] ?? self::ANTES_DE_IR[$modelo] ?? 0), $this->agora(),
            ]
        ) === 1;
    }

    /**
     * The same message to many people, about one campaign.
     *
     * @param array<string, array{pessoa_id: int, candidatura_id: int}> $para by "chave"
     * @param int|null $prioridade when it is not its template's
     */
    public function colocarVarios(string $modelo, string $programaId, int $campanhaId, array $para, ?int $prioridade = null): void
    {
        $modeloId = $this->modelos->id($programaId, $modelo, $campanhaId); // Also with nobody to write to: a missing text is noticed now.
        [$prioridade, $enviarApos, $agora] = [$prioridade ?? self::prioridade($modelo), $this->daquiA(self::ANTES_DE_IR[$modelo] ?? 0), $this->agora()];
        foreach (array_chunk($para, 200, true) as $parte) {
            $valores = [];
            foreach ($parte as $chave => $p) {
                array_push($valores, $chave, $modeloId, $p['pessoa_id'], $campanhaId, $p['candidatura_id'], $prioridade, $enviarApos, $agora);
            }
            $this->banco->executar(
                'INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, campanha_id, candidatura_id, estado, prioridade, enviar_apos, criado_em) VALUES ' . implode(', ', array_fill(0, count($parte), "(?, ?, ?, ?, ?, 'pendente', ?, ?, ?)"))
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

    /**
     * What became of the newest e-mail of this kind to each of them.
     *
     * @param int[] $candidaturaIds
     * @return array<int, array{estado: string, erro: ?string, enviado_em: ?string}> candidatura_id => see ESTADOS; whoever was never sent one is not here
     */
    public function ultimos(string $modelo, array $candidaturaIds): array
    {
        if ($candidaturaIds === []) {
            return [];
        }
        return array_column($this->banco->linhas(
            'SELECT candidatura_id, e.estado, e.erro, e.enviado_em FROM voluntario_email e WHERE e.email_fila_id IN (
                SELECT MAX(u.email_fila_id) FROM voluntario_email u JOIN voluntario_email_modelo m USING (modelo_id) WHERE m.codigo = ? AND u.candidatura_id IN (' . Banco::marcas($candidaturaIds) . ') GROUP BY u.candidatura_id
             )',
            [$modelo, ...$candidaturaIds]
        ), null, 'candidatura_id');
    }

    /** What was never tried and waits for its moment may go now. For tests and robots: nobody corrects anything there. */
    public function semEspera(): void
    {
        $this->banco->executar("UPDATE voluntario_email SET enviar_apos = ? WHERE estado = 'pendente' AND tentativas = 0 AND enviar_apos > ?", [$this->agora(), $this->agora()]);
    }

    /** @return array<string, int> state => how many, for the command to show */
    public function contagem(): array
    {
        $linhas = array_column($this->banco->linhas('SELECT estado, COUNT(*) AS quantos FROM voluntario_email GROUP BY estado'), 'quantos', 'estado');
        return array_map(static fn(string $e) => (int) ($linhas[$e] ?? 0), array_combine(self::ESTADOS, self::ESTADOS));
    }

    private static function prioridade(string $modelo): int
    {
        return self::PRIORIDADES[$modelo] ?? self::NORMAL;
    }

    private function agora(): string
    {
        return $this->daquiA(0);
    }

    private function daquiA(int $segundos): string
    {
        return $this->relogio->now()->modify("+$segundos seconds")->format('Y-m-d H:i:s');
    }
}
