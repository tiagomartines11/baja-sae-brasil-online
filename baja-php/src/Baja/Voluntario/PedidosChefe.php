<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Selecao\Regras;

/**
 * "The head judge asked for this person" (BAJAAPP-119). HR writes it down,
 * with who asked and why. It only breaks a tie, where the rules say so, and
 * the rules say how many may count in the round. Needs voluntario.manage.
 */
final class PedidosChefe
{
    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Regras $regras)
    {
    }

    /** @return list<array{pedido_id: int, pessoa_id: int, nome: string, solicitante: string, motivo: string, quem: ?string, quando: string}> the ones that stand, oldest first */
    public function listar(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        return array_map(static fn(array $p) => ['pedido_id' => (int) $p['pedido_id'], 'pessoa_id' => (int) $p['pessoa_id']] + $p, $this->banco->linhas(
            Pessoas::DONO . ' SELECT h.pedido_id, d.raiz AS pessoa_id, p.nome, h.solicitante, h.motivo, u.username AS quem, h.criado_em AS quando FROM voluntario_pedido_chefe h JOIN dono d USING (pessoa_id)
             JOIN pessoa p ON p.pessoa_id = d.raiz LEFT JOIN user u ON u.user_id = h.autor_id WHERE h.rodada_id = ? AND h.retirado_em IS NULL ORDER BY h.pedido_id',
            [$rodadaId]
        ));
    }

    /**
     * @param string $solicitante who asked, in words: "Chefe de Segurança"
     * @return int pedido_id
     * @throws Recusado EM_USO: there is one for this person already. ESTADO: the limit in the rules was reached. NAO_EXISTE: the person did not sign up for the round
     */
    public function registrar(int $rodadaId, int $pessoaId, string $solicitante, string $motivo, User $autor): int
    {
        [$solicitante, $motivo] = [trim($solicitante), trim($motivo)];
        if ($solicitante === '' || mb_strlen($solicitante) > 120 || $motivo === '' || mb_strlen($motivo) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Diga quem pediu, com até 120 caracteres, e por quê, com até 500.');
        }
        return $this->banco->transacao(function () use ($rodadaId, $pessoaId, $solicitante, $motivo, $autor): int {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $registros = $this->pessoas->registros($pessoaId);
            $em = Banco::marcas($registros);
            if ($this->banco->valor("SELECT 1 FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.rodada_id = ? AND i.pessoa_id IN ($em) AND c.estado NOT IN ('desistiu', 'recusado') LIMIT 1", [$rodadaId, ...$registros]) === null) {
                throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não está inscrita nesta rodada.');
            }
            if ($this->banco->valor("SELECT 1 FROM voluntario_pedido_chefe WHERE rodada_id = ? AND pessoa_id IN ($em) AND retirado_em IS NULL LIMIT 1", [$rodadaId, ...$registros]) !== null) {
                throw new Recusado(Recusado::EM_USO, 'Já há um pedido por esta pessoa.');
            }
            $limite = array_column($this->regras->maisNova($rodadaId)['definicao']['desempates'] ?? [], 'limite', 'tipo')['pedido_do_chefe'] ?? null;
            if ($limite !== null && count($this->listar($rodadaId, $autor)) >= $limite) {
                throw new Recusado(Recusado::ESTADO, "As regras desta rodada aceitam $limite pedido(s) de chefes, e já há tantos. Retire um antes.");
            }
            return $this->banco->inserir('voluntario_pedido_chefe', [
                'rodada_id' => $rodadaId, 'pessoa_id' => $registros[0], 'solicitante' => $solicitante, 'motivo' => $motivo, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
            ]);
        });
    }

    public function retirar(int $pedidoId, User $autor): void
    {
        AcessoRodada::exigir($this->banco, (int) $this->banco->valor('SELECT rodada_id FROM voluntario_pedido_chefe WHERE pedido_id = ?', [$pedidoId]), $autor);
        $this->banco->executar('UPDATE voluntario_pedido_chefe SET retirado_em = ? WHERE pedido_id = ? AND retirado_em IS NULL', [$this->relogio->now()->format('Y-m-d H:i:s'), $pedidoId]);
    }
}
