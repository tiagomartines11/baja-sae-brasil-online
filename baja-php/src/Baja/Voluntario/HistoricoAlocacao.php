<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\Retratos;

/**
 * After the event, writes in each person's history what they did
 * (BAJAAPP-119), from the allocation and from who came (Presencas,
 * BAJAAPP-154). One fact for each activity and day:
 *
 *     marked "veio" or "parte"   certainty "confirmado", result "presente"
 *     marked "faltou"            nothing
 *     not marked                 certainty "alocado": our records say so, and
 *                                nobody checked that they were there
 *
 * Also for a place they left in the middle of the day after working there. A
 * mark counts even when the allocation no longer has the person there.
 *
 * DOING IT AGAIN writes only what is missing, and corrects what this class
 * wrote before and a mark now says otherwise. Two things it never touches:
 *
 *     - a fact that a PERSON corrected or cancelled: they have the last word
 *     - a fact that the allocation no longer says, when no mark says anything.
 *       It is counted, for a person to cancel (Historico::anular)
 */
final class HistoricoAlocacao
{
    /** The reason of our own corrections. By it, they are told apart from the ones of a person. */
    private const MOTIVO = 'Corrigido pela lista de presença do evento.';

    public function __construct(private Banco $banco, private Clock $relogio, private Historico $historico, private Retratos $retratos, private Presencas $presencas)
    {
    }

    /**
     * What gravar() would do.
     *
     * @return array{novos: int, mudam: int, iguais: int, sobram: int, presentes: int, ausentes: int, sem_marca: int, impede: ?string, lideres_ate: ?string, impressao: string}
     *         novos: facts to write. mudam: facts there that a mark now corrects or cancels. iguais: facts already there. sobram: facts there that the allocation no longer says
     *         presentes, ausentes and sem_marca: what was marked, one for each person, activity and day. impede: in words, why it cannot yet
     *         lideres_ate: who led an activity may still mark, until this day; null: no longer. impressao: the same while gravar() would do the same
     */
    public function previa(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $ate = Presencas::ate($r);
        $c = $this->comparar($r);
        return self::numeros($c) + ['impede' => $this->impede($r), 'lideres_ate' => $r['conclusao'] === 'presenca' && $this->relogio->now()->format('Y-m-d') <= $ate ? $ate : null, 'impressao' => hash('sha256', json_encode($c, JSON_THROW_ON_ERROR))];
    }

    /** @return array{novos: int, mudam: int, iguais: int, sobram: int, presentes: int, ausentes: int, sem_marca: int} see previa() @throws Recusado ESTADO: the round is not over. Needs voluntario.approve */
    public function gravar(int $rodadaId, User $autor): array
    {
        return $this->banco->transacao(function () use ($rodadaId, $autor): array {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $impede = $this->impede($r);
            if ($impede !== null) {
                throw new Recusado(Recusado::ESTADO, $impede);
            }
            $c = $this->comparar($r);
            foreach ($c['novos'] as [$pessoaId, $fato]) {
                $this->historico->registrar($pessoaId, $fato, $autor->getUserId());
            }
            foreach ($c['mudam'] as [$historicoId, $mudancas]) {
                $mudancas === null
                    ? $this->historico->anular($historicoId, self::MOTIVO, $autor->getUserId())
                    : $this->historico->corrigir($historicoId, $mudancas, self::MOTIVO, $autor->getUserId());
            }
            return self::numeros($c);
        });
    }

    private static function numeros(array $c): array
    {
        return ['novos' => count($c['novos']), 'mudam' => count($c['mudam'])] + $c;
    }

    /**
     * @return array{novos: list<array{0: int, 1: array<string, mixed>}>, mudam: list<array{0: int, 1: ?array<string, mixed>}>, iguais: int, sobram: int, presentes: int, ausentes: int, sem_marca: int}
     *         novos: the person, and the fact for Historico::registrar(). mudam: the fact that stands, and what changes in it; null: it is cancelled
     */
    private function comparar(array $rodada): array
    {
        $ha = $this->escritos((int) $rodada['rodada_id']);
        $deve = $this->oQueDizer($rodada);
        $ano = (int) ($this->banco->valor('SELECT ano FROM evento WHERE evento_id = ?', [$rodada['evento_id']]) ?? substr($rodada['inicio'], 0, 4));
        $novos = $mudam = [];
        $iguais = $sobram = 0;
        foreach ($deve as $chave => $d) {
            $fato = match ($d['marca']) {
                Presencas::VEIO, Presencas::PARTE => ['certeza' => Historico::CONFIRMADO, 'resultado' => 'presente'],
                Presencas::FALTOU => null,
                default => ['certeza' => Historico::ALOCADO, 'resultado' => null],
            };
            $h = $ha[$chave] ?? null;
            if ($h !== null && $h['de_pessoa']) {
                $iguais += (int) ($fato !== null);
            } elseif ($h === null || $h['vale'] === null) {
                if ($fato !== null) {
                    $novos[] = [$d['pessoa_id'], $fato + [
                        'atividade_catalogo_id' => $d['atividade_catalogo_id'], 'ano' => $ano, 'dia' => $d['dia'], 'rodada_id' => (int) $rodada['rodada_id'],
                        'evento_id' => $rodada['evento_id'], 'evento_texto' => $rodada['evento_id'] === null ? mb_substr((string) $rodada['campanha_nome'], 0, 100) : null,
                    ]];
                }
            } elseif ($fato !== null && $fato['certeza'] === $h['vale']['certeza'] && $fato['resultado'] === $h['vale']['resultado']) {
                $iguais++;
            } else {
                $mudam[] = [(int) $h['vale']['historico_id'], $fato];
            }
        }
        foreach (array_diff_key($ha, $deve) as $h) {
            $sobram += (int) (!$h['de_pessoa'] && $h['vale'] !== null);
        }
        $marcas = array_column($deve, 'marca');
        $ausentes = count(array_keys($marcas, Presencas::FALTOU, true));
        $semMarca = count(array_keys($marcas, null, true));
        return ['novos' => $novos, 'mudam' => $mudam, 'iguais' => $iguais, 'sobram' => $sobram, 'presentes' => count($deve) - $ausentes - $semMarca, 'ausentes' => $ausentes, 'sem_marca' => $semMarca];
    }

    /**
     * What each person did, as far as we know: where the allocation has them, and what was marked.
     *
     * Somebody HR recorded as absent from the whole event is left out, except where somebody marked them on the day.
     *
     * @return array<string, array{pessoa_id: int, atividade_catalogo_id: int, dia: ?string, marca: ?string}> by "person activity day"
     */
    private function oQueDizer(array $rodada): array
    {
        $retrato = $this->retratos->de($rodada);
        $deve = [];
        foreach ($this->retratos->gente($rodada) as $id => $p) {
            if (in_array(EstadoCandidatura::from($p['estado']), [EstadoCandidatura::AUSENTE, EstadoCandidatura::NAO_ENTREGUE], true)) {
                continue;
            }
            foreach (Presencas::trabalhos($retrato, $id) as $t) {
                $catalogo = $t['atividade']['atividade_catalogo_id'];
                $deve["{$p['pessoa_id']} $catalogo {$t['dia']}"] = ['pessoa_id' => $p['pessoa_id'], 'atividade_catalogo_id' => $catalogo, 'dia' => $t['dia'], 'marca' => null];
            }
        }
        foreach ($this->presencas->daRodada((int) $rodada['rodada_id']) as $m) {
            $chave = "{$m['pessoa_id']} {$m['atividade_catalogo_id']} {$m['dia']}";
            $antes = $deve[$chave]['marca'] ?? null;
            // Two records of one person, joined later, may both have a mark. Whoever was seen there was there.
            $marca = $antes === null || $antes === Presencas::FALTOU ? $m['marca'] : $antes;
            $deve[$chave] = ['pessoa_id' => $m['pessoa_id'], 'atividade_catalogo_id' => $m['atividade_catalogo_id'], 'dia' => $m['dia'], 'marca' => $marca];
        }
        return $deve;
    }

    /**
     * What this class wrote before about the round, on any record of the person, and what became of it.
     *
     * A fact and its corrections are a chain, and only the last one stands. The chain keeps the key of its first fact: somebody of HR may have corrected the day.
     *
     * @return array<string, array{vale: ?array<string, mixed>, de_pessoa: bool}> by "person activity day". vale: the fact that stands; null when it was cancelled. de_pessoa: a person corrected or cancelled it, or it came from a spreadsheet
     */
    private function escritos(int $rodadaId): array
    {
        $ha = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . ", cadeia AS (
                SELECT historico_id AS inicio, historico_id, IF(importacao_id IS NULL, 0, 1) AS de_pessoa FROM voluntario_historico
                WHERE rodada_id = ? AND substitui_id IS NULL AND da_pessoa = 0 AND tipo = 'fato' AND (certeza = 'alocado' OR (certeza = 'confirmado' AND resultado = 'presente'))
                UNION ALL SELECT x.inicio, h.historico_id, GREATEST(x.de_pessoa, h.motivo <> ?) FROM cadeia x JOIN voluntario_historico h ON h.substitui_id = x.historico_id
             )
             SELECT d.raiz, i.atividade_catalogo_id AS atividade, i.dia, x.de_pessoa, h.historico_id, h.tipo, h.certeza, h.resultado
             FROM cadeia x JOIN voluntario_historico h USING (historico_id) JOIN voluntario_historico i ON i.historico_id = x.inicio JOIN dono d ON d.pessoa_id = i.pessoa_id
             WHERE NOT EXISTS (SELECT 1 FROM voluntario_historico c WHERE c.substitui_id = h.historico_id) ORDER BY h.historico_id",
            [$rodadaId, self::MOTIVO]
        ) as $h) {
            $chave = "{$h['raiz']} {$h['atividade']} {$h['dia']}";
            // There may be more than one chain: we cancelled a fact, and wrote it again when the mark was corrected.
            $ha[$chave] = ['vale' => $h['tipo'] === 'fato' ? $h : ($ha[$chave]['vale'] ?? null), 'de_pessoa' => (bool) $h['de_pessoa'] || ($ha[$chave]['de_pessoa'] ?? false)];
        }
        return $ha;
    }

    private function impede(array $rodada): ?string
    {
        return match (true) {
            $rodada['resultado_publicado_em'] === null => 'O resultado desta rodada não foi publicado.',
            $rodada['fim'] >= $this->relogio->now()->format('Y-m-d') => 'A rodada ainda não terminou: até lá a alocação pode mudar.',
            default => null,
        };
    }
}
