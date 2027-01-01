<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\Fotos;
use Baja\Voluntario\MarcasInclusao;
use Baja\Voluntario\Papel;
use Baja\Voluntario\Selecao\Entrada;
use Baja\Voluntario\Selecao\Regras;

/** Reads the allocation of a round, for the services that need it (BAJAAPP-119). It does not ask who wants it. */
final class Retratos
{
    public function __construct(private Banco $banco, private Cadastros $cadastros, private Entrada $entrada, private Regras $regras, private Versoes $versoes, private Fotos $fotos, private MarcasInclusao $marcas)
    {
    }

    /** @param array<string, mixed> $rodada its row, see AcessoRodada */
    public function de(array $rodada): Retrato
    {
        $id = $rodada['rodada_id'];
        $lugares = $feitas = [];
        foreach ($this->banco->linhas('SELECT a.candidatura_id, a.demanda_id FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND a.encerrada_em IS NULL ORDER BY d.dia, a.alocacao_id', [$id]) as $a) {
            $lugares[(int) $a['candidatura_id']][] = (int) $a['demanda_id'];
        }
        foreach ($this->banco->linhas('SELECT a.candidatura_id, a.demanda_id, a.trabalhou_de AS inicio, a.trabalhou_ate AS fim FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND a.trabalhou_ate IS NOT NULL ORDER BY a.trabalhou_ate, a.alocacao_id', [$id]) as $f) {
            $feitas[(int) $f['candidatura_id']][] = ['demanda_id' => (int) $f['demanda_id'], 'inicio' => $f['inicio'], 'fim' => $f['fim']];
        }
        $atividades = $this->banco->linhas('SELECT a.atividade_id, a.atividade_catalogo_id, k.codigo, a.parent_id, a.mostrar_ao_voluntario, COALESCE(a.nome, k.nome) AS nome FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ?', [$id]);
        return new Retrato(
            $rodada,
            (new LinhasDemanda($this->banco))->daRodada($rodada),
            $lugares,
            $feitas,
            array_column(array_map(static fn(array $a) => ['atividade_id' => (int) $a['atividade_id'], 'atividade_catalogo_id' => (int) $a['atividade_catalogo_id'], 'codigo' => $a['codigo'], 'nome' => $a['nome']], $atividades), null, 'atividade_id'),
            Conteudo::mostradas($atividades),
            fn(): array => $this->entrada->pessoas($rodada, $this->entrada->configuracao($rodada, $this->regras->vigente($rodada))),
            fn(): array => array_map(Versoes::diasQueNaoPode(...), $this->versoes->de($this->banco->coluna('SELECT DISTINCT e.candidatura_id FROM voluntario_alocacao_envio e JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ?', [$id]))),
        );
    }

    /**
     * Whom a change would make confirm again: they were told what is there now, and would be told something else. Whoever was already due another version is not counted.
     *
     * @param int[]|null $soEstas candidatura_id
     * @return array{todas: int, confirmadas: int} confirmadas: the ones who had confirmed it
     */
    public function confirmariamDeNovo(Retrato $antes, Retrato $depois, ?array $soEstas = null): array
    {
        $conta = ['todas' => 0, 'confirmadas' => 0];
        foreach ($this->versoes->de($soEstas ?? array_keys($antes->lugares())) as $id => $versoes) {
            if ($versoes[0]['impressao'] === Conteudo::impressao($antes->conteudo($id)) && $versoes[0]['impressao'] !== Conteudo::impressao($depois->conteudo($id))) {
                $conta['todas']++;
                $conta['confirmadas'] += (int) Versoes::confirmou($versoes[0]);
            }
        }
        return $conta;
    }

    /**
     * Everybody with a place in the round, also after it is over, by name.
     *
     * @param int[]|null $soEstas these candidacies, whatever their state is: who a selection that nobody approved yet would give a place to
     * @return array<int, array{candidatura_id: int, pessoa_id: int, nome: string, apelido: ?string, telefone: ?string, estado: string, cargo: ?string, papel: ?array{codigo: string, nome: string}, foto: ?string, incluida: ?array{quem: ?string, quando: string, motivo: string, falta_completar: bool}}> by candidatura_id. incluida: HR put them here without a sign-up, see MarcasInclusao. papel: what they are at the event, see Papel. cargo: the name of their rank, on the first day of the round
     */
    public function gente(array $rodada, ?array $soEstas = null): array
    {
        if ($soEstas === []) {
            return [];
        }
        $estados = array_column(array_filter(EstadoCandidatura::cases(), static fn(EstadoCandidatura $e) => in_array($e, EstadoCandidatura::COM_LUGAR, true) || $e->conclusao() !== null), 'value');
        $programas = $this->cadastros->programaEAcima((string) $rodada['programa_id']);
        $gente = [];
        $comites = Papel::comites($this->banco, (int) $rodada['rodada_id']);
        foreach ($this->banco->linhas(
            Pessoas::DONO . ', cargos AS (' . FichaPessoa::cargosSql(Banco::marcas($programas)) . ') SELECT c.candidatura_id, p.pessoa_id, p.nome, p.apelido, p.telefone, c.estado, k.nome AS cargo, k.codigo AS cargo_codigo
             FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz LEFT JOIN cargos k ON k.raiz = d.raiz AND k.lugar = 1
             WHERE c.rodada_id = ? AND ' . ($soEstas === null ? 'c.estado' : 'c.candidatura_id') . ' IN (' . Banco::marcas($soEstas ?? $estados) . ') ORDER BY p.nome, c.candidatura_id',
            [...$programas, $rodada['inicio'], $rodada['inicio'], $rodada['rodada_id'], ...($soEstas ?? $estados)]
        ) as $p) {
            $papel = Papel::de(isset($comites[$p['pessoa_id']]), $p['cargo'] === null ? null : ['codigo' => $p['cargo_codigo'], 'nome' => $p['cargo']]);
            $gente[(int) $p['candidatura_id']] = ['candidatura_id' => (int) $p['candidatura_id'], 'pessoa_id' => (int) $p['pessoa_id'], 'papel' => $papel] + array_diff_key($p, ['cargo_codigo' => 0]);
        }
        $fotos = $this->fotos->codigos(array_column($gente, 'pessoa_id'));
        $incluidas = $this->marcas->daRodada($rodada);
        return array_map(static fn(array $p) => $p + ['foto' => $fotos[$p['pessoa_id']] ?? null, 'incluida' => $incluidas[$p['candidatura_id']] ?? null], $gente);
    }
}
