<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\RelacoesEquipe;
use DateTimeImmutable;

/**
 * What we already know, to fill in a form beforehand (BAJAAPP-119), so that
 * the person confirms instead of typing everything again.
 *
 * It answers by question code, in the format Respostas takes, so a page can
 * send back what it got. Never here: a sensitive answer; a CPF (cpf() has it
 * masked); and "I agree", which has to be given every time.
 *
 * WHICH ONE WINS. A draft is the newest thing the person typed, so it wins
 * over the record. A form sent months ago does not: the record may have been
 * corrected since.
 */
final class ValoresConhecidos
{
    /** Shown when they typed a CPF that we did not store. They are not told why (AnaliseCadastros is). */
    private const TODO_MASCARADO = '•••••••••••';

    public function __construct(private Banco $banco, private Pessoas $pessoas, private CofreCpf $cpf, private Envios $envios, private RelacoesEquipe $relacoes)
    {
    }

    /**
     * @param list<array<string, mixed>> $perguntas Formularios::perguntas()
     * @param array<string, mixed>|null  $envio     the last form of this kind they filled in, draft or sent
     * @param int|null $campanhaId for a sign-up form: the days and the order of preference already on file
     * @return array<string, mixed>
     */
    public function para(array $perguntas, int $pessoaId, string $programaId, ?array $envio, ?int $campanhaId = null): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $fatos = $this->fatos($registros, $programaId, $campanhaId);
        $dadas = $envio === null ? [] : array_column($this->envios->ler((int) $envio['envio_id']), 'valor', 'codigo');
        $valores = [];
        foreach ($perguntas as $p) {
            if ($p['sensivel'] || $p['tipo'] === 'aceite' || $p['fato'] === 'pessoa.cpf') {
                continue;
            }
            $doFato = self::paraEntrada($p, $fatos[$p['fato'] . (in_array($p['fato'], Fatos::DE_RODADA, true) ? "/{$p['rodada_id']}" : '')] ?? null);
            $daResposta = self::paraEntrada($p, $dadas[$p['codigo']] ?? null);
            $valor = ($envio['estado'] ?? null) === 'rascunho' ? $daResposta ?? $doFato : $doFato ?? $daResposta;
            if ($valor !== null) {
                $valores[$p['codigo']] = $valor;
            }
        }
        return $valores;
    }

    /** The CPF on file, masked. All masked when they typed one that is on another record. */
    public function cpf(int $pessoaId, ?string $situacao): ?string
    {
        try {
            return $this->cpf->mascarado($pessoaId) ?? ($situacao === 'em_conflito' ? self::TODO_MASCARADO : null);
        } catch (Recusado) {
            return null;
        }
    }

    /** @return array<string, mixed> fact => value, choices as a list of codigo and rotulo, or as a list of names */
    private function fatos(array $registros, string $programaId, ?int $campanhaId): array
    {
        $em = Banco::marcas($registros);
        $fatos = [];
        foreach ($this->pessoas->dados($registros[0]) as $campo => $valor) {
            $fatos["pessoa.$campo"] = $campo === 'sae_associado' && $valor !== null ? (bool) $valor : $valor;
        }
        $fatos['pessoa.tem_cpf'] = $this->cpf->tem($registros[0]) ? true : null;
        $fatos['relacao_equipes'] = $this->relacoes->texto($registros[0], $programaId);
        $fatos['pessoa.areas'] = array_map(static fn($nome) => ['rotulo' => $nome], $this->banco->coluna("SELECT DISTINCT nome FROM pessoa_area JOIN area_atuacao USING (area_id) WHERE pessoa_id IN ($em) ORDER BY nome", $registros));
        $fatos['pessoa.participacoes'] = $this->banco->valor("SELECT quantidade FROM pessoa_participacoes WHERE programa_id = ? AND pessoa_id IN ($em) ORDER BY declarado_em DESC LIMIT 1", [$programaId, ...$registros]);
        // The first degree fills "formacao", the second "formacao2", in the order they were written.
        $numerar = static function (string $grupo, array $linhas) use (&$fatos): void {
            foreach ($linhas as $i => $linha) {
                foreach ($linha as $campo => $valor) {
                    $fatos[$grupo . ($i === 0 ? '' : $i + 1) . ".$campo"] = $valor;
                }
            }
        };
        $numerar('formacao', array_map(
            static fn(array $f) => ['nivel' => ['codigo' => $f['nivel']], 'concluida' => $f['concluida'] === null ? null : (bool) $f['concluida']] + $f,
            $this->banco->linhas("SELECT nivel, curso, escola, ano_conclusao AS ano, concluida FROM pessoa_formacao WHERE pessoa_id IN ($em) ORDER BY formacao_id", $registros)
        ));
        $numerar('vinculo', array_map(
            static fn(array $v) => ['tipo' => ['codigo' => $v['tipo']]] + $v,
            $this->banco->linhas("SELECT t.codigo AS tipo, v.escola, v.equipe, v.inicio, v.fim FROM pessoa_vinculo v JOIN tipo_vinculo t USING (tipo_vinculo_id) WHERE v.pessoa_id IN ($em) AND (v.programa_id IS NULL OR v.programa_id = ?) ORDER BY v.vinculo_id", [...$registros, $programaId])
        ));
        return $fatos + ($campanhaId === null ? [] : $this->daCampanha($registros, $em, $campanhaId));
    }

    private function daCampanha(array $registros, string $em, int $campanhaId): array
    {
        $candidaturas = $this->banco->linhas(
            "SELECT c.candidatura_id, c.rodada_id, r.codigo FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id)
             WHERE i.campanha_id = ? AND c.estado <> 'desistiu' AND i.pessoa_id IN ($em)",
            [$campanhaId, ...$registros]
        );
        $fatos = $candidaturas === [] ? [] : ['rodadas' => array_map(static fn(array $c) => ['codigo' => $c['codigo']], $candidaturas)];
        foreach ($candidaturas as $c) {
            $fatos["disponibilidade/{$c['rodada_id']}"] = $this->banco->linhas('SELECT inicio, fim, nota FROM voluntario_disponibilidade WHERE candidatura_id = ? ORDER BY inicio', [$c['candidatura_id']]);
            $fatos["preferencia/{$c['rodada_id']}"] = $this->banco->linhas(
                'SELECT k.codigo FROM voluntario_preferencia p JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE p.candidatura_id = ? ORDER BY p.ordem',
                [$c['candidatura_id']]
            );
        }
        return $fatos;
    }

    /** As the question takes it; null when it does not fit any more, for example an option that is gone. */
    public static function paraEntrada(array $p, mixed $valor): mixed
    {
        if ($valor === null || $valor === '' || $valor === []) {
            return null;
        }
        if (in_array($p['tipo'], Definicao::COM_OPCOES, true)) {
            $porRotulo = array_column($p['opcoes'], 'codigo', 'rotulo');
            $codigos = array_map(static fn(array $o) => $o['codigo'] ?? $porRotulo[$o['rotulo']] ?? null, $p['tipo'] === 'escolha' ? [$valor] : $valor);
            $codigos = array_values(array_unique(array_intersect($codigos, array_column($p['opcoes'], 'codigo'))));
            return $codigos === [] ? null : ($p['tipo'] === 'escolha' ? $codigos[0] : $codigos);
        }
        return match ($p['tipo']) {
            'disponibilidade' => ['periodos' => $valor],
            'dias' => self::dias($valor),
            'numero' => is_numeric($valor) ? $valor + 0 : null,
            'sim_nao' => (bool) $valor,
            default => (string) $valor,
        };
    }

    /**
     * The same for a sensitive answer, all of it or nothing. Half of a diet,
     * confirmed without looking, would be worse than a blank.
     */
    public static function inteira(array $p, #[\SensitiveParameter] mixed $valor): mixed
    {
        $entrada = self::paraEntrada($p, $valor);
        return is_array($entrada) && is_array($valor) && count($entrada) !== count($valor) ? null : $entrada;
    }

    /** Whole days: two that touch are kept as one period. */
    private static function dias(array $periodos): array
    {
        $dias = [];
        foreach ($periodos as $p) {
            for ($dia = new DateTimeImmutable(substr($p['inicio'], 0, 10)); $dia->format('Y-m-d H:i:s') < $p['fim']; $dia = $dia->modify('+1 day')) {
                $dias[] = $dia->format('Y-m-d');
            }
        }
        return array_values(array_unique($dias));
    }
}
