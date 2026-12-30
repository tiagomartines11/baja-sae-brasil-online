<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Contas;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

/**
 * A forum account is on the wrong person's record: takes it off, for good
 * (BAJAAPP-162). Only scripts/pessoa-soltar-conta.php uses it, for a platform
 * administrator.
 *
 * In one transaction:
 *   - the account is taken off, and neither an equal address nor a link
 *     connects it to this record again;
 *   - the addresses it brought go away, and the main one is again the one from
 *     before it;
 *   - the roles that its login got through this person end: leading an
 *     activity (Lideres), and the ones of a place (PapeisAlocacao). Any other
 *     role stays: it did not come from here;
 *   - the sensitive answers (diet) are deleted, also what was kept for the
 *     next event: the wrong person wrote them, or could read them.
 *
 * NOT TOUCHED: what else was written on the record meanwhile, such as the name
 * or the education. Nobody can tell whose each thing is, so the command says
 * to check it with the person.
 */
final class SoltarConta
{
    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private Contas $contas,
        private LoginsJuizes $logins,
        private SigilosasGuardadas $guardadas,
        private SigilosasPorLugar $sigilosas,
        private Registro $registro,
    ) {
    }

    /**
     * To simulate, call it inside a transaction and undo that one.
     *
     * @return array{conta: int, papeis: list<array{papel: string, onde: string, login: string}>, emails: int, tem_email: bool, respostas: int, guardadas: bool}
     *         emails: addresses taken away. tem_email: is there one left, to send the right person a link? respostas: sensitive answers deleted. guardadas: was something kept for the next event?
     * @throws Recusado SEM_PERMISSAO. NAO_EXISTE no account. VALOR_INVALIDO the reason
     */
    public function soltar(int $pessoaId, string $motivo, User $autor): array
    {
        if (!Authorization::can($autor, Permission::ROLE_MANAGE, ScopeNode::platform())) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Só quem administra a plataforma pode tirar a conta de um cadastro.');
        }
        return $this->banco->transacao(function () use ($pessoaId, $motivo, $autor): array {
            $registros = $this->pessoas->travar($pessoaId);
            $papeis = $this->papeis($registros);
            $guardadas = $this->guardadas->tem($registros[0]);
            [$conta, $emails, $respostas] = $this->registro->pessoa($registros[0], Quem::usuario($autor->getUserId()), function () use ($registros, $motivo, $autor): array {
                $conta = $this->contas->soltarDeVez($registros, $motivo, (int) $autor->getUserId());
                $this->guardadas->apagar($registros[0]);
                return [$conta, $this->tirarEmails($registros, $conta), $this->sigilosas->apagarDaPessoa($registros)];
            });
            try {
                Authorization::services()->granting->revokeMany((int) $autor->getUserId(), array_column($papeis, 'grant_id'));
            } catch (GrantRefused) {
                throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode tirar um dos papéis que esta conta recebeu.');
            }
            return [
                'conta' => $conta, 'papeis' => array_map(static fn(array $p) => array_diff_key($p, ['grant_id' => 0]), $papeis), 'emails' => $emails,
                'tem_email' => $this->pessoas->emailPrincipal($registros[0]) !== null, 'respostas' => $respostas, 'guardadas' => $guardadas,
            ];
        });
    }

    /** What came from this person, and is still in force. A leader's from before the grant was kept in the row is found by the login. */
    private function papeis(array $registros): array
    {
        $em = Banco::marcas($registros);
        $logins = $this->logins->todos($registros) ?: [0];
        return array_map(static fn(array $l) => ['grant_id' => (int) $l['grant_id']] + $l, $this->banco->linhas(
            "SELECT g.grant_id, r.name AS papel, COALESCE(CONCAT(COALESCE(a.nome, k.nome), ' (atividade ', a.atividade_id, ')'), CONCAT(g.scope_type, ' ', g.scope_id)) AS onde, u.username AS login
             FROM user_role g JOIN role r USING (role_id) JOIN user u ON u.user_id = g.user_id
             LEFT JOIN voluntario_atividade a ON g.scope_type = 'atividade' AND g.scope_id = CAST(a.atividade_id AS CHAR) LEFT JOIN atividade_catalogo k ON k.atividade_catalogo_id = a.atividade_catalogo_id
             WHERE g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > ?) AND (
                 g.grant_id IN (SELECT l.grant_id FROM voluntario_atividade_lider l WHERE l.grant_id IS NOT NULL AND l.pessoa_id IN ($em))
                 OR g.grant_id IN (SELECT x.grant_id FROM voluntario_papel_dado x JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ($em))
                 OR (r.code = ? AND g.user_id IN (" . Banco::marcas($logins) . ") AND a.atividade_id IN (SELECT l.atividade_id FROM voluntario_atividade_lider l WHERE l.pessoa_id IN ($em)))
             ) ORDER BY g.grant_id",
            [$this->relogio->now()->format('Y-m-d H:i:s'), ...$registros, ...$registros, Lideres::PAPEL, ...$logins, ...$registros]
        ));
    }

    /** @return int how many went away */
    private function tirarEmails(array $registros, int $conta): int
    {
        $em = Banco::marcas($registros);
        $this->banco->executar("DELETE FROM pessoa_email_pendente WHERE pessoa_id IN ($em)", $registros);
        $quantos = $this->banco->executar("DELETE FROM pessoa_email WHERE trazido_por_conta = ? AND pessoa_id IN ($em)", [$conta, ...$registros]);
        // Whoever proved the others is not this person.
        $this->banco->executar("UPDATE pessoa_email SET confirmado_em = NULL WHERE pessoa_id IN ($em)", $registros);
        // The last connection of this account says which one was the main one before it. Without that, the oldest.
        $principal = $this->banco->valor(
            "SELECT e.email FROM pessoa_email e WHERE e.pessoa_id IN ($em) ORDER BY e.email_id <=> (
                 SELECT m.email_antes_id FROM pessoa_conta_mudanca m WHERE m.acao = 'conectada' AND m.forum_user_id = ? AND m.pessoa_id IN ($em) ORDER BY m.mudanca_id DESC LIMIT 1
             ) DESC, e.email_id LIMIT 1",
            [...$registros, $conta, ...$registros]
        );
        if ($principal !== null) {
            $this->pessoas->tornarPrincipal($registros[0], $principal);
        }
        return $quantos;
    }
}
