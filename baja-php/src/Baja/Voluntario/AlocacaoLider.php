<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\AlcadaLider;
use Baja\Voluntario\Alocacao\Contagem;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Alocacao\Retratos;

/**
 * The allocation for who leads an activity (BAJAAPP-174): who works there on
 * each day, and moving them among the activities this person leads.
 *
 *     Segurança (Leo leads it)     Ana, Bia in Tenda 1;  Caio in Tenda 2
 *     Leo moves Ana to Tenda 2, or swaps Bia and Caio
 *
 * The changes are the ones of Alocacoes, which checks everything. What a
 * leader may do is in AlcadaLider. Here is only what their page needs.
 *
 * WHO. Whoever leads something in the round. Whoever may write the demand of
 * the whole program reads all of it here, and changes only what they lead: HR
 * has its own page for the rest.
 *
 * THE TELEPHONE is there only for who confirmed that they are coming, as in
 * Candidatos::daAtividade().
 *
 * @phpstan-import-type Feito from Alocacoes
 */
final class AlocacaoLider
{
    public function __construct(private Banco $banco, private Clock $relogio, private Retratos $retratos, private Demandas $demandas, private Alocacoes $alocacoes)
    {
    }

    /** Does this user lead something in this round? @param array<string, mixed> $rodada its row */
    public function lidera(array $rodada, User $usuario): bool
    {
        return AlcadaLider::suas($this->banco, $rodada, $usuario) !== [];
    }

    /**
     * The whole round, by day. Empty until the result is published.
     *
     * @return array{rodada_id: int, nome: string, campanha: string, inicio: string, fim: string, porque: ?string, atividades: list<array{atividade_id: int, nome: string, nivel: int, lidera: bool}>,
     *         dias: list<array{dia: ?string, atividades: list<array{atividade_id: int, conta: ?string, no_padrao: int, pessoas: list<array{candidatura_id: int, demanda_id: int, nome: string, apelido: ?string, papel: ?string, estado: string, telefone: ?string, lugar_inicio: ?string, inicio: ?string, fim: ?string, porque: ?string}>}>}>}
     *         porque: in words, why nobody can be moved now; null: they can. Of a person: why this one cannot
     *         atividades: what they lead and what is below, a tree in order. lidera: false for what only the demand of the program lets them read
     *         dias: only with something to show, and each only with the activities that have somebody, or that somebody was asked for. conta: "4 de 5", see Contagem. lugar_inicio: when the place begins. inicio: from when this person is there, later when they came from another during the day
     * @throws \Baja\Pessoa\Recusado SEM_PERMISSAO, also when there is no such round
     */
    public function quadro(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId) ?? throw AcessoRodada::recusar();
        $suas = AlcadaLider::suas($this->banco, $r, $leitor);
        $tudo = AcessoRodada::pode($r, $leitor, Permission::VOLUNTARIO_DEMAND);
        if ($suas === [] && !$tudo) {
            throw AcessoRodada::recusar();
        }
        $atividades = array_values(array_filter($this->demandas->arvore($rodadaId), static fn(array $a) => $tudo || in_array($a['atividade_id'], $suas, true)));
        $agora = $this->agora();
        return [
            'rodada_id' => $rodadaId, 'nome' => $r['nome'], 'campanha' => $r['campanha_nome'], 'inicio' => $r['inicio'], 'fim' => $r['fim'],
            'porque' => match (true) {
                $r['resultado_publicado_em'] === null => 'O resultado desta rodada ainda não foi publicado.',
                $suas === [] => 'Você não lidera nenhuma atividade desta rodada. O RH muda as pessoas na página da alocação.',
                default => AlcadaLider::porqueNaoAgora($this->banco, $r, $agora),
            },
            'atividades' => array_map(static fn(array $a) => ['atividade_id' => $a['atividade_id'], 'nome' => $a['nome'], 'nivel' => $a['nivel'], 'lidera' => in_array($a['atividade_id'], $suas, true)], $atividades),
            'dias' => $r['resultado_publicado_em'] === null ? [] : $this->dias($r, $leitor, array_column($atividades, 'atividade_id'), $suas, $agora),
        ];
    }

    /**
     * To another activity that they lead, on the same day and at the same hours: a place the demand asks for, if there is a free one that is right for the person, or else an extra one.
     *
     * @param Mudanca $como from Mudanca::doLider()
     * @return Feito as in Alocacoes, and contagens says how many people the activities would have
     * @throws \Baja\Pessoa\Recusado as in Alocacoes::mover() and AlcadaLider
     */
    public function mover(int $candidaturaId, int $deDemandaId, int $paraAtividadeId, Mudanca $como): array
    {
        return $this->alocacoes->mover($candidaturaId, $deDemandaId, Lugar::mesmasHoras($paraAtividadeId), $como);
    }

    /**
     * Two people take each other's place.
     *
     * @return Feito
     */
    public function trocar(int $candidaturaA, int $demandaA, int $candidaturaB, int $demandaB, Mudanca $como): array
    {
        return $this->alocacoes->trocar($candidaturaA, $demandaA, $candidaturaB, $demandaB, $como);
    }

    /**
     * When this leader last changed each of these people, for a page whose answer was lost on the way. It waits for a change that is still being saved.
     *
     * @param int[] $candidaturaIds
     * @return array<int, array{mudou: string, avisou: ?string}> by candidatura_id, only whom they changed. AAAA-MM-DD HH:MM:SS. avisou: when the person was last sent something because of this leader
     */
    public function ultimas(int $rodadaId, array $candidaturaIds, User $lider): array
    {
        return $this->banco->transacao(function () use ($rodadaId, $candidaturaIds, $lider): array {
            $r = AcessoRodada::ler($this->banco, $rodadaId, travar: true) ?? throw AcessoRodada::recusar();
            if (AlcadaLider::suas($this->banco, $r, $lider) === []) {
                throw AcessoRodada::recusar();
            }
            $ultimas = [];
            foreach ($candidaturaIds === [] ? [] : $this->banco->linhas(
                "SELECT a.candidatura_id, MAX(a.criado_em) AS mudou, (SELECT MAX(e.criado_em) FROM voluntario_alocacao_envio e WHERE e.candidatura_id = a.candidatura_id AND e.autor_id = ?) AS avisou
                 FROM voluntario_alocacao a JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ? AND a.origem = 'lider' AND a.autor_id = ? AND a.candidatura_id IN (" . Banco::marcas($candidaturaIds) . ') GROUP BY a.candidatura_id',
                [$lider->getUserId(), $rodadaId, $lider->getUserId(), ...$candidaturaIds]
            ) as $u) {
                $ultimas[(int) $u['candidatura_id']] = ['mudou' => $u['mudou'], 'avisou' => $u['avisou']];
            }
            return $ultimas;
        });
    }

    /**
     * @param int[] $mostra the activities to show, in order
     * @param int[] $suas the ones this reader leads
     * @return list<array<string, mixed>> as in quadro()
     */
    private function dias(array $rodada, User $leitor, array $mostra, array $suas, string $agora): array
    {
        $retrato = $this->retratos->de($rodada);
        $veTelefones = AcessoRodada::pode($rodada, $leitor, Permission::VOLUNTARIO_READ);
        $dias = [];
        foreach (Contagem::de($retrato) as $c) {
            $dias[(string) $c['dia']][$c['atividade_id']] = ['atividade_id' => $c['atividade_id'], 'conta' => $c['texto'], 'no_padrao' => $c['no_padrao'], 'pessoas' => []];
        }
        foreach ($this->retratos->gente($rodada) as $id => $p) {
            foreach ($retrato->lugares()[$id] ?? [] as $demandaId) {
                $l = $retrato->linhas()[$demandaId];
                $pessoa = [
                    'candidatura_id' => $id, 'demanda_id' => $demandaId, 'nome' => $p['nome'], 'apelido' => $p['apelido'], 'papel' => $p['papel']['nome'] ?? null, 'estado' => $p['estado'],
                    'telefone' => $veTelefones || EstadoCandidatura::from($p['estado'])->confirmou() ? $p['telefone'] : null,
                    'lugar_inicio' => $l['inicio'], 'inicio' => $retrato->inicio($id, $demandaId), 'fim' => $l['fim'], 'porque' => AlcadaLider::porqueFica($l, $suas, $agora),
                ];
                foreach ($l['atividades'] as $a) {
                    $dias[(string) $l['dia']][$a['atividade_id']]['pessoas'][] = $pessoa;
                }
            }
        }
        ksort($dias);
        $lista = [];
        foreach ($dias as $dia => $doDia) {
            $delas = array_values(array_filter(array_map(static fn(int $id) => $doDia[$id] ?? null, $mostra)));
            if ($delas !== []) {
                $lista[] = ['dia' => $dia === '' ? null : $dia, 'atividades' => $delas];
            }
        }
        return $lista;
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
