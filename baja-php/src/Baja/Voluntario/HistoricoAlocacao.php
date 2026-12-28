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
 * After the event, writes in each person's history what they were allocated to
 * (BAJAAPP-119), with the certainty "alocado": our records say so, and nobody
 * checked that they were there.
 *
 * One fact for each activity and day, also for a place they left in the middle
 * of the day after working there. Somebody who did not show up at a place, and
 * was replaced, has nothing about it. Doing it again adds only what is
 * missing. A fact that a person corrected or cancelled is not written again.
 * One that the allocation no longer says is counted, for a person to cancel
 * (Historico::anular): history is never undone by itself.
 */
final class HistoricoAlocacao
{
    public function __construct(private Banco $banco, private Clock $relogio, private Historico $historico, private Retratos $retratos)
    {
    }

    /** @return array{novos: int, iguais: int, sobram: int, impede: ?string} what gravar() would do: facts to write, facts already there, and facts there that the allocation no longer says. impede: in words, why it cannot yet */
    public function previa(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $c = $this->comparar($r);
        return ['novos' => count($c['novos']), 'iguais' => $c['iguais'], 'sobram' => $c['sobram'], 'impede' => $this->impede($r)];
    }

    /** @return array{novos: int, iguais: int, sobram: int} see previa() @throws Recusado ESTADO: the round is not over. Needs voluntario.approve */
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
            return ['novos' => count($c['novos']), 'iguais' => $c['iguais'], 'sobram' => $c['sobram']];
        });
    }

    /** @return array{novos: list<array{0: int, 1: array<string, mixed>}>, iguais: int, sobram: int} novos: the person, and the fact for Historico::registrar() */
    private function comparar(array $rodada): array
    {
        // What was written before, corrected or not, on any record of the person: "person activity day".
        $ja = $valem = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . " SELECT d.raiz, h.atividade_catalogo_id, h.dia, NOT EXISTS (SELECT 1 FROM voluntario_historico c WHERE c.substitui_id = h.historico_id) AS vale
             FROM voluntario_historico h JOIN dono d USING (pessoa_id) WHERE h.rodada_id = ? AND h.certeza = 'alocado' AND h.tipo = 'fato'",
            [$rodada['rodada_id']]
        ) as $h) {
            $chave = "{$h['raiz']} {$h['atividade_catalogo_id']} {$h['dia']}";
            $ja[$chave] = true;
            $valem += $h['vale'] ? [$chave => true] : [];
        }
        $ano = (int) ($this->banco->valor('SELECT ano FROM evento WHERE evento_id = ?', [$rodada['evento_id']]) ?? substr($rodada['inicio'], 0, 4));
        $retrato = $this->retratos->de($rodada);
        $novos = $agora = [];
        foreach ($this->retratos->gente($rodada) as $id => $p) {
            if (in_array(EstadoCandidatura::from($p['estado']), [EstadoCandidatura::AUSENTE, EstadoCandidatura::NAO_ENTREGUE], true)) {
                continue;
            }
            // Where they were at the end, and where they worked before somebody moved them during the day.
            foreach ([...array_map(static fn(int $d) => $retrato->linhas()[$d], $retrato->lugares()[$id] ?? []), ...$retrato->feitas($id)] as $l) {
                foreach ($l['atividades'] as $a) {
                    $chave = "{$p['pessoa_id']} {$a['atividade_catalogo_id']} {$l['dia']}";
                    if (!isset($ja[$chave]) && !isset($agora[$chave])) {
                        $novos[] = [$p['pessoa_id'], [
                            'atividade_catalogo_id' => $a['atividade_catalogo_id'], 'certeza' => Historico::ALOCADO, 'ano' => $ano, 'dia' => $l['dia'], 'rodada_id' => (int) $rodada['rodada_id'],
                            'evento_id' => $rodada['evento_id'], 'evento_texto' => $rodada['evento_id'] === null ? mb_substr((string) $rodada['campanha_nome'], 0, 100) : null,
                        ]];
                    }
                    $agora[$chave] = true;
                }
            }
        }
        return ['novos' => $novos, 'iguais' => count(array_intersect_key($agora, $ja)), 'sobram' => count(array_diff_key($valem, $agora))];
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
