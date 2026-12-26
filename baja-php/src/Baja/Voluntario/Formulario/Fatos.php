<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\RelacoesEquipe;

/**
 * Questions whose answer fills in something the system knows about: the
 * person's profile, their days, their order of preference (BAJAAPP-119).
 *
 * WHY. HR can write any question, and the system does not understand free
 * questions. Rules (stage 3) may only use facts, never an answer read
 * directly. The answer itself is also kept, as given that day.
 *
 * What people say about themselves today replaces what was there. That is
 * the opposite of an import, which never replaces anything.
 */
final class Fatos
{
    /** These are about one round, so two questions may fill them in, one for each round. */
    public const DE_RODADA = ['disponibilidade', 'preferencia'];
    /** These only make sense in the form of a campaign. */
    public const DO_EVENTO = ['disponibilidade', 'preferencia', 'rodadas'];
    /** @var array<string, string[]> fact => types of question that can fill it in */
    private const TIPOS = [
        'pessoa.tem_cpf' => ['sim_nao'], // Not stored: a foreigner says here that they have none (CadastroVoluntario).
        'pessoa.nome' => ['texto_curto'], 'pessoa.apelido' => ['texto_curto'], 'pessoa.telefone' => ['texto_curto'], 'pessoa.empresa' => ['texto_curto'], 'pessoa.empresa_cidade' => ['texto_curto'],
        'pessoa.cpf' => ['texto_curto'], 'pessoa.sae_associado' => ['sim_nao'], 'pessoa.areas' => ['varias'], 'pessoa.participacoes' => ['numero'],
        'formacao.nivel' => ['escolha'], 'formacao.curso' => ['texto_curto'], 'formacao.escola' => ['texto_curto'], 'formacao.ano' => ['numero'], 'formacao.concluida' => ['sim_nao'],
        'vinculo.tipo' => ['escolha'], 'vinculo.escola' => ['texto_curto'], 'vinculo.equipe' => ['texto_curto'], 'vinculo.inicio' => ['data'], 'vinculo.fim' => ['data'],
        'relacao_equipes' => ['texto_longo'], // One free text, for HR to read (RelacoesEquipe). The vinculo.* above only record ties.
        'disponibilidade' => ['dias', 'disponibilidade'], 'preferencia' => ['ordem'], 'rodadas' => ['varias'],
    ];
    private const NIVEIS = ['tecnico', 'graduacao', 'especializacao', 'mestrado', 'doutorado'];
    /** Longest text each fact can hold. */
    private const TAMANHO = ['formacao.curso' => 120, 'formacao.escola' => 200, 'vinculo.escola' => 200, 'vinculo.equipe' => 200, 'relacao_equipes' => 2000, 'pessoa.cpf' => 20];

    /** Whole numbers only, between these. */
    private const INTERVALO = ['pessoa.participacoes' => [0, 200], 'formacao.ano' => [1900, 2100]];

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private CofreCpf $cpf, private FichaPessoa $ficha, private Cadastros $cadastros, private RelacoesEquipe $relacoes)
    {
    }

    /** Can this question fill in the fact it names? "formacao2.nivel" is the second degree, up to 5. */
    public static function conferir(array $p): void
    {
        $fato = self::semNumero($p['fato']);
        $tipos = self::TIPOS[$fato] ?? throw Definicao::erro($p['codigo'], 'não conheço o fato "' . $p['fato'] . '"');
        if (!in_array($p['tipo'], $tipos, true)) {
            throw Definicao::erro($p['codigo'], "o fato {$p['fato']} pede uma pergunta do tipo " . implode(' ou ', $tipos));
        }
        $opcoesDe = ['preferencia' => 'atividades', 'rodadas' => 'rodadas'][$fato] ?? null;
        if ($opcoesDe !== $p['opcoes_de']) {
            throw Definicao::erro($p['codigo'], $opcoesDe === null ? "o fato {$p['fato']} não usa \"opcoes_de\"" : "o fato {$p['fato']} pede \"opcoes_de\": \"$opcoesDe\"");
        }
        if ($fato === 'formacao.nivel' && array_diff(array_column($p['opcoes'], 'codigo'), self::NIVEIS) !== []) {
            throw Definicao::erro($p['codigo'], 'os códigos das opções precisam ser destes: ' . implode(', ', self::NIVEIS));
        }
        $cabem = self::TAMANHO[$fato] ?? (str_starts_with($fato, 'pessoa.') ? Pessoas::CAMPOS[substr($fato, 7)] ?? null : null);
        if (in_array($p['tipo'], ['texto_curto', 'texto_longo'], true) && $cabem !== null && $p['limites']['max'] > $cabem) {
            throw Definicao::erro($p['codigo'], "o fato {$p['fato']} tem até $cabem caracteres: use \"limites\": {\"max\": $cabem}");
        }
        [$menor, $maior] = self::INTERVALO[$fato] ?? [null, null];
        if ($menor !== null && (($p['limites']['min'] ?? -1) < $menor || ($p['limites']['max'] ?? PHP_INT_MAX) > $maior || ($p['limites']['inteiro'] ?? true) !== true)) {
            throw Definicao::erro($p['codigo'], "o fato {$p['fato']} é um número inteiro: use \"limites\" com \"min\" e \"max\" entre $menor e $maior");
        }
    }

    /**
     * A degree needs its level, and a tie its kind and a school or team:
     * without them the other answers would fill in nothing.
     *
     * @param string[] $fatos every fact of the form
     */
    public static function conferirGrupos(array $fatos): void
    {
        foreach (array_unique(array_map(static fn(string $f) => explode('.', $f)[0], preg_grep('/^(formacao|vinculo)/', $fatos))) as $grupo) {
            $completo = str_starts_with($grupo, 'formacao')
                ? in_array("$grupo.nivel", $fatos, true)
                : in_array("$grupo.tipo", $fatos, true) && array_intersect(["$grupo.equipe", "$grupo.escola"], $fatos) !== [];
            if (!$completo) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "O fato $grupo precisa também de " . (str_starts_with($grupo, 'formacao') ? "$grupo.nivel." : "$grupo.tipo e de $grupo.equipe ou $grupo.escola."));
            }
        }
    }

    /**
     * Writes the answers' facts about the person. The facts of a round come
     * back, for whoever has the candidacy.
     *
     * @param list<array<string, mixed>> $perguntas
     * @param array<string, mixed> $respostas from Respostas::conferir()
     * @return array{avisos: string[], cpf: ?string, rodadas: string[]|null, disponibilidade: array<int, ?Disponibilidade>, preferencia: array<int, string[]>}
     */
    public function gravar(int $pessoaId, string $programaId, array $perguntas, #[\SensitiveParameter] array $respostas): array
    {
        $deRodada = ['avisos' => [], 'cpf' => null, 'rodadas' => null, 'disponibilidade' => [], 'preferencia' => []];
        // What they say now replaces what they said before, on any of their records.
        $registros = $this->pessoas->registros($pessoaId);
        $campos = $grupos = [];
        foreach ($perguntas as $p) {
            $valor = $respostas[$p['codigo']] ?? null;
            if ($p['fato'] === null) {
                continue;
            }
            $partes = explode('.', $p['fato']) + [1 => ''];
            switch (true) {
                case $p['fato'] === 'rodadas':
                    $deRodada['rodadas'] = array_column($valor ?? [], 'codigo');
                    break;
                case $p['fato'] === 'disponibilidade':
                    $deRodada['disponibilidade'][$p['rodada_id']] = $valor;
                    break;
                case $p['fato'] === 'preferencia':
                    $deRodada['preferencia'][$p['rodada_id']] = array_column($valor ?? [], 'codigo');
                    break;
                case $valor === null:
                    break; // Left blank: what we had stays.
                case $p['fato'] === 'pessoa.cpf':
                    $deRodada['cpf'] = $this->guardarCpf($pessoaId, $valor);
                    if ($deRodada['cpf'] === 'nao_guardado') {
                        $deRodada['avisos'][] = 'Não conseguimos guardar seu CPF agora. Vamos pedir de novo mais tarde.';
                    }
                    break;
                case $p['fato'] === 'pessoa.tem_cpf':
                    break;
                case $p['fato'] === 'relacao_equipes':
                    $this->relacoes->declarar($pessoaId, $programaId, $valor);
                    break;
                case $p['fato'] === 'pessoa.areas':
                    $this->banco->executar('DELETE FROM pessoa_area WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
                    array_map(fn(array $o) => $this->ficha->adicionarArea($pessoaId, $o['rotulo']), $valor);
                    break;
                case $p['fato'] === 'pessoa.participacoes':
                    $this->ficha->declararParticipacoes($pessoaId, $programaId, (int) $valor, $this->relogio->now()->format('Y-m-d'), substituir: true);
                    break;
                case $partes[0] === 'pessoa':
                    $campos[$partes[1]] = $valor;
                    break;
                default:
                    $grupos[$partes[0]][$partes[1]] = is_array($valor) ? $valor['codigo'] : $valor;
            }
        }
        $this->pessoas->corrigir($pessoaId, $campos);
        $this->gravarFormacoes($registros, array_filter($grupos, static fn(array $g, string $n) => str_starts_with($n, 'formacao') && isset($g['nivel']), ARRAY_FILTER_USE_BOTH));
        if (preg_grep('/^vinculo/', array_map(static fn(array $p) => (string) $p['fato'], $perguntas)) !== []) {
            $this->gravarVinculos($registros, $programaId, array_filter($grupos, static fn(array $g, string $n) => str_starts_with($n, 'vinculo') && isset($g['tipo']), ARRAY_FILTER_USE_BOTH));
        }
        return $deRodada;
    }

    /** @return string informado, em_conflito (on another record: for HR, the person must not be told) or nao_guardado (no key) */
    private function guardarCpf(int $pessoaId, #[\SensitiveParameter] string $cpf): string
    {
        try {
            $this->cpf->guardar($pessoaId, $cpf, 'inscricao');
            return 'informado';
        } catch (Recusado $e) {
            if ($e->motivo === Recusado::EM_USO) {
                $this->pessoas->apontarDuplicata($pessoaId, (int) $this->cpf->buscar($cpf), ['cpf']);
                return 'em_conflito';
            }
            if ($e->motivo === Recusado::SEM_CHAVE) {
                error_log('Voluntarios: a CPF was not stored, because STORAGE_ENCRYPTION_KEY is missing or wrong');
                return 'nao_guardado';
            }
            throw $e;
        }
    }

    /** What the person says about a level replaces what we had for that level. */
    private function gravarFormacoes(array $registros, array $formacoes): void
    {
        foreach (array_unique(array_column($formacoes, 'nivel')) as $nivel) {
            $this->banco->executar('DELETE FROM pessoa_formacao WHERE nivel = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$nivel, ...$registros]);
        }
        foreach ($formacoes as $f) {
            $this->ficha->registrarFormacao($registros[0], $f['nivel'], $f['curso'] ?? null, $f['escola'] ?? null, isset($f['ano']) ? (int) $f['ano'] : null, $f['concluida'] ?? null);
        }
    }

    /** Ties declared in an earlier sign-up are replaced; those HR or an import wrote stay. */
    private function gravarVinculos(array $registros, string $programaId, array $vinculos): void
    {
        $this->banco->executar("DELETE FROM pessoa_vinculo WHERE programa_id <=> ? AND origem = 'inscricao' AND pessoa_id IN (" . Banco::marcas($registros) . ')', [$programaId, ...$registros]);
        foreach ($vinculos as $v) {
            if (isset($v['escola']) || isset($v['equipe'])) {
                $this->ficha->registrarVinculo($registros[0], $this->cadastros->idDoCodigo('tipo_vinculo', null, $v['tipo']), $programaId, array_diff_key($v, ['tipo' => 0]), 'inscricao');
            }
        }
    }

    private static function semNumero(string $fato): string
    {
        return (string) preg_replace('/^(formacao|vinculo)[2-5]\./', '$1.', $fato);
    }
}
