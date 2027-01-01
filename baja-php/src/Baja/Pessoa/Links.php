<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Rbac\Clock;
use Baja\Voluntario\Campanhas;
use DateTimeImmutable;

/**
 * One-time personal links (table pessoa_link, BAJAAPP-119).
 *
 * The link proves that whoever opened it reads the mailbox it was sent to.
 * The random part exists only in the e-mail: here there is only its SHA-256,
 * so a stolen database opens nothing.
 *
 * AN INVITATION'S LINK works while its campaign receives sign-ups, and for 30
 * days at least. expira_em has only the 30 days. The campaign is looked at
 * when the link is opened, so a closing date that HR changes counts for the
 * links already sent.
 *
 * Unknown, expired, cancelled and used-by-another are refused with the same
 * words, so a link says nothing about anybody.
 */
final class Links
{
    public const CONVITE = 'convite';
    public const CONTA = 'conta';
    /** HR put them in a round without a sign-up: to complete the registration (Inclusoes). */
    public const INCLUSAO = 'inclusao';
    /** @var array<string, string> purpose => how long it lasts, at least */
    private const VALIDADE = [self::CONVITE => '+30 days', self::CONTA => '+2 days', self::INCLUSAO => '+30 days'];

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * Called only when the e-mail is about to go: the secret is returned once and never stored.
     *
     * @return array{link_id: int, segredo: string, expira_em: DateTimeImmutable}
     */
    public function criar(int $pessoaId, int $emailId, string $finalidade, ?int $campanhaId): array
    {
        $segredo = self::novoSegredo();
        $agora = $this->relogio->now();
        $expira = $agora->modify(self::VALIDADE[$finalidade]);
        $id = $this->banco->inserir('pessoa_link', [
            'token_hash' => self::marca($segredo), 'finalidade' => $finalidade, 'pessoa_id' => $pessoaId, 'email_id' => $emailId, 'campanha_id' => $campanhaId,
            'expira_em' => $expira->format('Y-m-d H:i:s'), 'criado_em' => $agora->format('Y-m-d H:i:s'),
        ]);
        return ['link_id' => $id, 'segredo' => $segredo, 'expira_em' => $expira];
    }

    /**
     * The link's row, whatever its state, or null.
     *
     * @return array<string, mixed>|null
     */
    public function ler(#[\SensitiveParameter] string $segredo, bool $travar = false): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $segredo) !== 1) {
            return null;
        }
        return $this->banco->linha('SELECT * FROM pessoa_link WHERE token_hash = ?' . ($travar ? ' FOR UPDATE' : ''), [self::marca($segredo)]);
    }

    /** Can this link still connect an account? */
    public function vale(array $link): bool
    {
        return $link['usado_em'] === null && $link['cancelado_em'] === null && ($link['expira_em'] > $this->agora() || $this->convidaAinda($link));
    }

    private function convidaAinda(array $link): bool
    {
        return $link['finalidade'] === self::CONVITE && Campanhas::recebendo($this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ?', [$link['campanha_id']]), $this->relogio->now());
    }

    /** For the daily clean-up: the ones made before that, and that open nothing any more. @return int how many */
    public function apagarVencidos(string $antesDe): int
    {
        $ids = array_column(array_filter(
            $this->banco->linhas('SELECT * FROM pessoa_link WHERE criado_em < ? AND expira_em < ?', [$antesDe, $this->agora()]),
            fn(array $link): bool => !$this->vale($link)
        ), 'link_id');
        foreach (array_chunk($ids, 500) as $parte) {
            $this->banco->executar('DELETE FROM pessoa_link WHERE link_id IN (' . Banco::marcas($parte) . ')', $parte);
        }
        return count($ids);
    }

    public function marcarUsado(int $linkId, int $forumUserId): void
    {
        $this->banco->executar('UPDATE pessoa_link SET usado_em = ?, usado_por_conta = ? WHERE link_id = ?', [$this->agora(), $forumUserId, $linkId]);
    }

    public function cancelar(int $linkId): void
    {
        $this->banco->executar('UPDATE pessoa_link SET cancelado_em = ? WHERE link_id = ? AND usado_em IS NULL AND cancelado_em IS NULL', [$this->agora(), $linkId]);
    }

    /** The ones of one purpose. @param int[] $registros every record of the person */
    public function cancelarDe(array $registros, string $finalidade): int
    {
        return $this->banco->executar(
            'UPDATE pessoa_link SET cancelado_em = ? WHERE finalidade = ? AND usado_em IS NULL AND cancelado_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ')',
            [$this->agora(), $finalidade, ...$registros]
        );
    }

    /** @param int[] $registros every record of the person */
    public function cancelarTodos(array $registros): int
    {
        return $this->banco->executar(
            'UPDATE pessoa_link SET cancelado_em = ? WHERE usado_em IS NULL AND cancelado_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ')',
            [$this->agora(), ...$registros]
        );
    }

    /** Did this account open it, and does that still count? See ConfirmacaoUniao. */
    public function abertoPor(array $link, int $forumUserId): bool
    {
        return $link['usado_por_conta'] !== null && (int) $link['usado_por_conta'] === $forumUserId && $link['cancelado_em'] === null;
    }

    /** That somebody opened a link sent to these records proves nothing any more. @param int[] $registros */
    public function esquecerProvas(array $registros): void
    {
        $this->banco->executar('UPDATE pessoa_link SET cancelado_em = ? WHERE usado_em IS NOT NULL AND cancelado_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$this->agora(), ...$registros]);
    }

    /** 43 characters that nobody can guess. */
    public static function novoSegredo(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** What we keep of a secret. */
    public static function marca(#[\SensitiveParameter] string $segredo): string
    {
        return hash('sha256', $segredo);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
