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
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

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

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private AcessoPessoa $acesso, private ContasForum $forum, private Registro $registro)
    {
    }

    /**
     * @return array<int, list<array{pessoa_id: int, nome: string, tem_acesso: bool, motivo: ?string}>> by atividade_id, only activities with a leader. motivo: why they have no access, null when they do:
     *         sem_conta    no forum account is connected to them. They have to sign in once, and then HR appoints them again
     *         sem_papel    they have an account, and never got the role: they connected it after being appointed. Appoint them again
     *         tirado       somebody took the role away on the users' page. Appointing them again gives it back
     *         terminou     it ended by itself, with the round
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $lideres = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT l.atividade_id, p.pessoa_id, p.nome, MAX(q.user_id IS NOT NULL OR q.forum_user_id IS NOT NULL) AS conta,
                MAX(g.grant_id IS NOT NULL AND g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > ?)) AS vale, COALESCE(MAX(g.revoked_at IS NULL AND g.valid_until <= ?), 0) AS terminou, COUNT(g.grant_id) AS teve
             FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id) JOIN dono d ON d.pessoa_id = l.pessoa_id JOIN pessoa p ON p.pessoa_id = d.raiz
             JOIN dono e ON e.raiz = d.raiz JOIN pessoa q ON q.pessoa_id = e.pessoa_id
             LEFT JOIN user_role g ON g.user_id = q.user_id AND g.role_id = (SELECT role_id FROM role WHERE code = ?) AND g.scope_type = 'atividade' AND g.scope_id = CAST(l.atividade_id AS CHAR)
             WHERE a.rodada_id = ? GROUP BY l.atividade_id, p.pessoa_id, p.nome, a.ordem ORDER BY a.ordem, l.atividade_id, p.nome, p.pessoa_id",
            [$agora, $agora, self::PAPEL, $rodadaId]
        ) as $l) {
            $motivo = match (true) {
                (bool) $l['vale'] => null,
                (bool) $l['terminou'] => 'terminou',
                (bool) $l['teve'] => 'tirado',
                default => $l['conta'] ? 'sem_papel' : 'sem_conta',
            };
            $lideres[(int) $l['atividade_id']][] = ['pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'tem_acesso' => $motivo === null, 'motivo' => $motivo];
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
            $userId = $this->registro->mudanca(Assunto::LIDER, [$atividadeId, $registros[0]], Quem::usuario($autor->getUserId()), function () use ($atividadeId, $registros): ?int {
                if ($this->ondeLidera($atividadeId, $registros) === []) {
                    $this->banco->inserir('voluntario_atividade_lider', ['atividade_id' => $atividadeId, 'pessoa_id' => $registros[0], 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
                }
                return $this->login($registros) ?? $this->criarLogin($registros);
            });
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
            foreach ($this->ondeLidera($atividadeId, $registros) as $registro) {
                $this->registro->mudanca(Assunto::LIDER, [$atividadeId, $registro], Quem::usuario($autor->getUserId()), fn() => $this->banco->executar('DELETE FROM voluntario_atividade_lider WHERE atividade_id = ? AND pessoa_id = ?', [$atividadeId, $registro]));
            }
            $userId = $this->login($registros);
            foreach ($userId === null ? [] : $this->papeis($atividadeId, $userId) as $grantId) {
                $this->pelasRegras(static fn() => Authorization::services()->granting->revoke((int) $autor->getUserId(), $grantId));
            }
        });
    }

    /** @return int[] which of the person's records lead this activity: one, unless two that did were joined */
    private function ondeLidera(int $atividadeId, array $registros): array
    {
        return $this->banco->coluna('SELECT pessoa_id FROM voluntario_atividade_lider WHERE atividade_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$atividadeId, ...$registros]);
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
