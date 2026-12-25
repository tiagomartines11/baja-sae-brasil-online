<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Gravacao;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use DateTimeImmutable;

/**
 * A person in a campaign and in its rounds (BAJAAPP-119): what the imports of
 * past seasons need. Sign-up itself comes in stage 2.
 */
final class Candidaturas
{
    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * The person's candidacy to a round, created with this state when there
     * is none. One that exists keeps its state.
     *
     * @return array{0: int, 1: Gravacao} its id, and what happened
     */
    public function importar(int $pessoaId, int $rodadaId, EstadoCandidatura $estado, ?int $autorId): array
    {
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $campanhaId = $this->banco->valor('SELECT campanha_id FROM voluntario_rodada WHERE rodada_id = ?', [$rodadaId])
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Rodada não encontrada.');
        $inscricaoId = $this->banco->valor('SELECT inscricao_id FROM voluntario_inscricao WHERE campanha_id = ? AND pessoa_id = ?', [$campanhaId, $pessoaId])
            ?? $this->banco->inserir('voluntario_inscricao', [
                'campanha_id' => $campanhaId, 'pessoa_id' => $pessoaId, 'estado' => 'enviada', 'origem' => 'importacao', 'criado_em' => $agora,
            ]);
        $atual = $this->banco->linha('SELECT candidatura_id, estado FROM voluntario_candidatura WHERE inscricao_id = ? AND rodada_id = ?', [$inscricaoId, $rodadaId]);
        if ($atual !== null) {
            return [(int) $atual['candidatura_id'], $atual['estado'] === $estado->value ? Gravacao::IGUAL : Gravacao::DIFERENTE];
        }
        $id = $this->banco->inserir('voluntario_candidatura', ['inscricao_id' => $inscricaoId, 'rodada_id' => $rodadaId, 'estado' => $estado->value, 'criado_em' => $agora]);
        $this->banco->inserir('voluntario_candidatura_mudanca', ['candidatura_id' => $id, 'para' => $estado->value, 'origem' => 'importacao', 'autor_id' => $autorId, 'criado_em' => $agora]);
        return [$id, Gravacao::NOVO];
    }

    /**
     * Whole days the person can work. What is already known is kept.
     *
     * @param string[] $dias AAAA-MM-DD
     */
    public function importarDias(int $candidaturaId, array $dias): Gravacao
    {
        if ($dias === []) {
            return Gravacao::IGUAL;
        }
        $novos = [];
        foreach (array_unique($dias) as $dia) {
            $inicio = new DateTimeImmutable($dia);
            $novos[$inicio->format('Y-m-d 00:00:00')] = $inicio->modify('+1 day')->format('Y-m-d 00:00:00');
        }
        ksort($novos);
        $atuais = array_column($this->banco->linhas('SELECT inicio, fim FROM voluntario_disponibilidade WHERE candidatura_id = ? ORDER BY inicio', [$candidaturaId]), 'fim', 'inicio');
        if ($atuais !== []) {
            return $atuais === $novos ? Gravacao::IGUAL : Gravacao::DIFERENTE;
        }
        foreach ($novos as $inicio => $fim) {
            $this->banco->inserir('voluntario_disponibilidade', ['candidatura_id' => $candidaturaId, 'inicio' => $inicio, 'fim' => $fim]);
        }
        return Gravacao::NOVO;
    }

    /**
     * @param array<int, int> $ordens atividade_id => place in the person's order, 1 being the favourite; gaps are fine
     */
    public function importarPreferencias(int $candidaturaId, array $ordens): Gravacao
    {
        if ($ordens === []) {
            return Gravacao::IGUAL;
        }
        $atuais = array_map('intval', array_column($this->banco->linhas('SELECT atividade_id, ordem FROM voluntario_preferencia WHERE candidatura_id = ?', [$candidaturaId]), 'ordem', 'atividade_id'));
        if ($atuais !== []) {
            return $atuais == $ordens ? Gravacao::IGUAL : Gravacao::DIFERENTE;
        }
        foreach ($ordens as $atividadeId => $ordem) {
            $this->banco->inserir('voluntario_preferencia', ['candidatura_id' => $candidaturaId, 'atividade_id' => $atividadeId, 'ordem' => $ordem]);
        }
        return Gravacao::NOVO;
    }
}
