<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\ArvoreAtividades;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Historico;
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\Papel;
use Baja\Voluntario\Programas;
use Baja\Voluntario\RegistroCadastro;
use Baja\Voluntario\RelacoesEquipe;
use Baja\Voluntario\ResultadoRelacao;
use DateTimeImmutable;

/**
 * Copies everything a selection needs (BAJAAPP-119): the round with its hours,
 * the demand, the rules, and what is known about each person. A run stores
 * these copies, so it can be explained and done again months later, when
 * people and rules have changed.
 *
 * NO NAMES AND NO CONTACTS in the copies: a person is their random code.
 *
 * What has a date (rank, standing, credentials, seats) is asked for the first
 * day of the round. A person may have several records that were joined, and
 * counts once.
 *
 * However many people there are, the number of queries is the same.
 */
final class Entrada
{
    /** States of somebody who still wants the round, and whom nobody refused. */
    private const DISPUTAM = [
        EstadoCandidatura::INSCRITO, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::NAO_ELEGIVEL, EstadoCandidatura::SELECIONADO, EstadoCandidatura::LISTA_DE_ESPERA,
        EstadoCandidatura::NAO_SELECIONADO, EstadoCandidatura::CONFIRMADO,
    ];

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Programas $programas)
    {
    }

    /**
     * @param array<string, mixed> $rodada its row, see AcessoRodada
     * @param array<string, mixed> $regras a definition, already checked
     * @return array{rodada: array<string, mixed>, demanda: list<array<string, mixed>>, regras: array<string, mixed>, cargos: array<string, string>}
     *         demanda: the lines, and the default activity of each day, which has padrao => true. cargos: names by code, for the reasons
     */
    public function configuracao(array $rodada, array $regras): array
    {
        return [
            'rodada' => [
                'rodada_id' => (int) $rodada['rodada_id'], 'conclusao' => $rodada['conclusao'], 'inicio' => $rodada['inicio'], 'fim' => $rodada['fim'], 'evento_id' => $rodada['evento_id'],
                'limite' => $rodada['limite_pessoas'] === null ? null : (int) $rodada['limite_pessoas'],
                'horas' => $rodada['dia_comeca'] === null ? null : [substr($rodada['dia_comeca'], 0, 5), substr($rodada['dia_termina'], 0, 5)],
            ],
            // Not who is on each line now, nor what the note says: neither changes who fits.
            'demanda' => array_map(
                static fn(array $l) => array_diff_key($l, ['ocupadas' => 0, 'nota' => 0, 'estado' => 0, 'tipo' => 0]) + ($l['tipo'] === LinhasDemanda::PADRAO ? ['padrao' => true] : []),
                array_values((new LinhasDemanda($this->banco))->daRodada($rodada, soAbertas: true, tipos: [LinhasDemanda::PEDIDA, LinhasDemanda::PADRAO]))
            ),
            'regras' => $regras,
            'cargos' => $this->nomesDosCargos((string) $rodada['programa_id']),
        ];
    }

    /** Two configurations with the same fingerprint decide the same. The names of activities and ranks are left out: correcting a spelling undoes no approval. */
    public static function impressao(array $dados): string
    {
        $semNomes = static function (array $a) use (&$semNomes): array {
            unset($a['nome']);
            return array_map(static fn(mixed $v) => is_array($v) ? $semNomes($v) : $v, $a);
        };
        $dados['demanda'] = $semNomes($dados['demanda'] ?? []);
        unset($dados['cargos']);
        return self::sha($dados);
    }

    public static function sha(array $dados): string
    {
        return hash('sha256', json_encode($dados, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<string, string> */
    private function nomesDosCargos(string $programa): array
    {
        $programas = $this->cadastros->programaEAcima($programa);
        return array_column($this->banco->linhas('SELECT codigo, nome FROM cargo WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY codigo', $programas), 'nome', 'codigo');
    }

    /**
     * What Motor needs to know about each candidate.
     *
     * @return array<int, array{codigo: string, comite: bool, cadastro: ?string, cpf_em_conflito: bool, relacao: array{resultado: string, equipes: string[], atividades: int[]}|null, fatos: array<string, mixed>, periodos: list<array{0: string, 1: string}>, preferencia: array<int, int>, experiencia: array<int, int>, pedido: int}>
     *         by candidatura_id. comite: they are Comitê at this round's event, see Papel. relacao: what HR decided about their answer on teams, see relacoes(). pedido: 1 is the first request of a head judge that was written down, 0: none
     */
    public function pessoas(array $rodada, array $configuracao): array
    {
        $ajustes = $configuracao['regras']['ajustes'];
        $programa = (string) $rodada['programa_id'];
        $dia = (string) $rodada['inicio'];
        $candidatos = $this->candidatos((int) $rodada['rodada_id']); // person => candidatura_id
        if ($candidatos === []) {
            return [];
        }
        $ids = array_values($candidatos);
        $programas = $this->cadastros->programaEAcima($programa);
        $codigos = $this->mapa('SELECT d.raiz AS k, p.codigo AS v FROM dono d JOIN pessoa p ON p.pessoa_id = d.raiz WHERE d.pessoa_id = d.raiz');
        $socios = $this->mapa('SELECT d.raiz AS k, MAX(p.sae_associado) AS v FROM dono d JOIN pessoa p USING (pessoa_id) GROUP BY d.raiz');
        $cadastros = array_column($this->cadastrosVale($programa), null, 'raiz');
        $cargos = array_column($this->banco->linhas(Pessoas::DONO . ', cargos AS (' . FichaPessoa::cargosSql(Banco::marcas($programas)) . ') SELECT raiz, codigo, ordem FROM cargos WHERE lugar = 1', [...$programas, $dia, $dia]), null, 'raiz');
        $situacoes = $this->mapa(
            'SELECT raiz AS k, situacao AS v FROM (SELECT d.raiz, s.situacao, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY s.inicio DESC, s.situacao_id DESC) AS lugar
             FROM pessoa_situacao s JOIN dono d USING (pessoa_id) WHERE s.programa_id IN (' . Banco::marcas($programas) . ') AND s.inicio <= ? AND (s.expira_em IS NULL OR s.expira_em >= ?)) t WHERE lugar = 1',
            [...$programas, $dia, $dia]
        );
        $formacoes = array_column($this->banco->linhas(
            Pessoas::DONO . ' SELECT d.raiz, ' . FichaPessoa::formadoSql((int) substr($dia, 0, 4)) . " AS formado, MIN(CASE WHEN f.nivel = 'graduacao' AND COALESCE(f.concluida, 1) = 1 THEN f.ano_conclusao END) AS ano
             FROM pessoa_formacao f JOIN dono d USING (pessoa_id) GROUP BY d.raiz"
        ), null, 'raiz');
        $comites = $this->grupos('SELECT d.raiz AS k, c.abrangencia AS v FROM pessoa_comite s JOIN dono d USING (pessoa_id) JOIN comite c USING (comite_id)
            WHERE c.programa_id IN (' . Banco::marcas($familia = $this->familia($programa)) . ') AND s.inicio <= ? AND (s.fim IS NULL OR s.fim >= ?)', [...$familia, $dia, $dia]);
        $credenciais = $this->grupos('SELECT d.raiz AS k, t.codigo AS v FROM pessoa_credencial s JOIN dono d USING (pessoa_id) JOIN tipo_credencial t USING (tipo_credencial_id)
            WHERE t.programa_id IN (' . Banco::marcas($programas) . ') AND s.inicio <= ? AND (s.fim IS NULL OR s.fim >= ?)', [...$programas, $dia, $dia]);
        $historicos = $this->historicos($familia);
        // The number people declared in earlier years, before the profile had a history. The same one their own page shows (HistoricoProprio).
        $participacoes = $this->mapa('SELECT d.raiz AS k, MAX(q.quantidade) AS v FROM pessoa_participacoes q JOIN dono d USING (pessoa_id) WHERE q.programa_id IN (' . Banco::marcas($familia) . ') GROUP BY d.raiz', $familia);
        $relatorios = $this->relatorios($rodada, $ajustes['rodadas_de_relatorio'], $historicos);
        $deFora = $ajustes['rodada_anterior'] === null ? [] : $this->deFora($ajustes['rodada_anterior']);
        $pedidos = $this->pedidos((int) $rodada['rodada_id']);
        $periodos = $this->grupos('SELECT candidatura_id AS k, inicio, fim FROM voluntario_disponibilidade WHERE candidatura_id IN (' . Banco::marcas($ids) . ') ORDER BY candidatura_id, inicio', $ids, static fn(array $l) => [$l['inicio'], $l['fim']]);
        $preferencias = [];
        foreach ($this->banco->linhas('SELECT candidatura_id, atividade_id, ordem FROM voluntario_preferencia WHERE candidatura_id IN (' . Banco::marcas($ids) . ') ORDER BY candidatura_id, ordem', $ids) as $l) {
            $preferencias[$l['candidatura_id']][(int) $l['atividade_id']] = (int) $l['ordem'];
        }
        $doPrograma = $this->credenciaisDo($programas);
        $arvore = $this->cadastros->arvoreDoCatalogo();
        $atividades = $this->atividades($rodada);
        $relacoes = $this->relacoes($programa, $atividades, $arvore);
        $noComite = Papel::comites($this->banco, (int) $rodada['rodada_id']);

        $pessoas = [];
        foreach ($candidatos as $raiz => $candidaturaId) {
            $valem = Historico::valem($historicos[$raiz] ?? [], $ajustes['certeza']);
            $porAtividade = $arvore->experiencia($valem);
            $experiencia = array_filter(array_map(static fn(mixed $catalogo) => $porAtividade[(int) $catalogo] ?? 0, $atividades));
            $participou = (int) ($participacoes[$raiz] ?? 0);
            $f = $formacoes[$raiz] ?? ['formado' => null, 'ano' => null];
            $formado = $f['formado'] === null ? null : (int) $f['formado'];
            $ano = $formado === 0 ? 0 : ($f['ano'] === null ? null : (int) $f['ano']);
            $r = $relatorios[$raiz] ?? ['designados' => 0, 'no_prazo' => 0, 'sem_resultado' => 0];
            $quando = $periodos[$candidaturaId] ?? [];
            $fatos = [
                'formado' => $formado, 'anos_formado' => $ano === null || $formado === null ? null : ($formado === 0 ? 0 : (int) substr($dia, 0, 4) - $ano), 'ano_formatura' => $formado === null ? null : $ano,
                'situacao' => $situacoes[$raiz] ?? FichaPessoa::SITUACAO_PADRAO,
                'cargo' => $cargos[$raiz]['codigo'] ?? null, 'cargo_ordem' => isset($cargos[$raiz]) ? (int) $cargos[$raiz]['ordem'] : null,
                'comite_nacional' => (int) in_array('nacional', $comites[$raiz] ?? [], true), 'comite_regional' => (int) in_array('regional', $comites[$raiz] ?? [], true),
                'eventos' => max($participou, self::quantosEventos($valem)), 'eventos_confirmados' => self::quantosEventos(Historico::valem($historicos[$raiz] ?? [], [Historico::CONFIRMADO])),
                'participacoes_declaradas' => $participou, 'novato' => self::novato($historicos[$raiz] ?? [], $participou, (bool) ($cadastros[$raiz]['nunca'] ?? false)),
                'relatorios_designados' => $r['designados'], 'relatorios_no_prazo' => $r['no_prazo'],
                'relatorios_em_dia' => match (true) {
                    $r['no_prazo'] + $r['sem_resultado'] < $r['designados'] || $r['designados'] === 0 => 0,
                    $r['sem_resultado'] > 0 => null,
                    default => 1,
                },
                ...self::dias($configuracao['rodada'], $quando, $ajustes['dias_escassos']),
                'ficou_de_fora' => (int) isset($deFora[$raiz]), 'pedido_do_chefe' => (int) isset($pedidos[$raiz]), 'sae_associado' => ($socios[$raiz] ?? null) === null ? null : (int) $socios[$raiz],
            ];
            foreach ($doPrograma as $codigo => $nome) {
                $fatos[Fatos::daCredencial((string) $codigo)] = (int) in_array((string) $codigo, $credenciais[$raiz] ?? [], true);
            }
            $pessoas[$candidaturaId] = [
                'codigo' => (string) $codigos[$raiz], 'comite' => isset($noComite[$raiz]), 'cadastro' => $cadastros[$raiz]['estado'] ?? null, 'cpf_em_conflito' => (bool) ($cadastros[$raiz]['em_conflito'] ?? false), 'relacao' => $relacoes[$raiz] ?? null, 'fatos' => $fatos,
                'periodos' => $quando, 'preferencia' => $preferencias[$candidaturaId] ?? [], 'experiencia' => $experiencia, 'pedido' => $pedidos[$raiz] ?? 0,
            ];
        }
        ksort($pessoas);
        return $pessoas;
    }

    /** @return array<string, string> code => name, of the program and those above it */
    public function credenciaisDo(array $programas): array
    {
        return array_column($this->banco->linhas('SELECT codigo, nome FROM tipo_credencial WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY codigo', $programas), 'nome', 'codigo');
    }

    /**
     * One sign-up for each person, of whoever sent one. Somebody HR refused on
     * any of their records is out.
     *
     * @return array<int, int> person => candidatura_id
     */
    private function candidatos(int $rodadaId): array
    {
        $disputam = array_column(self::DISPUTAM, 'value');
        $candidatos = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT d.raiz, c.candidatura_id, c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             WHERE c.rodada_id = ? AND i.estado = 'enviada' ORDER BY d.raiz, c.estado = 'desistiu', c.estado <> 'recusado', i.enviada_em DESC, c.candidatura_id",
            [$rodadaId]
        ) as $l) {
            $candidatos[(int) $l['raiz']] ??= in_array($l['estado'], $disputam, true) ? (int) $l['candidatura_id'] : 0;
        }
        return array_filter($candidatos);
    }

    /** The registration that counts for each person, whether they ticked "Nunca participei" in it, and whether HR still has to solve their CPF (as in AnaliseCadastros). */
    private function cadastrosVale(string $programa): array
    {
        return $this->banco->linhas(
            Pessoas::DONO . ', vale AS (
                SELECT c.estado, c.nunca_participou_em, d.raiz, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY ' . RegistroCadastro::ORDEM . ") AS lugar FROM voluntario_cadastro c JOIN dono d USING (pessoa_id) WHERE c.programa_id = ?
             ), ditos AS (
                SELECT d.raiz, p.cpf_situacao, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY p.cpf_situacao IS NULL, p.pessoa_id = d.raiz DESC, p.pessoa_id) AS lugar FROM pessoa p JOIN dono d USING (pessoa_id)
             ), pares AS (
                SELECT a.raiz AS uma, b.raiz AS outra FROM pessoa_duplicata u JOIN dono a ON a.pessoa_id = u.pessoa_a_id JOIN dono b ON b.pessoa_id = u.pessoa_b_id WHERE u.decisao IS NULL AND a.raiz <> b.raiz AND FIND_IN_SET('cpf', u.sinais) > 0
             ) SELECT v.raiz, v.estado, v.nunca_participou_em IS NOT NULL AS nunca, s.cpf_situacao = 'em_conflito' AND (v.raiz NOT IN (SELECT d.raiz FROM pessoa_documento JOIN dono d USING (pessoa_id)) OR v.raiz IN (SELECT uma FROM pares UNION SELECT outra FROM pares)) AS em_conflito
             FROM vale v JOIN ditos s ON s.raiz = v.raiz AND s.lugar = 1 WHERE v.lugar = 1",
            [$this->programas->doCadastro($programa)]
        );
    }

    /** @param array<string, mixed> $rodada its row @return array<int, array{resultado: string, equipes: string[], atividades: int[]}> by person, see relacoes() */
    public function relacoesDe(array $rodada): array
    {
        return $this->relacoes((string) $rodada['programa_id'], $this->atividades($rodada), $this->cadastros->arvoreDoCatalogo());
    }

    /** @return array<int, int|string> atividade_id => atividade_catalogo_id */
    private function atividades(array $rodada): array
    {
        return $this->mapa('SELECT a.atividade_id AS k, a.atividade_catalogo_id AS v FROM voluntario_atividade a WHERE a.rodada_id = ? ORDER BY a.atividade_id', [$rodada['rodada_id']]);
    }

    /**
     * What HR decided about each person's answer on teams. Whoever was never
     * asked is not here. Neither the answer nor HR's reason is copied, and
     * ties of the past (pessoa_vinculo) are not looked at.
     *
     * @param array<int, int|string> $atividades atividade_id of the round => atividade_catalogo_id
     * @return array<int, array{resultado: string, equipes: string[], atividades: int[]}> by person. resultado: RelacoesEquipe::AGUARDA, RelacoesEquipe::SEM_VINCULO or a ResultadoRelacao;
     *         equipes, atividades: what a restriction keeps them out of, the activities being those of the round (atividade_id), with everything under each
     */
    private function relacoes(string $programa, array $atividades, ArvoreAtividades $arvore): array
    {
        $relacoes = $restricoes = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . ', relacoes AS (' . RelacoesEquipe::sql() . ') SELECT r.raiz, r.resultado, r.aguarda, x.equipe, x.atividade_catalogo_id FROM relacoes r LEFT JOIN pessoa_relacao_restricao x USING (avaliacao_id) ORDER BY r.raiz, r.lugar, x.restricao_id',
            [$this->programas->doCadastro($programa)]
        ) as $l) {
            $raiz = (int) $l['raiz'];
            $relacoes[$raiz] ??= $l['resultado'] ?? ($l['aguarda'] ? RelacoesEquipe::AGUARDA : RelacoesEquipe::SEM_VINCULO); // The first one is the one that counts.
            $restricoes[$raiz]['equipes'][] = $l['equipe'];
            $restricoes[$raiz]['atividades'][] = $l['atividade_catalogo_id'];
        }
        foreach ($relacoes as $raiz => $resultado) {
            $restrito = $resultado === ResultadoRelacao::RESTRITO->value ? $restricoes[$raiz] : ['equipes' => [], 'atividades' => []];
            $fora = [];
            foreach (array_filter($restrito['atividades']) as $catalogo) {
                $fora = [...$fora, (int) $catalogo, ...$arvore->abaixoDe((int) $catalogo)];
            }
            $equipes = array_values(array_unique(array_filter($restrito['equipes'], static fn(?string $e) => $e !== null)));
            sort($equipes);
            $relacoes[$raiz] = ['resultado' => $resultado, 'equipes' => $equipes, 'atividades' => array_keys(array_filter($atividades, static fn(mixed $c) => in_array((int) $c, $fora, true)))];
        }
        return $relacoes;
    }

    /** @return string[] the program, those above it and those under it */
    private function familia(string $programa): array
    {
        return array_values(array_unique([...$this->cadastros->programaEAcima($programa), ...$this->cadastros->programasAbaixo($programa)]));
    }

    /** What stands in everybody's history. @return array<int, list<array<string, mixed>>> by person */
    private function historicos(array $programas): array
    {
        $porPessoa = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT d.raiz, h.historico_id, h.atividade_catalogo_id, h.certeza, h.evento_id, h.evento_texto, h.ano, h.dia, h.rodada_id, h.resultado FROM voluntario_historico h JOIN dono d USING (pessoa_id)
             JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE h.tipo = 'fato' AND k.programa_id IN (" . Banco::marcas($programas) . ') AND NOT EXISTS (SELECT 1 FROM voluntario_historico c WHERE c.substitui_id = h.historico_id)
             ORDER BY h.historico_id',
            $programas
        ) as $h) {
            $porPessoa[(int) $h['raiz']][] = $h;
        }
        return $porPessoa;
    }

    /**
     * How each person did in the report rounds they were assigned to. The
     * result may be in the round itself, or only in the history when it was
     * imported.
     *
     * @param string[]|null $quais "campaign/round"; null: every report round of this campaign that is over
     * @return array<int, array{designados: int, no_prazo: int, sem_resultado: int}> by person
     */
    private function relatorios(array $rodada, ?array $quais, array $historicos): array
    {
        $rodadas = $quais !== null
            ? array_map($this->idDaRodada(...), $quais)
            : array_map('intval', $this->banco->coluna("SELECT rodada_id FROM voluntario_rodada WHERE campanha_id = ? AND conclusao = 'entrega' AND fim < ? AND rodada_id <> ?", [$rodada['campanha_id'], $this->relogio->now()->format('Y-m-d'), $rodada['rodada_id']]));
        if ($rodadas === []) {
            return [];
        }
        $porPessoa = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT d.raiz, c.rodada_id, c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             WHERE c.estado IN ('selecionado', 'confirmado', 'entregue', 'entregue_atrasado', 'nao_entregue') AND c.rodada_id IN (" . Banco::marcas($rodadas) . ')',
            $rodadas
        ) as $l) {
            $porPessoa[(int) $l['raiz']][(int) $l['rodada_id']][] = EstadoCandidatura::from($l['estado'])->conclusao() === null ? null : $l['estado'];
        }
        foreach ($historicos as $raiz => $fatos) {
            foreach ($fatos as $h) {
                if ($h['rodada_id'] !== null && in_array((int) $h['rodada_id'], $rodadas, true)) {
                    $porPessoa[$raiz][(int) $h['rodada_id']][] = $h['resultado'];
                }
            }
        }
        return array_map(static function (array $rodadas): array {
            $conta = ['designados' => count($rodadas), 'no_prazo' => 0, 'sem_resultado' => 0];
            foreach ($rodadas as $resultados) {
                $resultados = array_filter($resultados);
                $conta['sem_resultado'] += (int) ($resultados === []);
                $conta['no_prazo'] += (int) ($resultados !== [] && array_diff($resultados, ['entregue']) === []);
            }
            return $conta;
        }, $porPessoa);
    }

    /** @return array<int, true> who signed up to that round and got no place */
    private function deFora(string $qual): array
    {
        return array_fill_keys(array_map('intval', $this->banco->coluna(
            Pessoas::DONO . " SELECT d.raiz FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) WHERE c.rodada_id = ? GROUP BY d.raiz
             HAVING SUM(c.estado IN ('elegivel', 'lista_de_espera', 'nao_selecionado')) > 0 AND SUM(c.estado NOT IN ('elegivel', 'lista_de_espera', 'nao_selecionado')) = 0",
            [$this->idDaRodada($qual)]
        )), true);
    }

    /** @return array<int, int> person => 1 for the first request written down, and so on */
    private function pedidos(int $rodadaId): array
    {
        $ordem = [];
        foreach ($this->banco->coluna(Pessoas::DONO . ' SELECT d.raiz FROM voluntario_pedido_chefe p JOIN dono d USING (pessoa_id) WHERE p.rodada_id = ? AND p.retirado_em IS NULL ORDER BY p.pedido_id', [$rodadaId]) as $raiz) {
            $ordem[(int) $raiz] ??= count($ordem) + 1;
        }
        return $ordem;
    }

    /** @throws Recusado NAO_EXISTE */
    private function idDaRodada(string $qual): int
    {
        [$campanha, $rodada] = explode('/', $qual, 2);
        return (int) ($this->banco->valor('SELECT r.rodada_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = ? AND r.codigo = ?', [$campanha, $rodada])
            ?? throw new Recusado(Recusado::NAO_EXISTE, "As regras falam da rodada \"$qual\", que não existe."));
    }

    /** @param list<array{0: string, 1: string}> $periodos @return array{dias_disponiveis: int, dias_inteiros: int, dias_escassos: int} */
    private static function dias(array $rodada, array $periodos, array $escassos): array
    {
        $quando = Disponibilidade::de(array_map(static fn(array $p) => ['inicio' => $p[0], 'fim' => $p[1]], $periodos));
        $conta = ['dias_disponiveis' => 0, 'dias_inteiros' => 0, 'dias_escassos' => 0];
        foreach (LinhasDemanda::dias($rodada) as $dia) {
            $depois = (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d');
            $algum = array_filter($periodos, static fn(array $p) => $p[0] < "$depois 00:00:00" && $p[1] > "$dia 00:00:00") !== [];
            $conta['dias_disponiveis'] += (int) $algum;
            $conta['dias_escassos'] += (int) ($algum && in_array($dia, $escassos, true));
            $conta['dias_inteiros'] += (int) ($rodada['horas'] === null ? $quando->cobre("$dia 00:00", "$depois 00:00") : $quando->cobre("$dia {$rodada['horas'][0]}", "$dia {$rodada['horas'][1]}"));
        }
        return $conta;
    }

    /** @param list<array{atividade: int, evento: string}> $fatos */
    /**
     * Nothing on record, no number declared before, and "Nunca participei"
     * ticked. An absence is on record too: they are not new to us.
     *
     * @return int|null null: there is nothing about them, and nobody asked. Signing up asks, so this is rare
     */
    private static function novato(array $historico, int $declaradas, bool $nunca): ?int
    {
        return match (true) {
            $historico !== [] || $declaradas > 0 => 0,
            $nunca => 1,
            default => null,
        };
    }

    private static function quantosEventos(array $fatos): int
    {
        return count(array_unique(array_column($fatos, 'evento')));
    }

    /** @return array<int, mixed> k => v, of a query that may use "dono" */
    private function mapa(string $sql, array $valores = []): array
    {
        return array_column($this->banco->linhas(Pessoas::DONO . " $sql", $valores), 'v', 'k');
    }

    /** @return array<int, list<mixed>> k => every v */
    private function grupos(string $sql, array $valores, ?callable $como = null): array
    {
        $grupos = [];
        foreach ($this->banco->linhas(Pessoas::DONO . " $sql", $valores) as $l) {
            $grupos[$l['k']][] = $como === null ? $l['v'] : $como($l);
        }
        return $grupos;
    }
}
