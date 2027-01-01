<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Alocacoes;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\LinhasDemanda;

/**
 * Everything HR's pages show about who works where, read ONCE (BAJAAPP-176).
 *
 * WHY. Reading a round is about 25 queries, which copy what is known about
 * everybody. The pages used to ask for the timetable and then for the people,
 * 50 at a time, and each of these read the whole round again: seven times for
 * 300 people. Here it is one reading, however many people there are.
 *
 * TWO MOMENTS, and the same shape for both:
 *
 *     daAlocacao()   after the result is published: who is where now
 *     daProposta()   before it: where the newest run of the selection would put
 *                    people. Nobody has that place yet, and it is only to read
 *
 * It changes nothing and decides nothing. What is not right about somebody on
 * a line is Retrato's to say. Alocacoes::quadro() and pessoas() are made of
 * the same two functions, so every page says the same.
 *
 * @phpstan-type Lido array{linhas: array<int, array<string, mixed>>, quadro: array<string, mixed>, contagem: array<string, array<string, mixed>>, pessoas: list<array<string, mixed>>}
 *         linhas: as LinhasDemanda::daRodada(). quadro: as Alocacoes::quadro(). contagem: as Contagem::de(). pessoas: each one as Alocacoes::pessoas(), all of them, by name
 */
final class Painel
{
    public function __construct(private Banco $banco, private Clock $relogio, private Retratos $retratos)
    {
    }

    /**
     * @return Lido
     * @throws Recusado ESTADO before the result is published, in the same words as Alocacoes
     */
    public function daAlocacao(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        if ($r['resultado_publicado_em'] === null) {
            throw new Recusado(Recusado::ESTADO, Alocacoes::ANTES_DO_RESULTADO);
        }
        return $this->ler($r, $this->retratos->de($r), $this->retratos->gente($r));
    }

    /**
     * What the newest run of the selection proposes, approved or not. Whoever
     * left the round after the run, or was refused, is not in it: an approval
     * would give them nothing (Candidaturas::aplicarSelecao).
     *
     * @return (Lido&array{selecao: array{selecao_id: int, criado_em: string, por: ?string, aprovada: bool}})|null null: the selection never ran
     */
    public function daProposta(int $rodadaId, User $leitor): ?array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $proposta = self::proposta($this->banco, $rodadaId);
        if ($proposta === null) {
            return null;
        }
        $lugares = $proposta['lugares'];
        $gente = array_map(
            static fn(array $p) => ['estado' => EstadoCandidatura::SELECIONADO->value] + $p, // What the run proposes, whatever they are until somebody approves it.
            $this->retratos->gente($r, array_keys($lugares))
        );
        return ['selecao' => array_diff_key($proposta, ['lugares' => 0])]
            + $this->ler($r, self::comLugares($this->retratos->de($r), $lugares), $gente);
    }

    /**
     * Where the newest run of the selection would put each person it selected. It does not ask who wants it.
     *
     * @return array{selecao_id: int, criado_em: string, por: ?string, aprovada: bool, lugares: array<int, int[]>}|null null: it never ran. lugares: candidatura_id => demanda_id
     */
    public static function proposta(Banco $banco, int $rodadaId): ?array
    {
        $s = $banco->linha('SELECT s.selecao_id, s.criado_em, u.username AS por, s.estado FROM voluntario_selecao s LEFT JOIN user u ON u.user_id = s.autor_id WHERE s.rodada_id = ? ORDER BY s.selecao_id DESC LIMIT 1', [$rodadaId]);
        if ($s === null) {
            return null;
        }
        $lugares = [];
        $sairam = [EstadoCandidatura::DESISTIU->value, EstadoCandidatura::RECUSADO->value];
        foreach ($banco->linhas(
            "SELECT k.candidatura_id, k.lugares FROM voluntario_selecao_candidato k JOIN voluntario_candidatura c USING (candidatura_id)
             WHERE k.selecao_id = ? AND k.resultado = 'selecionado' AND c.estado NOT IN (" . Banco::marcas($sairam) . ') ORDER BY k.ordem',
            [$s['selecao_id'], ...$sairam]
        ) as $c) {
            $lugares[(int) $c['candidatura_id']] = json_decode((string) $c['lugares'], true) ?? [];
        }
        return ['selecao_id' => (int) $s['selecao_id'], 'criado_em' => $s['criado_em'], 'por' => $s['por'], 'aprovada' => $s['estado'] === 'aprovada', 'lugares' => $lugares];
    }

    /**
     * The activities each person of the round asked for, the favourite first.
     *
     * @return array<int, int[]> candidatura_id => atividade_id; who asked for none is left out
     */
    public function pediram(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $pediram = [];
        foreach ($this->banco->linhas('SELECT p.candidatura_id, p.atividade_id FROM voluntario_preferencia p JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ? ORDER BY p.candidatura_id, p.ordem', [$rodadaId]) as $p) {
            $pediram[(int) $p['candidatura_id']][] = (int) $p['atividade_id'];
        }
        return $pediram;
    }

    /**
     * The same round, with these people on these lines and nobody else on any.
     * An approval already wrote places down, maybe of a run before this one.
     *
     * @param array<int, int[]> $lugares candidatura_id => demanda_id
     */
    private static function comLugares(Retrato $retrato, array $lugares): Retrato
    {
        foreach ($retrato->lugares() as $id => $linhas) {
            foreach ($linhas as $demandaId) {
                $retrato->tirar($id, $demandaId);
            }
        }
        $existem = $retrato->linhas();
        foreach ($lugares as $id => $linhas) {
            foreach ($linhas as $demandaId) {
                if (isset($existem[$demandaId])) {
                    $retrato->por($id, $demandaId);
                }
            }
        }
        return $retrato;
    }

    /** @param array<int, array<string, mixed>> $gente see Retratos::gente() @return Lido */
    private function ler(array $rodada, Retrato $retrato, array $gente): array
    {
        return [
            'linhas' => $retrato->linhas(),
            'quadro' => self::quadro($retrato, $gente, $this->relogio->now()->format('Y-m-d H:i:s')),
            'contagem' => Contagem::de($retrato),
            'pessoas' => array_map(static fn(array $p) => self::comOsLugares($retrato, $p), array_values(self::comOsDiasLivres($retrato, $gente, self::quando($this->banco, (int) $rodada['rodada_id'])))),
        ];
    }

    /** The timetable: what Alocacoes::quadro() gives, which explains it. @param array<int, array<string, mixed>> $gente see Retratos::gente() @param string $agora AAAA-MM-DD HH:MM:SS */
    public static function quadro(Retrato $retrato, array $gente, string $agora): array
    {
        $naLinha = [];
        foreach (array_keys($gente) as $id) {
            foreach ($retrato->lugares()[$id] ?? [] as $demandaId) {
                $naLinha[$demandaId][] = [
                    'candidatura_id' => $id, 'nome' => $gente[$id]['nome'], 'apelido' => $gente[$id]['apelido'], 'incluida' => $gente[$id]['incluida'],
                    'avisos' => self::avisos($retrato, $id, $demandaId), 'impede' => $retrato->impede($id, $demandaId) !== null,
                ];
            }
        }
        $linhas = $faltam = $totais = [];
        foreach ($retrato->linhas() as $id => $l) {
            if ($l['estado'] !== 'aberta' && $l['ocupadas'] === 0) {
                continue;
            }
            $pedida = $l['tipo'] === LinhasDemanda::PEDIDA;
            foreach ($l['atividades'] as $a) {
                $t = &$totais["{$l['dia']} {$a['atividade_id']}"];
                $t ??= ['dia' => $l['dia'], 'atividade_id' => $a['atividade_id'], 'atividade' => $a['nome'], 'pedidas' => 0, 'ocupadas' => 0, 'a_mao' => 0, 'no_padrao' => 0];
                $t['pedidas'] += $pedida ? $l['quantidade'] : 0;
                $t[[LinhasDemanda::PEDIDA => 'ocupadas', LinhasDemanda::MAO => 'a_mao', LinhasDemanda::PADRAO => 'no_padrao'][$l['tipo']]] += $l['ocupadas'];
                unset($t);
            }
            $vagas = $pedida ? max(0, $l['quantidade'] - $l['ocupadas']) : 0;
            $linhas[] = array_intersect_key($l, array_flip(['demanda_id', 'tipo', 'dia', 'inicio', 'fim', 'quantidade'])) + [
                'atividades' => array_map(static fn(array $a) => array_diff_key($a, ['atividade_catalogo_id' => 0]), $l['atividades']), 'faltam' => $vagas, 'pessoas' => $naLinha[$id] ?? [],
            ];
            foreach ($vagas === 0 || ($l['fim'] !== null && $l['fim'] <= $agora) ? [] : $l['atividades'] as $a) {
                $faltam["{$l['dia']} {$a['atividade_id']}"] ??= ['dia' => $l['dia'], 'atividade_id' => $a['atividade_id'], 'atividade' => $a['nome'], 'faltam' => 0];
                $faltam["{$l['dia']} {$a['atividade_id']}"]['faltam'] += $vagas;
            }
        }
        $semLugar = array_filter(array_keys($gente), static fn(int $id) => ($retrato->lugares()[$id] ?? []) === []);
        return ['linhas' => $linhas, 'faltam' => array_values($faltam), 'totais' => array_values($totais), 'pessoas' => count($gente), 'sem_lugar' => count($semLugar)];
    }

    /**
     * When each person said that they can come.
     *
     * @param int|null $soEsta candidatura_id: only this person
     * @return array<int, list<array{inicio: string, fim: string, nota: ?string}>> by candidatura_id
     */
    public static function quando(Banco $banco, int $rodadaId, ?int $soEsta = null): array
    {
        $quando = [];
        [$so, $valores] = $soEsta === null ? ['', [$rodadaId]] : [' AND c.candidatura_id = ?', [$rodadaId, $soEsta]];
        foreach ($banco->linhas('SELECT d.candidatura_id, d.inicio, d.fim, d.nota FROM voluntario_disponibilidade d JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ?' . $so . ' ORDER BY d.inicio', $valores) as $q) {
            $quando[$q['candidatura_id']][] = array_diff_key($q, ['candidatura_id' => 0]);
        }
        return $quando;
    }

    /**
     * Each person with "livre", the days on which they can come and have no line.
     *
     * @param array<int, array<string, mixed>> $gente see Retratos::gente()
     * @param array<int, list<array{inicio: string, fim: string, nota: ?string}>> $quando see quando()
     * @return array<int, array<string, mixed>> by candidatura_id, in the same order
     */
    public static function comOsDiasLivres(Retrato $retrato, array $gente, array $quando): array
    {
        foreach ($gente as $id => $p) {
            $ocupados = array_map(static fn(int $d) => $retrato->linhas()[$d]['dia'], $retrato->lugares()[$id] ?? []);
            $gente[$id] = $p + ['livre' => Alocacoes::livre($retrato->rodada, $quando[$id] ?? [], $ocupados)];
        }
        return $gente;
    }

    /** One person with "lugares", the lines they are on. */
    public static function comOsLugares(Retrato $retrato, array $pessoa): array
    {
        $id = $pessoa['candidatura_id'];
        return $pessoa + ['lugares' => array_map(static function (int $d) use ($retrato, $id): array {
            $l = $retrato->linhas()[$d];
            return ['demanda_id' => $d, 'tipo' => $l['tipo'], 'dia' => $l['dia'], 'inicio' => $retrato->inicio($id, $d), 'fim' => $l['fim'], 'atividades' => array_column($l['atividades'], 'nome'), 'avisos' => self::avisos($retrato, $id, $d)];
        }, $retrato->lugares()[$id] ?? [])];
    }

    /** @return string[] what is not right about this person on this line, in words; what nobody may accept comes first */
    private static function avisos(Retrato $retrato, int $candidaturaId, int $demandaId): array
    {
        return [...array_filter([$retrato->impede($candidaturaId, $demandaId)]), ...$retrato->avisos($candidaturaId, $demandaId)];
    }
}
