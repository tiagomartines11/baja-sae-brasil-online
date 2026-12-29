<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\Rodadas;

/**
 * Which activities of the program's catalogue a round has (BAJAAPP-134).
 *
 * TAKING ONE AWAY is refused while anybody counts on it: somebody chose it in
 * their sign-up, leads it, or has worked in it, or the demand asks for people
 * there. A line that HR closed and that never had anybody goes with it.
 *
 * The activities under one that leaves stay, under the next one above.
 */
final class AtividadesRodada
{
    public function __construct(private Banco $banco, private Grupos $grupos, private Cadastros $cadastros, private Rodadas $rodadas, private Situacao $situacao, private Registro $registro)
    {
    }

    /**
     * The whole catalogue, as a tree, in order.
     *
     * @return list<array{atividade_catalogo_id: int, nome: string, nivel: int, atividade_id: ?int, mostrar_ao_voluntario: bool, avalia_equipes: bool, prende: ?string}>
     *         atividade_id: null when the round does not have it. prende: why it cannot be taken away, in words
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $daqui = array_column($this->banco->linhas('SELECT a.*, k.nome AS do_catalogo FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? ORDER BY a.ordem, a.atividade_id', [$rodadaId]), null, 'atividade_catalogo_id');
        $prende = $this->prende($rodadaId);
        $linha = static function (int $catalogoId, string $nome, int $nivel) use ($daqui, $prende): array {
            $a = $daqui[$catalogoId] ?? null;
            return [
                'atividade_catalogo_id' => $catalogoId, 'nome' => $a['nome'] ?? $nome, 'nivel' => $nivel, 'atividade_id' => $a === null ? null : (int) $a['atividade_id'],
                'mostrar_ao_voluntario' => $a === null || (bool) $a['mostrar_ao_voluntario'], 'avalia_equipes' => $a !== null && (bool) $a['avalia_equipes'], 'prende' => $a === null ? null : $prende[(int) $a['atividade_id']] ?? null,
            ];
        };
        $lista = array_map(static fn(array $k) => $linha((int) $k['atividade_catalogo_id'], $k['nome'], $k['nivel']), $this->cadastros->catalogoEmOrdem((string) $r['programa_id']));
        // One that left the catalogue, and that this round still has.
        foreach (array_diff_key($daqui, array_column($lista, null, 'atividade_catalogo_id')) as $a) {
            $lista[] = $linha((int) $a['atividade_catalogo_id'], $a['do_catalogo'], 0);
        }
        return $lista;
    }

    /**
     * Leaves the round with exactly these activities.
     *
     * @param array<int, array{mostrar_ao_voluntario: bool, avalia_equipes: bool}> $ficam by atividade_catalogo_id
     * @throws Recusado SEM_PERMISSAO; EM_USO, with why one cannot be taken away; NAO_EXISTE: not in the catalogue
     */
    public function mudar(int $rodadaId, array $ficam, User $autor): void
    {
        $this->banco->transacao(function () use ($rodadaId, $ficam, $autor): void {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $this->grupos->travar((int) $r['campanha_id'], $autor);
            $antes = array_column($this->ler($rodadaId, $autor), null, 'atividade_catalogo_id');
            $saem = array_filter($antes, static fn(array $a, int $id) => $a['atividade_id'] !== null && !isset($ficam[$id]), ARRAY_FILTER_USE_BOTH);
            $presas = array_filter(array_map(static fn(array $a) => $a['prende'] === null ? null : "“{$a['nome']}” não pode sair: {$a['prende']}.", $saem));
            if ($presas !== []) {
                throw new Recusado(Recusado::EM_USO, implode(' ', $presas));
            }
            foreach ($ficam as $catalogoId => $como) {
                $a = $antes[$catalogoId] ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta atividade não está no catálogo do programa.');
                $como = ['mostrar_ao_voluntario' => (int) $como['mostrar_ao_voluntario'], 'avalia_equipes' => (int) $como['avalia_equipes']];
                if ($a['atividade_id'] === null) {
                    // In the place it has in the catalogue, between its neighbours.
                    $this->rodadas->salvarAtividade($rodadaId, $catalogoId, $como + ['ordem' => (int) $this->banco->valor('SELECT ordem FROM atividade_catalogo WHERE atividade_catalogo_id = ?', [$catalogoId])], $autor->getUserId());
                } elseif ($como !== ['mostrar_ao_voluntario' => (int) $a['mostrar_ao_voluntario'], 'avalia_equipes' => (int) $a['avalia_equipes']]) {
                    $this->rodadas->salvarAtividade($rodadaId, $catalogoId, $como, $autor->getUserId());
                }
            }
            $this->tirar($rodadaId, array_column($saem, 'atividade_id'), $autor);
            if ($this->banco->valor('SELECT 1 FROM voluntario_atividade WHERE rodada_id = ? LIMIT 1', [$rodadaId]) === null) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'A rodada precisa de pelo menos uma atividade.');
            }
            $this->situacao->exigirInteira((int) $r['campanha_id']);
        });
    }

    /** @param int[] $ids none of which holds anything */
    private function tirar(int $rodadaId, array $ids, User $autor): void
    {
        if ($ids === []) {
            return;
        }
        $marcas = Banco::marcas($ids);
        // Closed lines that never had anybody (prende() looked): a line without one of its activities would be another line.
        $this->banco->executar("DELETE FROM voluntario_demanda WHERE rodada_id = ? AND demanda_id IN (SELECT demanda_id FROM voluntario_demanda_atividade WHERE atividade_id IN ($marcas))", [$rodadaId, ...$ids]);
        foreach ($ids as $id) {
            $this->registro->mudanca(Assunto::ATIVIDADE, $id, Quem::usuario($autor->getUserId()), function () use ($id): void {
                $this->banco->executar('UPDATE voluntario_atividade SET parent_id = NULL WHERE parent_id = ?', [$id]); // arrumarRodada() finds the one above.
                $this->banco->executar('DELETE FROM voluntario_atividade WHERE atividade_id = ?', [$id]);
            });
        }
        $this->cadastros->arrumarRodada($rodadaId);
    }

    /** Why each activity cannot be taken away, in words. @return array<int, string> by atividade_id; one that can is not here */
    private function prende(int $rodadaId): array
    {
        $motivos = [];
        foreach ([
            ['pessoa a escolheu na inscrição', 'pessoas a escolheram na inscrição', 'SELECT x.atividade_id, COUNT(*) AS n FROM voluntario_preferencia x JOIN voluntario_atividade a USING (atividade_id) WHERE a.rodada_id = ? GROUP BY x.atividade_id'],
            ['pessoa a lidera', 'pessoas a lideram', 'SELECT x.atividade_id, COUNT(*) AS n FROM voluntario_atividade_lider x JOIN voluntario_atividade a USING (atividade_id) WHERE a.rodada_id = ? GROUP BY x.atividade_id'],
            ['linha aberta na demanda', 'linhas abertas na demanda', "SELECT x.atividade_id, COUNT(*) AS n FROM voluntario_demanda_atividade x JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND d.estado = 'aberta' AND d.tipo = 'pedida' GROUP BY x.atividade_id"],
            ['dia a tem como atividade padrão', 'dias a têm como atividade padrão', "SELECT x.atividade_id, COUNT(*) AS n FROM voluntario_demanda_atividade x JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND d.estado = 'aberta' AND d.tipo = 'padrao' GROUP BY x.atividade_id"],
            ['pessoa já teve lugar nela', 'pessoas já tiveram lugar nela', 'SELECT x.atividade_id, COUNT(DISTINCT l.candidatura_id) AS n FROM voluntario_demanda_atividade x JOIN voluntario_demanda d USING (demanda_id) JOIN voluntario_alocacao l USING (demanda_id) WHERE d.rodada_id = ? GROUP BY x.atividade_id'],
        ] as [$uma, $varias, $sql]) {
            foreach ($this->banco->linhas($sql, [$rodadaId]) as $l) {
                $motivos[(int) $l['atividade_id']][] = $l['n'] . ' ' . ((int) $l['n'] === 1 ? $uma : $varias);
            }
        }
        return array_map(static fn(array $m) => implode(', ', $m), $motivos);
    }
}
