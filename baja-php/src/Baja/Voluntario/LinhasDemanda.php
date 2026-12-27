<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use DateTimeImmutable;

/**
 * Reads the demand lines of a round, for the services that need them
 * (BAJAAPP-119). It does not ask who wants it.
 *
 * THE HOURS OF A LINE are worked out here and nowhere else: its own, or the
 * round's normal day as it is now. They are never copied into the line, so
 * a change of the normal day applies to every line that uses it.
 *
 * THREE KINDS OF LINE. "pedida" is the demand: what was planned (Demandas).
 * "padrao" is the default activity of a day (LugaresPadrao): it takes whoever
 * has nothing specific, and its number is only a maximum, or none. "mao" is one
 * extra place that HR made by hand for one person. Only the first one is
 * demand, so whoever counts what is needed or missing asks for that kind.
 */
final class LinhasDemanda
{
    public const PEDIDA = 'pedida';
    public const PADRAO = 'padrao';
    public const MAO = 'mao';

    public function __construct(private Banco $banco)
    {
    }

    /**
     * @param array<string, mixed> $rodada its row
     * @param bool $soAbertas without the lines that are no longer needed
     * @param string[]|null $tipos only these kinds; null: all
     * @return array<int, array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, horas_proprias: bool, tipo: string, quantidade: ?int, ocupadas: int, estado: string,
     *         comite: bool, cargo: array{cargo_id: int, codigo: string, nome: string, ordem: int, exato: bool}|null, credencial: array{tipo_credencial_id: int, codigo: string, nome: string}|null,
     *         atividades: list<array{atividade_id: int, atividade_catalogo_id: int, codigo: string, nome: string}>, nota: ?string}> by demanda_id, by day and hour. quantidade: null for a default activity without a maximum. comite: asks for whoever is Comitê at the event (Papel); cargo is null then, which does not mean "any"
     */
    public function daRodada(array $rodada, bool $soAbertas = false, ?int $soEsta = null, ?array $tipos = null): array
    {
        $linhas = $this->banco->linhas(
            'SELECT d.*, k.codigo AS cargo_codigo, k.nome AS cargo_nome, k.ordem AS cargo_ordem, t.codigo AS credencial_codigo, t.nome AS credencial_nome,
                (SELECT COUNT(*) FROM voluntario_alocacao a WHERE a.demanda_id = d.demanda_id AND a.encerrada_em IS NULL) AS ocupadas
             FROM voluntario_demanda d LEFT JOIN cargo k USING (cargo_id) LEFT JOIN tipo_credencial t USING (tipo_credencial_id)
             WHERE d.rodada_id = ?' . ($soAbertas ? " AND d.estado = 'aberta'" : '') . ($soEsta === null ? '' : ' AND d.demanda_id = ?') . ($tipos === null ? '' : ' AND d.tipo IN (' . Banco::marcas($tipos) . ')') . ' ORDER BY d.demanda_id',
            [$rodada['rodada_id'], ...($soEsta === null ? [] : [$soEsta]), ...($tipos ?? [])]
        );
        $atividades = [];
        foreach ($linhas === [] ? [] : $this->banco->linhas(
            'SELECT x.demanda_id, a.atividade_id, a.atividade_catalogo_id, c.codigo, COALESCE(a.nome, c.nome) AS nome FROM voluntario_demanda_atividade x JOIN voluntario_atividade a USING (atividade_id)
             JOIN atividade_catalogo c USING (atividade_catalogo_id) JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? ORDER BY x.demanda_id, x.ordem',
            [$rodada['rodada_id']]
        ) as $a) {
            $atividades[$a['demanda_id']][] = ['atividade_id' => (int) $a['atividade_id'], 'atividade_catalogo_id' => (int) $a['atividade_catalogo_id'], 'codigo' => $a['codigo'], 'nome' => $a['nome']];
        }
        $lidas = [];
        foreach ($linhas as $l) {
            [$inicio, $fim] = $l['inicio'] !== null ? [$l['inicio'], $l['fim']] : self::diaNormal($rodada, $l['dia']);
            $lidas[(int) $l['demanda_id']] = [
                'demanda_id' => (int) $l['demanda_id'], 'dia' => $l['dia'], 'inicio' => $inicio, 'fim' => $fim, 'horas_proprias' => $l['inicio'] !== null,
                'tipo' => $l['tipo'], 'quantidade' => $l['quantidade'] === null ? null : (int) $l['quantidade'], 'ocupadas' => (int) $l['ocupadas'], 'estado' => $l['estado'],
                'comite' => (bool) $l['pede_comite'],
                'cargo' => $l['cargo_id'] === null ? null : ['cargo_id' => (int) $l['cargo_id'], 'codigo' => $l['cargo_codigo'], 'nome' => $l['cargo_nome'], 'ordem' => (int) $l['cargo_ordem'], 'exato' => (bool) $l['cargo_exato']],
                'credencial' => $l['tipo_credencial_id'] === null ? null : ['tipo_credencial_id' => (int) $l['tipo_credencial_id'], 'codigo' => $l['credencial_codigo'], 'nome' => $l['credencial_nome']],
                'atividades' => $atividades[$l['demanda_id']] ?? [], 'nota' => $l['nota'],
            ];
        }
        uasort($lidas, static fn(array $a, array $b) => [$a['dia'], $a['inicio'], $a['demanda_id']] <=> [$b['dia'], $b['inicio'], $b['demanda_id']]);
        return $lidas;
    }

    /** Writes down what changed in a line, for its history. $antes: as daRodada() gave it, null for a new one. */
    public function registrar(array $rodada, int $demandaId, ?array $antes, ?int $autorId, string $agora, ?string $motivo = null): void
    {
        $antes = $antes === null ? null : self::resumo($antes);
        $depois = self::resumo($this->daRodada($rodada, soEsta: $demandaId)[$demandaId]);
        if ($antes !== $depois) {
            $json = static fn(array $resumo) => json_encode($resumo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->banco->inserir('voluntario_demanda_mudanca', ['demanda_id' => $demandaId, 'antes' => $antes === null ? null : $json($antes), 'depois' => $json($depois), 'autor_id' => $autorId, 'criado_em' => $agora, 'motivo' => $motivo]);
        }
    }

    private static function resumo(array $l): array
    {
        return [
            'atividades' => array_column($l['atividades'], 'nome'), 'dia' => $l['dia'], 'horas' => $l['horas_proprias'] ? substr($l['inicio'], 11, 5) . '-' . substr($l['fim'], 11, 5) : null, 'quantidade' => $l['quantidade'],
            'comite' => $l['comite'], 'cargo' => $l['cargo']['nome'] ?? null, 'cargo_exato' => $l['cargo']['exato'] ?? false, 'credencial' => $l['credencial']['nome'] ?? null, 'nota' => $l['nota'], 'estado' => $l['estado'],
        ];
    }

    /** @return array{0: ?string, 1: ?string} the normal day of the round on this date; both null when there is no date, or HR has not set the hours */
    public static function diaNormal(array $rodada, ?string $dia): array
    {
        return $dia === null || $rodada['dia_comeca'] === null ? [null, null] : ["$dia {$rodada['dia_comeca']}", "$dia {$rodada['dia_termina']}"];
    }

    /** @return string[] AAAA-MM-DD, every day of the round */
    public static function dias(array $rodada): array
    {
        $dias = [];
        for ($dia = new DateTimeImmutable($rodada['inicio']); $dia->format('Y-m-d') <= $rodada['fim']; $dia = $dia->modify('+1 day')) {
            $dias[] = $dia->format('Y-m-d');
        }
        return $dias;
    }

    /** "Projeto + Final", for a reason or a list. */
    public static function nomes(array $linha): string
    {
        return implode(' + ', array_column($linha['atividades'], 'nome'));
    }
}
