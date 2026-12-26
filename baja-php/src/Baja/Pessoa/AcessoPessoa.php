<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * May this user see this person? (BAJAAPP-119)
 *
 * People are shared by every program, but permissions are given on a program
 * or an event. The rule that joins the two: a permission reaches a person
 * through a TIE. Somebody who manages the volunteers of AERO sees a person
 * who registered with or signed up to AERO, has history, a rank, a seat, a credential or a
 * standing there, and does not see that a person known only to BAJA exists.
 *
 * A rank, a seat or a credential ties a person to the program that owns the
 * list it comes from: Juiz of BAJA is a tie to BAJA, not to BAJA_SU. History
 * also ties them to the event where they worked.
 *
 * A person with no tie at all (just created by hand) is visible only to who
 * holds the permission on every program.
 */
final class AcessoPessoa
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    public function pode(?User $usuario, Permission $permissao, int $pessoaId): bool
    {
        if ($usuario === null) {
            return false;
        }
        $lugares = $this->lugares($pessoaId);
        foreach ($lugares as $lugar) {
            if (Authorization::can($usuario, $permissao, $lugar)) {
                return true;
            }
        }
        return $lugares === [] && Authorization::canEverywhere($usuario, $permissao);
    }

    /** @throws Recusado SEM_PERMISSAO, with the same words whether or not the person exists */
    public function exigir(?User $usuario, Permission $permissao, int $pessoaId): void
    {
        if (!$this->pode($usuario, $permissao, $pessoaId)) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a esses dados.');
        }
    }

    /** One line per read of something restricted: who, about whom, what, why. */
    public function registrarLeitura(int $pessoaId, string $tipo, string $finalidade, ?User $leitor): void
    {
        $this->registrarLeituras([$pessoaId], $tipo, $finalidade, $leitor);
    }

    /**
     * The same for a list: still one line for each person, written together.
     *
     * @param int[] $pessoaIds
     */
    public function registrarLeituras(array $pessoaIds, string $tipo, string $finalidade, ?User $leitor): void
    {
        $finalidade = trim($finalidade);
        if ($finalidade === '' || mb_strlen($finalidade) > 120) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Informe a finalidade da leitura, com até 120 caracteres.');
        }
        foreach (array_chunk($pessoaIds, 500) as $parte) {
            $valores = array_map(fn(int $id) => [$id, $tipo, $finalidade, $leitor?->getUserId(), $this->relogio->now()->format('Y-m-d H:i:s')], $parte);
            $this->banco->executar(
                'INSERT INTO pessoa_acesso_restrito (pessoa_id, tipo, finalidade, autor_id, criado_em) VALUES ' . implode(', ', array_fill(0, count($parte), '(?, ?, ?, ?, ?)')),
                array_merge(...$valores)
            );
        }
    }

    /** @return ScopeNode[] the programs and events this person has a tie to, whichever of their records it is on */
    private function lugares(int $pessoaId): array
    {
        $registros = (new Pessoas($this->banco, $this->relogio))->registros($pessoaId);
        $em = Banco::marcas($registros);
        $programas = [
            "SELECT programa_id FROM voluntario_cadastro WHERE estado <> 'rascunho' AND pessoa_id IN ($em)",
            "SELECT c.programa_id FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) WHERE i.pessoa_id IN ($em)",
            "SELECT a.programa_id FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id) WHERE h.pessoa_id IN ($em)",
            "SELECT c.programa_id FROM pessoa_cargo p JOIN cargo c USING (cargo_id) WHERE p.pessoa_id IN ($em)",
            "SELECT c.programa_id FROM pessoa_comite p JOIN comite c USING (comite_id) WHERE p.pessoa_id IN ($em)",
            "SELECT t.programa_id FROM pessoa_credencial p JOIN tipo_credencial t USING (tipo_credencial_id) WHERE p.pessoa_id IN ($em)",
            "SELECT programa_id FROM pessoa_situacao WHERE pessoa_id IN ($em)",
            "SELECT programa_id FROM pessoa_participacoes WHERE pessoa_id IN ($em)",
            "SELECT c.programa_id FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id)
             JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE l.pessoa_id IN ($em)",
            "SELECT c.programa_id FROM voluntario_historico h JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE h.pessoa_id IN ($em)",
        ];
        $ids = $this->banco->coluna(implode(' UNION ', $programas), array_merge(...array_fill(0, count($programas), $registros)));
        $eventos = $this->banco->coluna(
            "SELECT r.evento_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id)
             JOIN voluntario_rodada r USING (rodada_id) WHERE r.evento_id IS NOT NULL AND i.pessoa_id IN ($em)
             UNION SELECT evento_id FROM voluntario_historico WHERE evento_id IS NOT NULL AND pessoa_id IN ($em)",
            [...$registros, ...$registros]
        );
        return [
            ...array_map(static fn($id) => ScopeNode::programa((string) $id), $ids),
            ...array_map(static fn($id) => ScopeNode::evento((string) $id), $eventos),
        ];
    }
}
