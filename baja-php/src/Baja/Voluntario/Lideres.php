<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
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
 * APPOINTING creates the judge-area login of somebody who has none
 * (LoginsJuizes): it is a person of HR deciding. It needs role.grant and voluntario.approve, which "RH de voluntários" has.
 */
final class Lideres
{
    public const PAPEL = 'activity_leader';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private AcessoPessoa $acesso, private LoginsJuizes $logins, private Registro $registro)
    {
    }

    /**
     * @return array<int, list<array{pessoa_id: int, nome: string, telefone: ?string, email: ?string, tem_acesso: bool, motivo: ?string}>> by atividade_id, only activities with a leader. email: the main one. motivo: why they have no access, null when they do:
     *         sem_conta    no forum account is connected to them. They have to sign in once, and then HR appoints them again
     *         sem_papel    they have an account, and never got the role: they connected it after being appointed. Appoint them again
     *         tirado       somebody took the role away on the users' page. Appointing them again gives it back
     *         terminou     it ended by itself, with the round
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $lideres = [];
        foreach ($this->banco->linhas(
            // The phone and the e-mail are chosen as in Pessoas::dados() and emailPrincipal(): of any record of the same person.
            Pessoas::DONO . " SELECT l.atividade_id, p.pessoa_id, p.nome, COALESCE(p.telefone, MAX(q.telefone)) AS telefone,
                (SELECT m.email FROM pessoa_email m JOIN dono y ON y.pessoa_id = m.pessoa_id WHERE y.raiz = p.pessoa_id ORDER BY m.principal DESC, m.pessoa_id = p.pessoa_id DESC, m.email_id LIMIT 1) AS email,
                MAX(q.user_id IS NOT NULL OR q.forum_user_id IS NOT NULL) AS conta,
                MAX(g.grant_id IS NOT NULL AND g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > ?)) AS vale, COALESCE(MAX(g.revoked_at IS NULL AND g.valid_until <= ?), 0) AS terminou, COUNT(g.grant_id) AS teve
             FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id) JOIN dono d ON d.pessoa_id = l.pessoa_id JOIN pessoa p ON p.pessoa_id = d.raiz
             JOIN dono e ON e.raiz = d.raiz JOIN pessoa q ON q.pessoa_id = e.pessoa_id
             LEFT JOIN user_role g ON g.user_id = q.user_id AND g.role_id = (SELECT role_id FROM role WHERE code = ?) AND g.scope_type = 'atividade' AND g.scope_id = CAST(l.atividade_id AS CHAR)
             WHERE a.rodada_id = ? GROUP BY l.atividade_id, p.pessoa_id, p.nome, p.telefone, a.ordem ORDER BY a.ordem, l.atividade_id, p.nome, p.pessoa_id",
            [$agora, $agora, self::PAPEL, $rodadaId]
        ) as $l) {
            $motivo = match (true) {
                (bool) $l['vale'] => null,
                (bool) $l['terminou'] => 'terminou',
                (bool) $l['teve'] => 'tirado',
                default => $l['conta'] ? 'sem_papel' : 'sem_conta',
            };
            $lideres[(int) $l['atividade_id']][] = ['pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'telefone' => $l['telefone'], 'email' => $l['email'], 'tem_acesso' => $motivo === null, 'motivo' => $motivo];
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
            return $this->registro->mudanca(Assunto::LIDER, [$atividadeId, $registros[0]], Quem::usuario($autor->getUserId()), function () use ($atividadeId, $registros, $autor): bool {
                if ($this->ondeLidera($atividadeId, $registros) === []) {
                    $this->banco->inserir('voluntario_atividade_lider', ['atividade_id' => $atividadeId, 'pessoa_id' => $registros[0], 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
                }
                $userId = $this->logins->garantir($registros);
                if ($userId === null) {
                    return false;
                }
                // The account may be another one since they were appointed: the role goes with the lead, and there is one.
                $this->tirarPapeis(array_diff($this->papeis($atividadeId, $registros), $this->papeisDe($atividadeId, [$userId])), $autor);
                $grantId = $this->papeisDe($atividadeId, [$userId])[0]
                    ?? $this->pelasRegras(static fn(): int => Authorization::services()->granting->grant((int) $autor->getUserId(), $userId, self::PAPEL, ScopeNode::atividade($atividadeId)));
                $this->banco->executar('UPDATE voluntario_atividade_lider SET grant_id = ? WHERE atividade_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$grantId, $atividadeId, ...$registros]);
                return true;
            });
        });
    }

    /**
     * Takes the lead and the access away. Their login stays.
     *
     * The access that ends is the one the appointment gave, which the row of
     * the leader remembers: also when the person has no account any more.
     */
    public function tirar(int $atividadeId, int $pessoaId, User $autor): void
    {
        $rodadaId = $this->rodadaDa($atividadeId);
        $this->banco->transacao(function () use ($rodadaId, $atividadeId, $pessoaId, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $registros = $this->pessoas->travar($pessoaId);
            $this->tirarPapeis($this->papeis($atividadeId, $registros), $autor); // Before the row that says which.
            foreach ($this->ondeLidera($atividadeId, $registros) as $registro) {
                $this->registro->mudanca(Assunto::LIDER, [$atividadeId, $registro], Quem::usuario($autor->getUserId()), fn() => $this->banco->executar('DELETE FROM voluntario_atividade_lider WHERE atividade_id = ? AND pessoa_id = ?', [$atividadeId, $registro]));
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

    /** @return int[] the active grants of this role on this activity that are this person's: the one the appointment gave, and any other their logins have */
    private function papeis(int $atividadeId, array $registros): array
    {
        $dados = $this->banco->coluna('SELECT grant_id FROM voluntario_atividade_lider WHERE grant_id IS NOT NULL AND atividade_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$atividadeId, ...$registros]);
        return $this->papeisDe($atividadeId, $this->logins->todos($registros), array_map(intval(...), $dados));
    }

    /** @param int[] $userIds @param int[] $grantIds @return int[] the active grants of this role on this activity to these logins, or with these numbers */
    private function papeisDe(int $atividadeId, array $userIds, array $grantIds = []): array
    {
        $rbac = Authorization::services();
        $dali = $rbac->grants->activeOnNode(ScopeNode::atividade($atividadeId), $this->relogio->now(), $rbac->roles->byCode(self::PAPEL)?->id);
        return array_values(array_map(static fn($g) => $g->id, array_filter($dali, static fn($g) => in_array($g->userId, $userIds, true) || in_array($g->id, $grantIds, true))));
    }

    /** @param int[] $grantIds */
    private function tirarPapeis(array $grantIds, User $autor): void
    {
        foreach ($grantIds as $grantId) {
            $this->pelasRegras(static fn() => Authorization::services()->granting->revoke((int) $autor->getUserId(), $grantId));
        }
    }

    private function pelasRegras(callable $acao): mixed
    {
        try {
            return $acao();
        } catch (GrantRefused) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode dar ou tirar o papel de líder nesta atividade.');
        }
    }
}
