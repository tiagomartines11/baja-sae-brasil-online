<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Alocacoes;
use Baja\Voluntario\LinhasDemanda;

/**
 * The newest run of the selection seen from above, for the page "Seleção"
 * (BAJAAPP-176): numbers about everybody, where Selecoes gives the people one
 * by one. It answers:
 *
 *     can each day be filled?              dias
 *     do people ask for what we need?      areas
 *     why did the others get no place?     motivos
 *     what did the last run change?        antes
 *
 * EVERYTHING IS COUNTED FROM THE COPIES THE RUN KEPT (see Entrada): the demand
 * and the people as they were when it ran. So the numbers always agree with
 * the result they stand beside, also when the demand changed a minute ago.
 *
 * It decides nothing, and gives nobody's reason: only how many have each one.
 */
final class Panorama
{
    public function __construct(private Banco $banco)
    {
    }

    /**
     * @return array{
     *     selecao_id: int, criado_em: string, por: ?string, aprovada: bool, limite: int,
     *     contagem: array{selecionado: int, lista_de_espera: int, nao_elegivel: int, decidir: int}, pedidas: int, faltam: int,
     *     dias: list<array{dia: string, podem: int, colocados: int, no_padrao: int, pedidas: int, faltam: int}>,
     *     areas: list<array{atividade_id: int, nome: string, ordem: int, pediram: int, primeira: int, precisa: int, dia: ?string}>,
     *     motivos: list<array{resultado: string, codigo: ?string, quantas: int}>,
     *     antes: array{selecao_id: int, criado_em: string, por: ?string, faltavam: int, entraram: list<array{candidatura_id: int, nome: string}>, sairam: list<array{candidatura_id: int, nome: string}>}|null
     * }|null null: the selection never ran.
     *     pedidas, faltam: places the demand asks for, and how many of them nobody got; the default activity of a day is not one.
     *     dias: empty for reports. podem: who could come for some part of the day, without who is not eligible. colocados: who got a place the demand asks for. no_padrao: who got the default activity of the day, apart: they are never too many.
     *     areas: the activities with nothing above them, in the order of the round. pediram: who asked for it or for anything under it, without who is not eligible; primeira: for how many of them it is the first choice.
     *     ordem: its place among all the areas of the round, from 0, also those left out here: a page gives each area a colour by it.
     *     precisa: how many people it needs on its fullest day, which is "dia" (null for reports).
     *     motivos: codigo is one of Motor::PORQUES; null for a run from before they were kept.
     *     antes: the run before this one; null when there is none. entraram: have a place now and had none; sairam: the other way round, also who left the round
     */
    public function ler(int $rodadaId, User $leitor): ?array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $rodadas = $this->banco->linhas(
            'SELECT s.selecao_id, s.estado, s.criado_em, s.configuracao, u.username AS por FROM voluntario_selecao s LEFT JOIN user u ON u.user_id = s.autor_id WHERE s.rodada_id = ? ORDER BY s.selecao_id DESC LIMIT 2',
            [$rodadaId]
        );
        if ($rodadas === []) {
            return null;
        }
        [$esta, $anterior] = [$rodadas[0], $rodadas[1] ?? null];
        $configuracao = self::json($esta['configuracao']);
        $pessoas = $this->pessoas((int) $esta['selecao_id'], comDados: true);
        $elegiveis = array_filter($pessoas, static fn(array $p) => $p['resultado'] !== 'nao_elegivel');
        $vagas = self::vagas($configuracao['demanda'], $pessoas);
        return [
            'selecao_id' => (int) $esta['selecao_id'], 'criado_em' => $esta['criado_em'], 'por' => $esta['por'], 'aprovada' => $esta['estado'] === 'aprovada', 'limite' => (int) $configuracao['rodada']['limite'],
            'contagem' => array_merge(['selecionado' => 0, 'lista_de_espera' => 0, 'nao_elegivel' => 0, 'decidir' => 0], array_count_values(array_column($pessoas, 'resultado'))),
            'pedidas' => array_sum(array_column($vagas, 'pedidas')), 'faltam' => array_sum(array_column($vagas, 'faltam')),
            'dias' => self::dias($configuracao, $elegiveis, $vagas),
            'areas' => $this->areas($rodadaId, $configuracao['demanda'], $elegiveis),
            'motivos' => self::motivos($pessoas),
            'antes' => $anterior === null ? null : $this->antes($anterior, $pessoas),
        ];
    }

    /** @return array<int, array{resultado: string, motivo_codigo: ?string, lugares: int[], dados: array<string, mixed>}> by candidatura_id. dados: see Entrada::pessoas(); [] without $comDados */
    private function pessoas(int $selecaoId, bool $comDados = false): array
    {
        $pessoas = [];
        foreach ($this->banco->linhas('SELECT candidatura_id, resultado, motivo_codigo, lugares' . ($comDados ? ', dados' : '') . ' FROM voluntario_selecao_candidato WHERE selecao_id = ? ORDER BY candidatura_id', [$selecaoId]) as $c) {
            $pessoas[(int) $c['candidatura_id']] = [
                'resultado' => $c['resultado'], 'motivo_codigo' => $c['motivo_codigo'],
                'lugares' => $c['lugares'] === null ? [] : self::json($c['lugares']), 'dados' => $comDados ? self::json($c['dados']) : [],
            ];
        }
        return $pessoas;
    }

    /**
     * The places of each day. A line of two activities is one line here: its people are needed once.
     *
     * @param list<array<string, mixed>> $demanda of the run
     * @return array<string, array{pedidas: int, faltam: int}> by day; '' for reports
     */
    private static function vagas(array $demanda, array $pessoas): array
    {
        $ocupadas = array_count_values(array_merge(...array_column($pessoas, 'lugares')));
        $vagas = [];
        foreach ($demanda as $l) {
            if (!self::padrao($l)) {
                $v = &$vagas[(string) $l['dia']];
                $v ??= ['pedidas' => 0, 'faltam' => 0];
                $v['pedidas'] += $l['quantidade'];
                $v['faltam'] += max(0, $l['quantidade'] - ($ocupadas[$l['demanda_id']] ?? 0));
                unset($v);
            }
        }
        return $vagas;
    }

    /** @param array<string, array{pedidas: int, faltam: int}> $vagas see vagas() */
    private static function dias(array $configuracao, array $pessoas, array $vagas): array
    {
        if ($configuracao['rodada']['conclusao'] === 'entrega') {
            return [];
        }
        $linhas = array_column($configuracao['demanda'], null, 'demanda_id');
        $podem = $colocados = $noPadrao = [];
        foreach ($pessoas as $p) {
            $periodos = array_map(static fn(array $q) => ['inicio' => $q[0], 'fim' => $q[1], 'nota' => null], $p['dados']['periodos']);
            array_push($podem, ...array_column(Alocacoes::livre($configuracao['rodada'], $periodos, []), 'dia'));
            foreach ($p['lugares'] as $d) { // One a day at most.
                if (self::padrao($linhas[$d])) {
                    $noPadrao[] = $linhas[$d]['dia'];
                } else {
                    $colocados[] = $linhas[$d]['dia'];
                }
            }
        }
        [$podem, $colocados, $noPadrao] = array_map(array_count_values(...), [$podem, $colocados, $noPadrao]);
        return array_map(
            static fn(string $dia) => ['dia' => $dia, 'podem' => $podem[$dia] ?? 0, 'colocados' => $colocados[$dia] ?? 0, 'no_padrao' => $noPadrao[$dia] ?? 0] + ($vagas[$dia] ?? ['pedidas' => 0, 'faltam' => 0]),
            LinhasDemanda::dias($configuracao['rodada'])
        );
    }

    /** What people asked for beside what the demand needs, area by area. An area nobody asked for and that needs nobody is left out. */
    private function areas(int $rodadaId, array $demanda, array $pessoas): array
    {
        [$nomes, $areaDe] = $this->arvore($rodadaId);
        $areasDe = static fn(array $atividades): array => array_values(array_unique(array_filter(array_map(static fn(int $a) => $areaDe[$a] ?? null, $atividades))));
        $pediram = $primeira = $precisa = [];
        foreach ($pessoas as $p) {
            $preferencia = $p['dados']['preferencia'];
            asort($preferencia);
            foreach ($areasDe(array_keys($preferencia)) as $i => $area) {
                $pediram[$area] = ($pediram[$area] ?? 0) + 1;
                $primeira[$area] = ($primeira[$area] ?? 0) + (int) ($i === 0);
            }
        }
        foreach ($demanda as $l) {
            foreach (self::padrao($l) ? [] : $areasDe(array_column($l['atividades'], 'atividade_id')) as $area) {
                $precisa[$area][(string) $l['dia']] = ($precisa[$area][(string) $l['dia']] ?? 0) + $l['quantidade'];
            }
        }
        $areas = [];
        $ordem = array_flip(array_keys($nomes));
        foreach ($nomes as $area => $nome) {
            $maior = max([0, ...array_values($precisa[$area] ?? [])]);
            if ($maior > 0 || isset($pediram[$area])) {
                $dia = $maior === 0 ? '' : (string) array_search($maior, $precisa[$area], true);
                $areas[] = ['atividade_id' => $area, 'nome' => $nome, 'ordem' => $ordem[$area], 'pediram' => $pediram[$area] ?? 0, 'primeira' => $primeira[$area] ?? 0, 'precisa' => $maior, 'dia' => $dia === '' ? null : $dia];
            }
        }
        return $areas;
    }

    /** @return array{0: array<int, string>, 1: array<int, int>} the name of each area, in the order of the round; and the area of each activity, an area being its own */
    private function arvore(int $rodadaId): array
    {
        $atividades = array_column($this->banco->linhas(
            'SELECT a.atividade_id, a.parent_id, COALESCE(a.nome, k.nome) AS nome FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? ORDER BY a.ordem, a.atividade_id',
            [$rodadaId]
        ), null, 'atividade_id');
        $areaDe = [];
        foreach (array_keys($atividades) as $id) {
            for ($area = $id; $atividades[$area]['parent_id'] !== null; $area = (int) $atividades[$area]['parent_id']) {
            }
            $areaDe[$id] = $area;
        }
        return [array_column(array_intersect_key($atividades, array_flip($areaDe)), 'nome', 'atividade_id'), $areaDe];
    }

    /** How many people have each reason, the most common first. Who has to be decided about is the last, because it is not a result yet. */
    private static function motivos(array $pessoas): array
    {
        $motivos = [];
        foreach ($pessoas as $p) {
            if ($p['resultado'] !== 'selecionado') {
                $m = &$motivos["{$p['resultado']} {$p['motivo_codigo']}"];
                $m ??= ['resultado' => $p['resultado'], 'codigo' => $p['motivo_codigo'], 'quantas' => 0];
                $m['quantas']++;
                unset($m);
            }
        }
        $ordem = array_flip(['lista_de_espera', 'nao_elegivel', 'decidir']);
        usort($motivos, static fn(array $a, array $b) => [$ordem[$a['resultado']], -$a['quantas'], $a['codigo']] <=> [$ordem[$b['resultado']], -$b['quantas'], $b['codigo']]);
        return $motivos;
    }

    /** What changed since the run before. @param array<string, mixed> $anterior its row @param array<int, array<string, mixed>> $pessoas of this one */
    private function antes(array $anterior, array $pessoas): array
    {
        $eram = $this->pessoas((int) $anterior['selecao_id']);
        $comLugar = static fn(array $lista): array => array_filter($lista, static fn(array $p) => $p['resultado'] === 'selecionado');
        $entraram = array_keys(array_diff_key($comLugar($pessoas), $comLugar($eram)));
        $sairam = array_keys(array_diff_key($comLugar($eram), $comLugar($pessoas)));
        $nomes = $this->nomes([...$entraram, ...$sairam]);
        $comNome = static fn(array $ids): array => array_values(array_filter($nomes, static fn(array $n) => in_array($n['candidatura_id'], $ids, true)));
        return [
            'selecao_id' => (int) $anterior['selecao_id'], 'criado_em' => $anterior['criado_em'], 'por' => $anterior['por'],
            'faltavam' => array_sum(array_column(self::vagas(self::json($anterior['configuracao'])['demanda'], $eram), 'faltam')),
            'entraram' => $comNome($entraram), 'sairam' => $comNome($sairam),
        ];
    }

    /** @param int[] $ids candidatura_id @return list<array{candidatura_id: int, nome: string}> by name */
    private function nomes(array $ids): array
    {
        return $ids === [] ? [] : array_map(static fn(array $n) => ['candidatura_id' => (int) $n['candidatura_id'], 'nome' => $n['nome']], $this->banco->linhas(
            Pessoas::DONO . ' SELECT c.candidatura_id, p.nome FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
             WHERE c.candidatura_id IN (' . Banco::marcas($ids) . ') ORDER BY p.nome, c.candidatura_id',
            $ids
        ));
    }

    /** The default activity of a day. Runs from before it existed do not say. */
    private static function padrao(array $linha): bool
    {
        return $linha['padrao'] ?? false;
    }

    private static function json(string $texto): array
    {
        return json_decode($texto, true, 32, JSON_THROW_ON_ERROR);
    }
}
