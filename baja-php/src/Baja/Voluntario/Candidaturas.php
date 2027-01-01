<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Gravacao;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use DateTimeImmutable;

/**
 * A person in a campaign and in its rounds (BAJAAPP-119): the changes of
 * state, and what the imports of past seasons need. Signing up is in
 * Inscricoes.
 */
final class Candidaturas
{
    /** Written on a place that ended because the person left the round, or HR took them off it. */
    public const SEM_LUGAR = 'Deixou de ter lugar nesta rodada.';

    public function __construct(private Banco $banco, private Clock $relogio, private SigilosasPorLugar $sigilosas, private AvisosMudanca $avisos)
    {
    }

    /** The first state of a new candidacy. @param string $origem pessoa, or rh, with the reason and who (Inclusoes) */
    public function inscrever(int $inscricaoId, int $rodadaId, string $origem = 'pessoa', ?string $motivo = null, ?int $autorId = null): int
    {
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $id = $this->banco->inserir('voluntario_candidatura', ['inscricao_id' => $inscricaoId, 'rodada_id' => $rodadaId, 'estado' => EstadoCandidatura::INSCRITO->value, 'criado_em' => $agora]);
        $this->banco->inserir('voluntario_candidatura_mudanca', ['candidatura_id' => $id, 'para' => EstadoCandidatura::INSCRITO->value, 'origem' => $origem, 'motivo' => $motivo, 'autor_id' => $autorId, 'criado_em' => $agora]);
        return $id;
    }

    /**
     * Another event with the same days, which they signed up to and did not
     * leave. Nobody can be at two, also when HR lets them in.
     *
     * Only what the person may know counts: a refusal that HR did not publish
     * still stops them, or it would tell them.
     *
     * @param int[] $registros every record of the person
     * @param int[] $rodadas the ones they are entering now
     * @return array{nome: string, inicio: string, fim: string}|null
     */
    public function nosMesmosDias(int $campanhaId, array $registros, array $rodadas): ?array
    {
        foreach ($rodadas === [] ? [] : $this->banco->linhas(
            "SELECT c.nome, r.inicio, r.fim, r.resultado_publicado_em, d.estado FROM voluntario_candidatura d JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c ON c.campanha_id = i.campanha_id
             WHERE i.campanha_id <> ? AND i.estado = 'enviada' AND r.conclusao = 'presenca' AND i.pessoa_id IN (" . Banco::marcas($registros) . ")
               AND EXISTS (SELECT 1 FROM voluntario_rodada n WHERE n.rodada_id IN (" . Banco::marcas($rodadas) . ") AND n.conclusao = 'presenca' AND n.inicio <= r.fim AND n.fim >= r.inicio) ORDER BY r.inicio, d.candidatura_id",
            [$campanhaId, ...$registros, ...$rodadas]
        ) as $o) {
            if (!in_array(EstadoPublico::de(EstadoCandidatura::from($o['estado']), $o['resultado_publicado_em'] !== null), [EstadoPublico::DESISTIU, EstadoPublico::RECUSADO, EstadoPublico::NAO_ELEGIVEL], true)) {
                return array_intersect_key($o, ['nome' => 0, 'inicio' => 0, 'fim' => 0]);
            }
        }
        return null;
    }

    /** Somebody who left: had HR refused them before that? Then leaving does not undo it. */
    public function recusadaAntesDeDesistir(int $candidaturaId): bool
    {
        return $this->banco->valor("SELECT de FROM voluntario_candidatura_mudanca WHERE candidatura_id = ? AND para = 'desistiu' ORDER BY mudanca_id DESC LIMIT 1", [$candidaturaId]) === EstadoCandidatura::RECUSADO->value;
    }

    /**
     * The only way to change a state. Writes down who, when and why.
     *
     * @param string $origem pessoa (they did it), rh (needs a reason) or selecao
     * @return bool false when it was already in that state
     * @throws Recusado ESTADO when that change is not possible
     */
    public function mudar(int $candidaturaId, EstadoCandidatura $para, string $origem, ?string $motivo = null, ?int $autorId = null): bool
    {
        $motivo = trim((string) $motivo) === '' ? null : trim((string) $motivo);
        if (!in_array($origem, ['pessoa', 'rh', 'selecao'], true) || mb_strlen((string) $motivo) > 500 || ($origem === 'rh' && $motivo === null)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Informe o motivo da mudança, com até 500 caracteres.');
        }
        return $this->banco->transacao(function () use ($candidaturaId, $para, $origem, $motivo, $autorId): bool {
            // The row is locked, so of two changes at once the second one sees the first.
            $atual = $this->banco->linha('SELECT estado, rodada_id FROM voluntario_candidatura WHERE candidatura_id = ? FOR UPDATE', [$candidaturaId])
                ?? throw new Recusado(Recusado::NAO_EXISTE, 'Inscrição não encontrada.');
            $rodada = $this->banco->linha('SELECT conclusao, evento_id FROM voluntario_rodada WHERE rodada_id = ?', [$atual['rodada_id']]);
            $de = EstadoCandidatura::from($atual['estado']);
            if ($de === $para) {
                return false;
            }
            if ($para === EstadoCandidatura::RECUSADO && ($origem !== 'rh' || $autorId === null)) {
                throw new Recusado(Recusado::ESTADO, 'Só uma pessoa do RH pode recusar alguém, com o motivo.');
            }
            if (!in_array($para, $de->seguintes(), true) || ($origem === 'pessoa' && (!in_array($para, EstadoCandidatura::DA_PESSOA, true) || ($de === EstadoCandidatura::RECUSADO && $para !== EstadoCandidatura::DESISTIU)))
                || ($para->conclusao() !== null && $para->conclusao() !== $rodada['conclusao'])) {
                throw new Recusado(Recusado::ESTADO, "Não dá para passar de \"{$de->value}\" para \"{$para->value}\" nesta rodada.");
            }
            if ($para === EstadoCandidatura::SELECIONADO && $rodada['evento_id'] === null) {
                throw new Recusado(Recusado::ESTADO, 'Vincule a rodada ao evento antes de selecionar alguém.', Recusado::SEM_EVENTO);
            }
            $this->gravarMudanca($candidaturaId, $de, $para, $origem, $motivo, $autorId);
            if ($origem !== 'selecao' && in_array($para, [EstadoCandidatura::DESISTIU, EstadoCandidatura::RECUSADO, EstadoCandidatura::NAO_ELEGIVEL], true)) {
                $this->sigilosas->mudou($candidaturaId); // They can no longer be called. The selection changes hundreds, before the result is out: Publicacao does those.
            }
            return true;
        });
    }

    /**
     * Somebody who had left signs up again. HR's refusal still holds: leaving
     * and coming back does not undo it.
     */
    public function voltar(int $candidaturaId): void
    {
        $this->banco->transacao(function () use ($candidaturaId): void {
            $this->banco->linha('SELECT estado FROM voluntario_candidatura WHERE candidatura_id = ? FOR UPDATE', [$candidaturaId]);
            if (!$this->recusadaAntesDeDesistir($candidaturaId)) {
                $this->mudar($candidaturaId, EstadoCandidatura::INSCRITO, 'pessoa');
                return;
            }
            $this->gravarMudanca($candidaturaId, EstadoCandidatura::DESISTIU, EstadoCandidatura::RECUSADO, 'pessoa', 'Inscrição refeita: a recusa do RH continua valendo.', null);
        });
    }

    /**
     * An approved selection takes effect: everybody goes to the state it gave
     * them, all at once. Each step on the way is allowed and written down, as
     * in mudar(). Who left or was refused after the run stays as they are.
     *
     * @param array<int, EstadoCandidatura> $para by candidatura_id
     * @return int[] the ones who are in that state now
     */
    public function aplicarSelecao(array $para, string $motivo, ?int $autorId): array
    {
        return $para === [] ? [] : $this->banco->transacao(function () use ($para, $motivo, $autorId): array {
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $feitas = $mudancas = $porEstado = [];
            foreach ($this->banco->linhas('SELECT candidatura_id, estado FROM voluntario_candidatura WHERE candidatura_id IN (' . Banco::marcas($para) . ') ORDER BY candidatura_id FOR UPDATE', array_keys($para)) as $c) {
                $id = (int) $c['candidatura_id'];
                $caminho = self::caminho($de = EstadoCandidatura::from($c['estado']), $para[$id]);
                if ($caminho === null) {
                    continue;
                }
                $feitas[] = $id;
                foreach ($caminho as $estado) {
                    array_push($mudancas, $id, $de->value, $estado->value, 'selecao', $motivo, $autorId, $agora);
                    $de = $estado;
                }
                if ($caminho !== []) {
                    $porEstado[$de->value][] = $id;
                }
            }
            foreach (array_chunk($mudancas, 7 * 200) as $parte) {
                $this->banco->executar('INSERT INTO voluntario_candidatura_mudanca (candidatura_id, de, para, origem, motivo, autor_id, criado_em) VALUES ' . implode(', ', array_fill(0, intdiv(count($parte), 7), '(?, ?, ?, ?, ?, ?, ?)')), $parte);
            }
            foreach ($porEstado as $estado => $ids) {
                $this->banco->executar('UPDATE voluntario_candidatura SET estado = ? WHERE candidatura_id IN (' . Banco::marcas($ids) . ')', [$estado, ...$ids]);
            }
            return $feitas;
        });
    }

    /**
     * The shortest way from one state to another, for the selection: [] when
     * it is there already, null when somebody left or was refused, or their
     * round is over.
     *
     * @return EstadoCandidatura[]|null
     */
    public static function caminho(EstadoCandidatura $de, EstadoCandidatura $para): ?array
    {
        $fechados = [EstadoCandidatura::RECUSADO, EstadoCandidatura::DESISTIU];
        if (in_array($de, $fechados, true) || $de->conclusao() !== null) {
            return null;
        }
        if ($de === $para || ($de === EstadoCandidatura::CONFIRMADO && $para === EstadoCandidatura::SELECIONADO)) {
            return [];
        }
        $vistos = [$de->value => []];
        for ($fila = [$de]; $fila !== [];) {
            $aqui = array_shift($fila);
            foreach ($aqui->seguintes() as $proximo) {
                if (isset($vistos[$proximo->value]) || in_array($proximo, $fechados, true) || $proximo->conclusao() !== null) {
                    continue;
                }
                $vistos[$proximo->value] = [...$vistos[$aqui->value], $proximo];
                $fila[] = $proximo;
            }
        }
        return $vistos[$para->value] ?? null;
    }

    private function gravarMudanca(int $candidaturaId, EstadoCandidatura $de, EstadoCandidatura $para, string $origem, ?string $motivo, ?int $autorId): void
    {
        $this->banco->executar('UPDATE voluntario_candidatura SET estado = ? WHERE candidatura_id = ?', [$para->value, $candidaturaId]);
        $this->banco->inserir('voluntario_candidatura_mudanca', [
            'candidatura_id' => $candidaturaId, 'de' => $de->value, 'para' => $para->value, 'origem' => $origem, 'motivo' => $motivo, 'autor_id' => $autorId,
            'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
        ]);
        if (!in_array($para, EstadoCandidatura::COM_LUGAR, true) && $para->conclusao() === null) {
            // The places they were counted on are open again, for whoever is on the waitlist.
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $onde = $this->banco->coluna('SELECT DISTINCT x.atividade_id FROM voluntario_alocacao a JOIN voluntario_demanda_atividade x USING (demanda_id) WHERE a.candidatura_id = ? AND a.encerrada_em IS NULL', [$candidaturaId]);
            $this->banco->executar("UPDATE voluntario_alocacao SET encerrada_em = ?, encerrada_por = ?, encerrada_motivo = ? WHERE candidatura_id = ? AND encerrada_em IS NULL", [$agora, $autorId, self::SEM_LUGAR, $candidaturaId]);
            // If they get a place again, what they were told and what they answered before says nothing about it.
            $this->banco->executar('UPDATE voluntario_alocacao_envio SET encerrado_em = ? WHERE candidatura_id = ? AND encerrado_em IS NULL', [$agora, $candidaturaId]);
            if ($onde !== []) { // Whoever leads there has to know, or nobody looks for somebody else.
                $rodadaId = (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
                $this->avisos->avisar($rodadaId, $autorId, deLider: false, atividades: array_map(intval(...), $onde), quando: $agora);
            }
        }
    }

    /** The person's days in this round, as they say now. Null: no answer, so none. */
    public function gravarDisponibilidade(int $candidaturaId, ?Disponibilidade $quando): void
    {
        $this->banco->executar('DELETE FROM voluntario_disponibilidade WHERE candidatura_id = ?', [$candidaturaId]);
        foreach ($quando?->periodos ?? [] as $p) {
            $this->banco->inserir('voluntario_disponibilidade', ['candidatura_id' => $candidaturaId] + $p);
        }
    }

    public function disponibilidade(int $candidaturaId): Disponibilidade
    {
        return Disponibilidade::de($this->banco->linhas('SELECT inicio, fim, nota FROM voluntario_disponibilidade WHERE candidatura_id = ? ORDER BY inicio', [$candidaturaId]));
    }

    /** @param string[] $codigos of the catalogue, the favourite first */
    public function gravarPreferencias(int $candidaturaId, int $rodadaId, array $codigos): void
    {
        $this->banco->executar('DELETE FROM voluntario_preferencia WHERE candidatura_id = ?', [$candidaturaId]);
        $ids = array_column($this->banco->linhas('SELECT k.codigo, a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ?', [$rodadaId]), 'atividade_id', 'codigo');
        foreach (array_values($codigos) as $i => $codigo) {
            $this->banco->inserir('voluntario_preferencia', ['candidatura_id' => $candidaturaId, 'atividade_id' => $ids[$codigo], 'ordem' => $i + 1]);
        }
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
        // On any record of the person: they may have been joined since the last import.
        $registros = (new Pessoas($this->banco, $this->relogio))->registros($pessoaId);
        $em = Banco::marcas($registros);
        $atual = $this->banco->linha(
            "SELECT c.candidatura_id, c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id)
             WHERE c.rodada_id = ? AND i.pessoa_id IN ($em) ORDER BY c.estado = ? DESC, i.pessoa_id = ? DESC LIMIT 1",
            [$rodadaId, ...$registros, $estado->value, $pessoaId]
        );
        if ($atual !== null) {
            return [(int) $atual['candidatura_id'], $atual['estado'] === $estado->value ? Gravacao::IGUAL : Gravacao::DIFERENTE];
        }
        $inscricaoId = $this->banco->valor("SELECT inscricao_id FROM voluntario_inscricao WHERE campanha_id = ? AND pessoa_id IN ($em) ORDER BY pessoa_id = ? DESC LIMIT 1", [$campanhaId, ...$registros, $pessoaId])
            ?? $this->banco->inserir('voluntario_inscricao', [
                'campanha_id' => $campanhaId, 'pessoa_id' => $pessoaId, 'estado' => 'enviada', 'origem' => 'importacao', 'criado_em' => $agora,
            ]);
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
