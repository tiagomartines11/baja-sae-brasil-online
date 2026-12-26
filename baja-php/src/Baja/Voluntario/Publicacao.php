<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * Publishing the result of a round (BAJAAPP-119). Before it, the people of
 * the round read "Inscrito", and have no items and no reminders. Done once,
 * and there is no way back: people will have read it. Who is called from the
 * waitlist later sees it at once.
 */
final class Publicacao
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * @throws Recusado SEM_PERMISSAO without voluntario.approve; ESTADO when it was already published, or when nobody has a place yet
     */
    public function publicar(int $rodadaId, User $autor): void
    {
        $this->banco->transacao(function () use ($rodadaId, $autor): void {
            $r = $this->banco->linha(
                'SELECT r.resultado_publicado_em, c.programa_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = ? FOR UPDATE',
                [$rodadaId]
            );
            if ($r === null || !Authorization::can($autor, Permission::VOLUNTARIO_APPROVE, ScopeNode::programa((string) $r['programa_id']))) {
                throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode publicar o resultado desta rodada, ou ela não existe.');
            }
            if ($r['resultado_publicado_em'] !== null) {
                throw new Recusado(Recusado::ESTADO, 'O resultado desta rodada já foi publicado.');
            }
            $comLugar = array_column(EstadoCandidatura::COM_LUGAR, 'value');
            if ($this->banco->valor('SELECT 1 FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($comLugar) . ') LIMIT 1', [$rodadaId, ...$comLugar]) === null) {
                // By mistake, this would tell everybody that they are on the waitlist.
                throw new Recusado(Recusado::ESTADO, 'Ninguém foi selecionado nesta rodada ainda, então não há resultado para publicar.');
            }
            $this->banco->executar('UPDATE voluntario_rodada SET resultado_publicado_em = ?, resultado_publicado_por = ? WHERE rodada_id = ?', [$this->relogio->now()->format('Y-m-d H:i:s'), $autor->getUserId(), $rodadaId]);
        });
    }

    /**
     * What publishing would do, for HR to read before pressing the button.
     *
     * @return array{selecionados: int, lista_de_espera: int, nao_elegiveis: int, recusados: int, sem_resultado: int, impede: ?string}
     *         sem_resultado: signed up after the selection, or never went through one. They will be on the waitlist. impede: why it cannot be published now, in words
     */
    public function previa(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** @return array{em: string, por: ?string}|null when, and the username of who did it; null: not yet */
    public function quando(int $rodadaId): ?array
    {
        return $this->banco->linha(
            'SELECT r.resultado_publicado_em AS em, u.username AS por FROM voluntario_rodada r LEFT JOIN user u ON u.user_id = r.resultado_publicado_por WHERE r.rodada_id = ? AND r.resultado_publicado_em IS NOT NULL',
            [$rodadaId]
        );
    }
}
