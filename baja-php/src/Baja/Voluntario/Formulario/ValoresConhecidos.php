<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use DateTimeImmutable;

/**
 * What we already know, to fill in a form beforehand (BAJAAPP-119), so that
 * the person confirms instead of typing everything again.
 *
 * It answers by question code, in the format Respostas takes, so a page can
 * send back what it got. Never here: a sensitive answer, and "I agree", which
 * has to be given every time.
 *
 * WHICH ONE WINS. A draft is the newest thing the person typed, so it wins
 * over the days and the preferences on record. A form that was sent does not:
 * HR may have corrected the record since, or the person their shirt size.
 */
final class ValoresConhecidos
{
    public function __construct(private Banco $banco, private Pessoas $pessoas, private Envios $envios)
    {
    }

    /**
     * @param list<array<string, mixed>> $perguntas Formularios::perguntas()
     * @param array<string, mixed>|null  $envio     the last form of this kind they filled in, draft or sent
     * @return array<string, mixed>
     */
    public function para(array $perguntas, int $pessoaId, int $campanhaId, ?array $envio): array
    {
        $fatos = $this->fatos($this->pessoas->registros($pessoaId), $campanhaId);
        if (in_array(Fatos::CAMISETA, array_column($perguntas, 'fato'), true)) {
            $fatos[Fatos::CAMISETA] = ['codigo' => $this->pessoas->dados($pessoaId)['camiseta'] ?? ''];
        }
        $dadas = $envio === null ? [] : array_column($this->envios->ler((int) $envio['envio_id']), 'valor', 'codigo');
        $valores = [];
        foreach ($perguntas as $p) {
            if ($p['sensivel'] || $p['tipo'] === 'aceite') {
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

    /** @return array<string, mixed> fact, and its round => what is on record for this campaign, choices as a list of codigo */
    private function fatos(array $registros, int $campanhaId): array
    {
        $em = Banco::marcas($registros);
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
