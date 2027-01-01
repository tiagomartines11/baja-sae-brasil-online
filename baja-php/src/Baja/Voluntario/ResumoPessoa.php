<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\Painel;
use Baja\Voluntario\Alocacao\Retratos;

/**
 * Who somebody in a round is, in one card: what opens when HR touches a name
 * on the pages of the allocation (BAJAAPP-176). Enough to choose a person for
 * a place without leaving the page.
 *
 * WHAT IT NEVER HAS, whoever asks: the CPF, what they eat, the reasons and
 * notes HR writes, and what they answered about teams. None of it is read
 * here, so that no page can show it by mistake. The full registration has its
 * own page, which decides what each user reads (AnaliseCadastros).
 */
final class ResumoPessoa
{
    public function __construct(private Banco $banco, private Pessoas $pessoas, private Retratos $retratos, private Historico $historico, private HistoricoProprio $historicoProprio)
    {
    }

    /**
     * @return array{
     *     candidatura_id: int, pessoa_id: int, nome: string, apelido: ?string, foto: ?string, papel: ?string, cargo: ?string,
     *     formacoes: list<array{nivel: string, curso: ?string, escola: ?string, ano_conclusao: ?int, concluida: ?bool}>, trabalha_em: ?string, telefone: ?string, email: ?string,
     *     fonte: string, dias: string[], lugares: list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: string[], padrao: bool}>, livre: list<array{dia: string, periodos: list<array{inicio: string, fim: string, nota: ?string}>}>,
     *     pediu: list<array{atividade_id: int, nome: string}>, trabalhou: list<array{evento: string, ano: int, atividades: string[]}>
     * }
     *     papel: what they are at the event, see Papel; cargo: the name of their rank, also of somebody who is Comitê. trabalha_em: the city of their job.
     *     fonte: where "lugares" comes from: "alocacao"; "proposta", the newest run of the selection, before the result is published; "nenhuma", before it ever ran.
     *     livre: as in Alocacoes::pessoas(). A day that is neither in lugares nor in livre is one on which they cannot come.
     *     pediu: the activities they asked for, the favourite first. trabalhou: the newest event first, without the ones where they were absent or did not deliver
     * @throws \Baja\Pessoa\Recusado SEM_PERMISSAO, also when there is no such round, or this person is not in it
     */
    public function ler(int $rodadaId, int $candidaturaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $p = $this->retratos->gente($r, [$candidaturaId])[$candidaturaId] ?? throw AcessoRodada::recusar();
        [$fonte, $lugares] = $this->lugares($r, $candidaturaId);
        $registros = $this->pessoas->registros($p['pessoa_id']);
        return array_intersect_key($p, array_flip(['candidatura_id', 'pessoa_id', 'nome', 'apelido', 'foto', 'cargo', 'telefone'])) + [
            'papel' => $p['papel']['nome'] ?? null,
            'formacoes' => array_map(static fn(array $f) => [
                'ano_conclusao' => $f['ano_conclusao'] === null ? null : (int) $f['ano_conclusao'], 'concluida' => $f['concluida'] === null ? null : (bool) $f['concluida'],
            ] + $f, $this->banco->linhas('SELECT nivel, curso, escola, ano_conclusao, concluida FROM pessoa_formacao WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY formacao_id', $registros)),
            'trabalha_em' => trim((string) $this->pessoas->dados($p['pessoa_id'])['empresa_cidade']) ?: null,
            'email' => $this->pessoas->emailPrincipal($p['pessoa_id'])['email'] ?? null,
            'fonte' => $fonte, 'dias' => $r['conclusao'] === 'entrega' ? [] : LinhasDemanda::dias($r), 'lugares' => $lugares,
            'livre' => Alocacoes::livre($r, Painel::quando($this->banco, $rodadaId, $candidaturaId)[$candidaturaId] ?? [], array_column($lugares, 'dia')),
            'pediu' => array_map(static fn(array $a) => ['atividade_id' => (int) $a['atividade_id'], 'nome' => $a['nome']], $this->banco->linhas(
                'SELECT a.atividade_id, COALESCE(a.nome, k.nome) AS nome FROM voluntario_preferencia f JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE f.candidatura_id = ? ORDER BY f.ordem',
                [$candidaturaId]
            )),
            'trabalhou' => $this->trabalhou($p['pessoa_id'], (string) $r['programa_id']),
        ];
    }

    /** @return array{0: string, 1: list<array<string, mixed>>} where the places come from, and the places */
    private function lugares(array $rodada, int $candidaturaId): array
    {
        if ($rodada['resultado_publicado_em'] !== null) {
            $fonte = 'alocacao';
            $ids = $this->banco->coluna('SELECT a.demanda_id FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE a.candidatura_id = ? AND a.encerrada_em IS NULL ORDER BY d.dia, a.alocacao_id', [$candidaturaId]);
        } else {
            $proposta = Painel::proposta($this->banco, (int) $rodada['rodada_id']);
            $fonte = $proposta === null ? 'nenhuma' : 'proposta';
            $ids = $proposta['lugares'][$candidaturaId] ?? [];
        }
        $linhas = $ids === [] ? [] : (new LinhasDemanda($this->banco))->daRodada($rodada);
        return [$fonte, array_map(static fn(int|string $id) => [
            'dia' => $linhas[$id]['dia'], 'inicio' => $linhas[$id]['inicio'], 'fim' => $linhas[$id]['fim'], 'atividades' => array_column($linhas[$id]['atividades'], 'nome'), 'padrao' => $linhas[$id]['tipo'] === LinhasDemanda::PADRAO,
        ], array_values(array_filter($ids, static fn(int|string $id) => isset($linhas[$id]))))];
    }

    /**
     * The events where they worked, each with what they did there. What was
     * written down and then did not happen is not here: Historico::valem()
     * knows that somebody recorded as absent did not work.
     */
    private function trabalhou(int $pessoaId, string $programaId): array
    {
        $vale = array_flip(array_map(static fn(array $f) => "{$f['atividade']} {$f['evento']}", Historico::valem($this->historico->vigentes($pessoaId, Historico::CERTEZAS), Historico::CERTEZAS)));
        $eventos = [];
        foreach ($this->historicoProprio->ler($pessoaId, $programaId)['fatos'] as $f) {
            $evento = Historico::evento(['evento_id' => $f['evento_codigo'], 'ano' => $f['ano'], 'evento_texto' => $f['evento']]);
            if (isset($vale["{$f['atividade_catalogo_id']} $evento"]) && !Historico::faltou($f)) {
                $eventos[$evento] ??= ['evento' => $f['evento'], 'ano' => $f['ano'], 'atividades' => []];
                $eventos[$evento]['atividades'][] = $f['atividade'] . ($f['atividade_texto'] === null ? '' : " ({$f['atividade_texto']})");
            }
        }
        return array_map(static fn(array $e) => ['atividades' => array_values(array_unique($e['atividades']))] + $e, array_values($eventos));
    }
}
