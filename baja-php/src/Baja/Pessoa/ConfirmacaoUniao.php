<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Clock;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Programas;

/**
 * Before two records become one, the person confirms it (BAJAAPP-162).
 *
 * WHY. After joining, whoever uses the forum account of one record reads the
 * other one too. HR says that they are the same person, and the person shows
 * that they read the mailbox of the record their account did not have:
 *
 *     quem()    which account that is, and which record is new to it
 *     provou()  did that account already open a link we sent to that record,
 *               or prove the same address in another way?
 *     pedir()   not yet: HR's decision is kept on the pair, and a link goes
 *     espera()  what HR reads about a pair that waits
 *
 * Duplicatas joins them: when HR decides and it is already proved, or when
 * the person opens the link of a pair that waits.
 *
 * THE LINK is the one that connects an account (Links::CONTA). It goes to an
 * address that was already on that record, never to one that the account
 * itself brought. Any link the account opened counts, also an invitation.
 *
 * THE PROOF is the row of the used link (pessoa_link.usado_por_conta). It
 * goes with the address, and counts for nothing once that record has another
 * address, or the two were separated.
 */
final class ConfirmacaoUniao
{
    /** Links to one address in 24 hours because of one pair. */
    private const POR_DIA = 3;
    /** Of the queue's key; the number of the pair and the number of the message follow. */
    private const CHAVE = 'link_conta:par:';

    public const SEM_ENDERECO = 'sem_endereco';
    public const NA_FILA = 'na_fila';
    public const ENVIADO = 'enviado';
    public const NAO_FOI = 'nao_foi';
    public const VENCIDO = 'vencido';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Links $links, private Fila $fila, private Programas $programas)
    {
    }

    /**
     * The account that would read something new, and every record that is new to it.
     *
     * @param int[] $ficam every record of the person who stays
     * @param int[] $saem  every record of the one joined to them
     * @return array{conta: int, registros: int[]}|null null: neither has an account, so nobody would
     */
    public function quem(array $ficam, array $saem): ?array
    {
        $fica = $this->pessoas->contaForum($ficam[0]); // With two accounts, this is the one that goes on.
        $sai = $this->pessoas->contaForum($saem[0]);
        return match (true) {
            $fica !== null => ['conta' => $fica, 'registros' => $saem],
            $sai !== null => ['conta' => $sai, 'registros' => $ficam],
            default => null,
        };
    }

    /** Did this account show that it reads a mailbox of this record? @param int[] $registros every record of the person */
    public function provou(int $conta, array $registros): bool
    {
        $dela = $this->pessoas->porConta($conta);
        $suas = $dela === null ? [0] : $this->pessoas->registros($dela);
        [$em, $emSuas] = [Banco::marcas($registros), Banco::marcas($suas)];
        return $this->banco->valor(
            "SELECT 1 FROM pessoa_email e WHERE e.pessoa_id IN ($em) AND NOT (e.trazido_por_conta <=> ?) AND (
                -- it opened a link we sent to this address, and the record has had no other address since
                EXISTS (SELECT 1 FROM pessoa_link l WHERE l.email_id = e.email_id AND l.usado_por_conta = ? AND l.cancelado_em IS NULL
                    AND NOT EXISTS (SELECT 1 FROM pessoa_email novo WHERE novo.pessoa_id IN ($em) AND novo.criado_em > l.usado_em)
                    AND NOT EXISTS (SELECT 1 FROM pessoa_email_correcao c WHERE c.pessoa_id IN ($em) AND c.criado_em > l.usado_em))
                -- or the same address is on its own record, and it proved it there: with a link, or to the forum
                OR EXISTS (SELECT 1 FROM pessoa_email s JOIN pessoa_link l USING (email_id) WHERE s.pessoa_id IN ($emSuas) AND s.email = e.email AND l.usado_por_conta = ? AND l.cancelado_em IS NULL)
                OR EXISTS (SELECT 1 FROM pessoa_email s WHERE s.pessoa_id IN ($emSuas) AND s.email = e.email
                    AND s.confirmado_em >= (SELECT MAX(m.criado_em) FROM pessoa_conta_mudanca m WHERE m.forum_user_id = ? AND m.acao = 'conectada'))
            ) LIMIT 1",
            [...$registros, $conta, $conta, ...$registros, ...$registros, ...$suas, $conta, ...$suas, $conta]
        ) !== null;
    }

    /**
     * Where the link goes: an address of this record that the account did not bring.
     *
     * @param int[] $registros every record of the person
     * @return array{email_id: int, email: string}|null
     */
    public function endereco(int $conta, array $registros): ?array
    {
        return $this->banco->linha(
            'SELECT email_id, email FROM pessoa_email WHERE NOT (trazido_por_conta <=> ?) AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY principal DESC, pessoa_id = ? DESC, email_id LIMIT 1',
            [$conta, ...$registros, $registros[0]]
        );
    }

    /**
     * HR decided, and the person has to confirm. Without an address the pair
     * waits all the same: HR writes one, and then the link goes.
     *
     * @param array{conta: int, registros: int[]} $quem as quem() gave it
     */
    public function pedir(int $par, string $decisao, int $ficaId, array $quem, User $autor): void
    {
        $this->banco->executar(
            'UPDATE pessoa_duplicata SET espera_decisao = ?, espera_fica_id = ?, espera_conta = ?, espera_por = ?, espera_em = ? WHERE duplicata_id = ?',
            [$decisao, $ficaId, $quem['conta'], $autor->getUserId(), $this->agora(), $par]
        );
        if ($this->endereco($quem['conta'], $quem['registros']) !== null) {
            $this->mandar($par, $quem);
        }
    }

    /**
     * @param array{conta: int, registros: int[]} $quem
     * @throws Recusado ESTADO no address, too many today, or HR did not write this e-mail yet
     */
    public function mandar(int $par, array $quem): void
    {
        $email = $this->endereco($quem['conta'], $quem['registros'])
            ?? throw new Recusado(Recusado::ESTADO, 'Este cadastro não tem um e-mail para receber o link. Corrija o e-mail primeiro.');
        $mandados = $this->banco->linhas('SELECT email_id, criado_em FROM voluntario_email WHERE chave LIKE ?', [self::CHAVE . "$par:%"]);
        $desde = $this->relogio->now()->modify('-1 day')->format('Y-m-d H:i:s');
        if (count(array_filter($mandados, static fn(array $m): bool => (int) $m['email_id'] === (int) $email['email_id'] && $m['criado_em'] > $desde)) >= self::POR_DIA) {
            throw new Recusado(Recusado::ESTADO, 'Já mandamos ' . self::POR_DIA . ' links para este e-mail hoje. Tente de novo amanhã.');
        }
        try {
            $this->fila->colocar(self::CHAVE . "$par:" . (count($mandados) + 1), Modelos::LINK_CONTA, $this->programa($quem), $quem['registros'][0], ['email_id' => (int) $email['email_id']]);
        } catch (Recusado $e) {
            throw $e->motivo !== Recusado::NAO_EXISTE ? $e
                : new Recusado(Recusado::ESTADO, 'A pessoa precisa confirmar por um link. Antes, escreva o texto do e-mail “' . Modelos::NOMES[Modelos::LINK_CONTA] . '”, em Preparar.');
        }
    }

    /**
     * For Mensagens, when the message is about to go: the address, if the pair still waits.
     *
     * @return array{email_id: int, email: string}|null|false false: this message is not about a pair. null: it must not go any more
     */
    public function destino(string $chave): array|null|false
    {
        if (!str_starts_with($chave, self::CHAVE)) {
            return false;
        }
        $espera = $this->ler((int) substr($chave, strlen(self::CHAVE)));
        return $espera === null ? null : $this->endereco($espera['conta'], $espera['registros']);
    }

    /**
     * What HR decided about this pair, while the person has not confirmed it
     * and nothing changed: the same two people, and the same account.
     *
     * @return array{par: int, decisao: string, fica: int, conta: int, registros: int[], por: int|null, em: string}|null
     */
    public function ler(int $par): ?array
    {
        $l = $this->banco->linha('SELECT * FROM pessoa_duplicata WHERE duplicata_id = ? AND decisao IS NULL AND espera_conta IS NOT NULL AND espera_fica_id IS NOT NULL', [$par]);
        if ($l === null) {
            return null;
        }
        [$a, $b] = [$this->pessoas->registros((int) $l['pessoa_a_id']), $this->pessoas->registros((int) $l['pessoa_b_id'])];
        [$ficam, $saem] = in_array((int) $l['espera_fica_id'], $a, true) ? [$a, $b] : [$b, $a];
        $quem = $a[0] === $b[0] || !in_array((int) $l['espera_fica_id'], $ficam, true) ? null : $this->quem($ficam, $saem);
        return $quem === null || $quem['conta'] !== (int) $l['espera_conta'] ? null : [
            'par' => $par, 'decisao' => $l['espera_decisao'], 'fica' => $ficam[0], 'por' => $l['espera_por'] === null ? null : (int) $l['espera_por'], 'em' => $l['espera_em'],
        ] + $quem;
    }

    /** The pairs that wait for this account. @return int[] */
    public function pares(int $conta): array
    {
        return array_map(intval(...), $this->banco->coluna('SELECT duplicata_id FROM pessoa_duplicata WHERE decisao IS NULL AND espera_conta = ? ORDER BY duplicata_id', [$conta]));
    }

    /**
     * What HR reads about a pair that waits. Null when it does not.
     *
     * @return array{desde: string, por: string|null, fica: int, pessoa: int, estado: string, email: string|null, vale_ate: string|null, duas_contas: bool}|null
     *         pessoa: whose address gets the link. duas_contas: the link has to be opened with the account of the record that stays
     */
    public function espera(int $par): ?array
    {
        $e = $this->ler($par);
        if ($e === null) {
            return null;
        }
        $email = $this->endereco($e['conta'], $e['registros']);
        $vale = $this->banco->valor(
            'SELECT MAX(expira_em) FROM pessoa_link WHERE finalidade = ? AND usado_em IS NULL AND cancelado_em IS NULL AND expira_em > ? AND pessoa_id IN (' . Banco::marcas($e['registros']) . ')',
            [Links::CONTA, $this->agora(), ...$e['registros']]
        );
        $ultimo = $this->banco->valor('SELECT estado FROM voluntario_email WHERE chave LIKE ? AND criado_em >= ? ORDER BY email_fila_id DESC LIMIT 1', [self::CHAVE . "$par:%", $e['em']]);
        return [
            'desde' => $e['em'], 'por' => $e['por'] === null ? null : $this->banco->valor('SELECT username FROM user WHERE user_id = ?', [$e['por']]),
            'fica' => $e['fica'], 'pessoa' => $e['registros'][0], 'email' => $email['email'] ?? null, 'vale_ate' => $vale,
            'estado' => match (true) {
                $email === null => self::SEM_ENDERECO,
                in_array($ultimo, ['pendente', 'enviando'], true) => self::NA_FILA,
                $vale !== null => self::ENVIADO,
                in_array($ultimo, ['falhou', 'bloqueado', 'cancelado'], true) => self::NAO_FOI,
                default => self::VENCIDO,
            },
            'duas_contas' => $this->pessoas->contaForum($e['registros'][0]) !== null,
        ];
    }

    /** Nobody is waited for any more, and the link HR sent opens nothing. */
    public function desistir(int $par): void
    {
        $espera = $this->ler($par);
        if ($espera !== null) {
            $this->links->cancelarDe($espera['registros'], Links::CONTA);
        }
        $this->banco->executar('UPDATE pessoa_duplicata SET espera_decisao = NULL, espera_fica_id = NULL, espera_conta = NULL, espera_por = NULL, espera_em = NULL WHERE duplicata_id = ?', [$par]);
    }

    /** Whose e-mail texts: the program that keeps the registration of one of them. While neither has one, the only program that keeps any. */
    private function programa(array $quem): string
    {
        $registros = [...$quem['registros'], ...$this->pessoas->registros((int) $this->pessoas->porConta($quem['conta']))];
        $programa = $this->banco->valor('SELECT programa_id FROM voluntario_cadastro WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY cadastro_id LIMIT 1', $registros)
            ?? $this->banco->valor('SELECT IF(COUNT(*) = 1, MIN(programa_id), NULL) FROM voluntario_programa')
            ?? throw new Recusado(Recusado::ESTADO, 'A pessoa precisa confirmar por um link, e nenhum dos dois tem cadastro de voluntário: não dá para saber de que programa é o e-mail.');
        return $this->programas->doCadastro((string) $programa);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
