<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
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
 * extra place that HR made by hand for one person, and it exists only while
 * somebody is on it: with nobody, it reads as closed. Only the first one is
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
             WHERE d.rodada_id = ?' . ($soAbertas ? " AND d.estado = 'aberta' AND (d.tipo <> 'mao' OR EXISTS (SELECT 1 FROM voluntario_alocacao a WHERE a.demanda_id = d.demanda_id AND a.encerrada_em IS NULL))" : '') . ($soEsta === null ? '' : ' AND d.demanda_id = ?') . ($tipos === null ? '' : ' AND d.tipo IN (' . Banco::marcas($tipos) . ')') . ' ORDER BY d.demanda_id',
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
                'tipo' => $l['tipo'], 'quantidade' => $l['quantidade'] === null ? null : (int) $l['quantidade'], 'ocupadas' => (int) $l['ocupadas'], 'estado' => self::estado($l),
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

    /**
     * Every line of the round, of any kind, some days later or earlier, with its own hours.
     *
     * @param array<string, mixed> $antes, $depois its row before and after it moved
     */
    public function mover(array $antes, array $depois, int $dias, ?int $autorId, string $agora): void
    {
        $linhas = $this->daRodada($antes);
        $this->banco->executar('UPDATE voluntario_demanda SET dia = dia + INTERVAL ? DAY, inicio = inicio + INTERVAL ? DAY, fim = fim + INTERVAL ? DAY WHERE rodada_id = ? AND dia IS NOT NULL', [$dias, $dias, $dias, $antes['rodada_id']]);
        foreach ($linhas as $id => $l) {
            $this->registrar($depois, $id, $l, $autorId, $agora);
        }
    }

    private static function resumo(array $l): array
    {
        return [
            'atividades' => array_column($l['atividades'], 'nome'), 'dia' => $l['dia'], 'horas' => $l['horas_proprias'] ? substr($l['inicio'], 11, 5) . '-' . substr($l['fim'], 11, 5) : null, 'quantidade' => $l['quantidade'],
            'comite' => $l['comite'], 'cargo' => $l['cargo']['nome'] ?? null, 'cargo_exato' => $l['cargo']['exato'] ?? false, 'credencial' => $l['credencial']['nome'] ?? null, 'nota' => $l['nota'], 'estado' => $l['estado'],
        ];
    }

    /** An extra place is there only while somebody is on it. @param array{tipo: string, ocupadas: int|string, estado: string} $linha */
    public static function estado(array $linha): string
    {
        return $linha['tipo'] === self::MAO && (int) $linha['ocupadas'] === 0 ? 'fechada' : $linha['estado'];
    }

    /** May one more person go there? */
    public static function temVaga(array $linha): bool
    {
        return $linha['estado'] === 'aberta' && ($linha['quantidade'] === null || $linha['ocupadas'] < $linha['quantidade']);
    }

    /**
     * Checks a day and hours that somebody typed.
     *
     * @return array{0: ?string, 1: ?string} the hours of its own, as they are stored; both null for the normal day
     * @throws Recusado VALOR_INVALIDO, or ESTADO: no hours typed, and the round has no normal day yet
     */
    public static function horas(array $rodada, mixed $dia, mixed $inicio, mixed $fim): array
    {
        if ($rodada['conclusao'] === 'entrega') {
            return $dia === null && $inicio === null && $fim === null ? [null, null] : throw new Recusado(Recusado::VALOR_INVALIDO, 'Numa rodada de relatórios a demanda não tem dia nem horas.');
        }
        if (!is_string($dia) || !Datas::valida($dia) || $dia < $rodada['inicio'] || $dia > $rodada['fim']) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha um dia da rodada.');
        }
        if ($inicio === null && $fim === null) {
            if ($rodada['dia_comeca'] === null) {
                throw new Recusado(Recusado::ESTADO, "A rodada \"{$rodada['nome']}\" ainda não tem as horas de um dia normal. Informe-as nos ajustes da rodada, ou dê a esta linha o seu próprio início e fim.");
            }
            return [null, null];
        }
        foreach ([$inicio, $fim] as $hora) {
            if (!is_string($hora) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $hora) !== 1 || $inicio === $fim) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'As horas da linha são HH:MM, início e fim, e diferentes. Deixe as duas vazias para usar as do dia normal.');
            }
        }
        $ate = $fim > $inicio ? $dia : (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d');
        return ["$dia $inicio:00", "$ate $fim:00"];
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

    /**
     * A line as Demandas::salvar() takes it, on another day.
     *
     * @param array<int, int>|null $atividades which activity takes the place of each one; null: the same
     * @return array<string, mixed>
     */
    public static function comoDados(array $linha, ?string $dia, ?array $atividades = null): array
    {
        return [
            'atividades' => array_map(static fn(array $a) => $atividades === null ? $a['atividade_id'] : $atividades[$a['atividade_id']], $linha['atividades']), 'quantidade' => $linha['quantidade'], 'dia' => $dia,
            'inicio' => $linha['horas_proprias'] ? substr($linha['inicio'], 11, 5) : null, 'fim' => $linha['horas_proprias'] ? substr($linha['fim'], 11, 5) : null,
            'comite' => $linha['comite'], 'cargo_id' => $linha['cargo']['cargo_id'] ?? null, 'cargo_exato' => $linha['cargo']['exato'] ?? true, 'tipo_credencial_id' => $linha['credencial']['tipo_credencial_id'] ?? null, 'nota' => $linha['nota'],
        ];
    }

    /** "Projeto + Final", for a reason or a list. */
    public static function nomes(array $linha): string
    {
        return implode(' + ', array_column($linha['atividades'], 'nome'));
    }
}
