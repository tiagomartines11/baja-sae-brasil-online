<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * May this user see this person, or decide about them? THIS IS THE ONE CHECK:
 * every list, page and action about a person asks it (BAJAAPP-119).
 *
 * People are shared by every program, but permissions are given on a program
 * or an event. The rule that joins the two: a permission reaches a person
 * through a TIE. Somebody who manages the volunteers of AERO sees a person
 * who registered with or signed up to AERO, has history, a rank, a seat, a credential or a
 * standing there, and does not see that a person known only to BAJA exists.
 *
 * A REGIONAL HAS NO REGISTRATIONS OF ITS OWN: BAJA keeps one for each person.
 * So HR of BAJA_SU reaches who sent a sign-up to an event of BAJA_SU, or has
 * history there, and only while that is so: a draft, a sign-up that was
 * withdrawn and an annulled line of the history are no tie.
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

    /**
     * @param string[]|null $programas only through ties to these programs and to their events: what a page of a regional asks, so that it shows
     *                                 the people of that regional also to somebody who may see more elsewhere. Null: through any tie
     */
    public function pode(?User $usuario, Permission $permissao, int $pessoaId, ?array $programas = null): bool
    {
        if ($usuario === null) {
            return false;
        }
        $lugares = $this->lugares($pessoaId, $programas);
        foreach ($lugares as $lugar) {
            if (Authorization::can($usuario, $permissao, $lugar)) {
                return true;
            }
        }
        return $programas === null && $lugares === [] && Authorization::canEverywhere($usuario, $permissao);
    }

    /**
     * @param string[]|null $programas as in pode()
     * @throws Recusado SEM_PERMISSAO, with the same words whether or not the person exists
     */
    public function exigir(?User $usuario, Permission $permissao, int $pessoaId, ?array $programas = null): void
    {
        if (!$this->pode($usuario, $permissao, $pessoaId, $programas)) {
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

    /**
     * The people with a tie to one of these programs, or to one of their
     * events: a query that gives pessoa_id, for a list to keep only them. It
     * reads the same ties as pode().
     *
     * @param non-empty-list<string> $programas
     * @param int[]|null             $registros only these records; null: all
     * @return array{0: string, 1: list<mixed>} the query, and its values
     */
    public static function ligadas(array $programas, ?array $registros = null): array
    {
        [$lacos, $valores] = self::lacos($registros);
        $em = Banco::marcas($programas);
        return ["SELECT DISTINCT l.pessoa_id FROM ($lacos) l LEFT JOIN evento e ON e.evento_id = l.evento_id WHERE l.programa_id IN ($em) OR e.programa_id IN ($em)", [...$valores, ...$programas, ...$programas]];
    }

    /**
     * @param string[]|null $programas only the ties to these programs and to their events; null: all
     * @return ScopeNode[] the programs and events this person has a tie to, whichever of their records it is on
     */
    private function lugares(int $pessoaId, ?array $programas): array
    {
        [$lacos, $valores] = self::lacos((new Pessoas($this->banco, $this->relogio))->registros($pessoaId));
        $lugares = [];
        foreach ($this->banco->linhas("SELECT DISTINCT l.programa_id, l.evento_id, e.programa_id AS do_evento FROM ($lacos) l LEFT JOIN evento e ON e.evento_id = l.evento_id", $valores) as $l) {
            if ($programas === null || in_array((string) ($l['programa_id'] ?? $l['do_evento']), $programas, true)) {
                $lugares[] = $l['programa_id'] !== null ? ScopeNode::programa((string) $l['programa_id']) : ScopeNode::evento((string) $l['evento_id']);
            }
        }
        return $lugares;
    }

    /**
     * EVERY KIND OF TIE, written once: a query that gives pessoa_id, and
     * programa_id or evento_id.
     *
     * A sign-up counts once it was sent, and until it is withdrawn. A line of
     * the history counts until another takes its place, or it is annulled.
     *
     * @param int[]|null $registros only these records; null: everybody's
     * @return array{0: string, 1: list<int>}
     */
    private static function lacos(?array $registros): array
    {
        $de = static fn(string $tabela): string => $registros === null ? '' : " AND $tabela.pessoa_id IN (" . Banco::marcas($registros) . ')';
        $enviada = "i.estado = 'enviada'";
        $vale = "h.tipo = 'fato' AND NOT EXISTS (SELECT 1 FROM voluntario_historico s WHERE s.substitui_id = h.historico_id)";
        $consultas = [
            "SELECT k.pessoa_id, k.programa_id, NULL AS evento_id FROM voluntario_cadastro k WHERE k.estado <> 'rascunho'" . $de('k'),
            "SELECT i.pessoa_id, c.programa_id, NULL FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) WHERE $enviada" . $de('i'),
            "SELECT i.pessoa_id, NULL, r.evento_id FROM voluntario_candidatura k JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id) WHERE r.evento_id IS NOT NULL AND $enviada" . $de('i'),
            "SELECT h.pessoa_id, a.programa_id, NULL FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id) WHERE $vale" . $de('h'),
            "SELECT h.pessoa_id, c.programa_id, NULL FROM voluntario_historico h JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE $vale" . $de('h'),
            "SELECT h.pessoa_id, NULL, h.evento_id FROM voluntario_historico h WHERE h.evento_id IS NOT NULL AND $vale" . $de('h'),
            'SELECT p.pessoa_id, c.programa_id, NULL FROM pessoa_cargo p JOIN cargo c USING (cargo_id) WHERE 1 = 1' . $de('p'),
            'SELECT p.pessoa_id, c.programa_id, NULL FROM pessoa_comite p JOIN comite c USING (comite_id) WHERE 1 = 1' . $de('p'),
            'SELECT p.pessoa_id, t.programa_id, NULL FROM pessoa_credencial p JOIN tipo_credencial t USING (tipo_credencial_id) WHERE 1 = 1' . $de('p'),
            'SELECT p.pessoa_id, p.programa_id, NULL FROM pessoa_situacao p WHERE 1 = 1' . $de('p'),
            'SELECT p.pessoa_id, p.programa_id, NULL FROM pessoa_participacoes p WHERE 1 = 1' . $de('p'),
            'SELECT l.pessoa_id, c.programa_id, NULL FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE 1 = 1' . $de('l'),
        ];
        return [implode(' UNION ALL ', $consultas), $registros === null ? [] : array_merge(...array_fill(0, count($consultas), array_values($registros)))];
    }
}
