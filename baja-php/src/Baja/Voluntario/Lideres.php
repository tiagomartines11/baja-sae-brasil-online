<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\ContasForum;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * Who leads each activity of a round (BAJAAPP-119). Leading gives the role
 * activity_leader on that activity: its demand, and who is allocated there and
 * below. It ends with the round.
 *
 * APPOINTING creates the judge-area login of somebody who has none. This is
 * the one place where a volunteer gets one, and it is a person of HR deciding.
 * It needs role.grant and voluntario.approve, which "RH de voluntários" has.
 */
final class Lideres
{
    private const PAPEL = 'activity_leader';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private AcessoPessoa $acesso, private ContasForum $forum)
    {
    }

    /**
     * @return array<int, list<array{pessoa_id: int, nome: string, tem_acesso: bool}>> by atividade_id, only activities with a leader. tem_acesso: false when the
     *         person has no forum account connected, or the role was taken away on the users' page
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $lideres = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT l.atividade_id, p.pessoa_id, p.nome, EXISTS (SELECT 1 FROM user_role g JOIN role r USING (role_id) JOIN pessoa q ON q.user_id = g.user_id JOIN dono e ON e.pessoa_id = q.pessoa_id
                WHERE e.raiz = d.raiz AND r.code = ? AND g.scope_type = 'atividade' AND g.scope_id = CAST(l.atividade_id AS CHAR) AND g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > ?)) AS tem_acesso
             FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id) JOIN dono d ON d.pessoa_id = l.pessoa_id JOIN pessoa p ON p.pessoa_id = d.raiz
             WHERE a.rodada_id = ? GROUP BY l.atividade_id, p.pessoa_id, p.nome, d.raiz ORDER BY a.ordem, l.atividade_id, p.nome, p.pessoa_id",
            [self::PAPEL, $agora, $rodadaId]
        ) as $l) {
            $lideres[(int) $l['atividade_id']][] = ['pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'tem_acesso' => (bool) $l['tem_acesso']];
        }
        return $lideres;
    }

    /**
     * @return bool did they get access? False when they have no forum account connected yet: appoint them again when they do
     * @throws Recusado SEM_PERMISSAO
     */
    public function nomear(int $atividadeId, int $pessoaId, User $autor): bool
    {
        $rodadaId = $this->rodadaDa($atividadeId);
        return $this->banco->transacao(function () use ($rodadaId, $atividadeId, $pessoaId, $autor): bool {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
            $registros = $this->pessoas->travar($pessoaId);
            if ($this->banco->valor('SELECT 1 FROM voluntario_atividade_lider WHERE atividade_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$atividadeId, ...$registros]) === null) {
                $this->banco->inserir('voluntario_atividade_lider', ['atividade_id' => $atividadeId, 'pessoa_id' => $registros[0], 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
            }
            $userId = $this->login($registros) ?? $this->criarLogin($registros);
            if ($userId === null) {
                return false;
            }
            if ($this->papeis($atividadeId, $userId) === []) {
                $this->pelasRegras(static fn() => Authorization::services()->granting->grant((int) $autor->getUserId(), $userId, self::PAPEL, ScopeNode::atividade($atividadeId)));
            }
            return true;
        });
    }

    /** Takes the lead and the access away. Their login stays. */
    public function tirar(int $atividadeId, int $pessoaId, User $autor): void
    {
        $rodadaId = $this->rodadaDa($atividadeId);
        $this->banco->transacao(function () use ($rodadaId, $atividadeId, $pessoaId, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $registros = $this->pessoas->travar($pessoaId);
            $this->banco->executar('DELETE FROM voluntario_atividade_lider WHERE atividade_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$atividadeId, ...$registros]);
            $userId = $this->login($registros);
            foreach ($userId === null ? [] : $this->papeis($atividadeId, $userId) as $grantId) {
                $this->pelasRegras(static fn() => Authorization::services()->granting->revoke((int) $autor->getUserId(), $grantId));
            }
        });
    }

    private function rodadaDa(int $atividadeId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_atividade WHERE atividade_id = ?', [$atividadeId]);
    }

    /** The person's judge-area login, on whichever of their records. */
    private function login(array $registros): ?int
    {
        $id = $this->banco->valor('SELECT user_id FROM pessoa WHERE user_id IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros);
        return $id === null ? null : (int) $id;
    }

    /** The login of the forum account they are connected to, created if there is none. Null: no account connected. */
    private function criarLogin(array $registros): ?int
    {
        $contaId = $this->pessoas->contaForum($registros[0]);
        $conta = $contaId === null ? null : $this->forum->buscar($contaId);
        if ($conta === null) {
            return null;
        }
        // Compared again in PHP: for MySQL, "jose" and "josé" are the same username.
        $iguais = array_values(array_filter(
            $this->banco->linhas('SELECT u.user_id, u.username, p.pessoa_id FROM user u LEFT JOIN pessoa p ON p.user_id = u.user_id WHERE u.username = ?', [$conta->usuario]),
            static fn(array $u) => mb_strtolower((string) $u['username']) === mb_strtolower($conta->usuario)
        ));
        if (($iguais[0]['pessoa_id'] ?? null) !== null) {
            throw new Recusado(Recusado::CONTA_EM_USO, 'O login desta conta do fórum está ligado ao cadastro de outra pessoa. Resolva isso antes.');
        }
        $userId = $iguais === [] ? $this->banco->inserir('user', ['username' => $conta->usuario]) : (int) $iguais[0]['user_id'];
        $this->banco->executar('UPDATE pessoa SET user_id = ? WHERE forum_user_id = ?', [$userId, $contaId]);
        return $userId;
    }

    /** @return int[] the active grants of this role to this user on this activity */
    private function papeis(int $atividadeId, int $userId): array
    {
        $rbac = Authorization::services();
        $dali = $rbac->grants->activeOnNode(ScopeNode::atividade($atividadeId), $this->relogio->now(), $rbac->roles->byCode(self::PAPEL)?->id);
        return array_values(array_map(static fn($g) => $g->id, array_filter($dali, static fn($g) => $g->userId === $userId)));
    }

    private function pelasRegras(callable $acao): void
    {
        try {
            $acao();
        } catch (GrantRefused) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode dar ou tirar o papel de líder nesta atividade.');
        }
    }
}
