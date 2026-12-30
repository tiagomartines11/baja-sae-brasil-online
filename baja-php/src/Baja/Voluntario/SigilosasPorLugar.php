<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;

/**
 * Who still needs a sensitive answer (diet), and deleting it when nobody does
 * (BAJAAPP-141).
 *
 * People may answer already when they sign up. Most of them get no place, and
 * then nobody has a reason to read what they cannot eat, or to keep it.
 *
 * AN ANSWER BELONGS TO THE ROUNDS THAT ASK IT: the ones with an item that has
 * a sensitive question with the same code. A place in the round of reports is
 * no reason to read what somebody on the waitlist of the competition eats. If
 * no round asks it (yet), it belongs to all of them.
 *
 *     LUGAR    the person has a place in one of them, and it was published:
 *              HR and the kitchen may read it. Retencao says how long
 *     ESPERA   no place, but they can still be called: kept, read by nobody
 *     NENHUM   it is deleted
 *
 * They can be called until the round's last day, unless they left, or read
 * that they were refused or not eligible. Before the result is published
 * those two change nothing here: the person would see their answer disappear,
 * and know.
 *
 * Only decides and deletes. Reading the answers is for Envios.
 */
final class SigilosasPorLugar
{
    private const LUGAR = 'lugar';
    private const ESPERA = 'espera';
    private const NENHUM = 'nenhum';

    public function __construct(private Banco $banco, private Clock $relogio)
    {
    }

    /**
     * The sensitive questions of this form that HR and the kitchen may read.
     *
     * @param int[] $envioIds
     * @return array<int, string[]> form => question codes; one with none is left out
     */
    public function visiveis(array $envioIds): array
    {
        $visiveis = [];
        foreach ($envioIds === [] ? [] : $this->respostas('e.envio_id IN (' . Banco::marcas($envioIds) . ')', $envioIds) as $r) {
            if ($r['situacao'] === self::LUGAR) {
                $visiveis[$r['envio_id']][] = $r['codigo'];
            }
        }
        return $visiveis;
    }

    /**
     * Which of these sensitive questions are about this round: the ones an
     * item of it asks, and the ones that no round asks.
     *
     * @param string[] $codigos
     * @return string[]
     */
    public function daRodada(int $campanhaId, int $rodadaId, array $codigos): array
    {
        $pedem = $this->rodadasQuePedem([$campanhaId])[$campanhaId] ?? [];
        return array_values(array_filter($codigos, static fn(string $c) => !isset($pedem[$c]) || isset($pedem[$c][$rodadaId])));
    }

    /** The person left a round, or was refused. With $rascunhos, also what they were still writing. */
    public function mudou(int $candidaturaId, bool $rascunhos = false): void
    {
        $c = $this->banco->linha('SELECT i.campanha_id, i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidaturaId]);
        $registros = (new Pessoas($this->banco, $this->relogio))->registros((int) $c['pessoa_id']);
        $this->apagar(array_filter(
            $this->respostas('i.campanha_id = ? AND i.pessoa_id IN (' . Banco::marcas($registros) . ')', [$c['campanha_id'], ...$registros]),
            static fn(array $r) => $r['situacao'] === self::NENHUM || ($rascunhos && $r['rascunho'])
        ));
    }

    /** The result was published: whoever was refused may see it now. */
    public function publicou(int $campanhaId): void
    {
        $this->apagar(array_filter($this->respostas('i.campanha_id = ?', [$campanhaId]), static fn(array $r) => $r['situacao'] === self::NENHUM));
    }

    /**
     * The person answered, or confirmed, in an item. What they said when they
     * signed up is not needed any more, or HR would find two answers; unless
     * another round is still to ask them the same.
     */
    public function respondeu(int $inscricaoId): void
    {
        $i = $this->banco->linha('SELECT campanha_id, pessoa_id FROM voluntario_inscricao WHERE inscricao_id = ?', [$inscricaoId]);
        $registros = (new Pessoas($this->banco, $this->relogio))->registros((int) $i['pessoa_id']);
        $this->apagar(array_filter(
            $this->respostas('i.campanha_id = ? AND e.item_id IS NULL AND i.pessoa_id IN (' . Banco::marcas($registros) . ')', [$i['campanha_id'], ...$registros]),
            static fn(array $r) => $r['respondida']
        ));
    }

    /**
     * All of one person's, whatever their place: they were written, or could be
     * read, by somebody else (SoltarConta).
     *
     * @param int[] $registros every record of the person
     * @return int how many answers
     */
    public function apagarDaPessoa(array $registros): int
    {
        return $this->apagar($this->respostas('i.pessoa_id IN (' . Banco::marcas($registros) . ')', $registros));
    }

    /** For the daily command: everything nobody needs any more. It has no period to set. @return int how many answers */
    public function doDia(): int
    {
        return $this->apagar(array_filter($this->respostas('1 = 1', []), static fn(array $r) => $r['situacao'] === self::NENHUM));
    }

    /**
     * The sensitive answers there are, each with what may be done with it.
     *
     * @return list<array{envio_id: int, pergunta_id: int, codigo: string, item_id: ?int, rascunho: bool, situacao: string, respondida: bool}>
     *         respondida: they answered this in an item of every round that asks it and where they have a place, or may still get one
     */
    private function respostas(string $quais, array $valores): array
    {
        $linhas = $this->banco->linhas(
            Pessoas::DONO . " SELECT s.envio_id, s.pergunta_id, p.codigo, e.item_id, e.candidatura_id, e.estado = 'rascunho' AS rascunho, i.campanha_id, d.raiz
             FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) JOIN voluntario_envio e ON e.envio_id = s.envio_id
                 JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) WHERE $quais",
            $valores
        );
        if ($linhas === []) {
            return [];
        }
        $campanhas = array_values(array_unique(array_column($linhas, 'campanha_id')));
        $pedem = $this->rodadasQuePedem($campanhas);
        $lugares = $this->lugares($campanhas, count($linhas) > 200 ? null : array_values(array_unique(array_column($linhas, 'raiz'))));
        $abertas = $this->abertas($campanhas);
        return array_map(function (array $l) use ($pedem, $lugares, $abertas): array {
            $da = $pedem[$l['campanha_id']][$l['codigo']] ?? null; // Null: no round asks it, so all of them count.
            $serve = static fn(int $rodadaId): bool => $da === null || isset($da[$rodadaId]);
            $deles = array_filter($lugares[$l['campanha_id']][$l['raiz']] ?? [], static fn(array $c) => $l['candidatura_id'] === null ? $serve($c['rodada_id']) : $c['candidatura_id'] === (int) $l['candidatura_id']);
            $situacoes = array_column($deles, 'situacao');
            $faltaResponder = array_filter($deles, static fn(array $c) => $c['situacao'] !== self::NENHUM && !isset($c['respondeu'][$l['codigo']]));
            return [
                'envio_id' => (int) $l['envio_id'], 'pergunta_id' => (int) $l['pergunta_id'], 'codigo' => $l['codigo'], 'item_id' => $l['item_id'] === null ? null : (int) $l['item_id'], 'rascunho' => (bool) $l['rascunho'],
                'situacao' => match (true) {
                    // Never sent, so there may be no candidacy to look at: it can be sent while a round is still to come.
                    (bool) $l['rascunho'] => array_filter(array_keys($abertas[$l['campanha_id']] ?? []), $serve) !== [] ? self::ESPERA : self::NENHUM,
                    in_array(self::LUGAR, $situacoes, true) => self::LUGAR,
                    in_array(self::ESPERA, $situacoes, true) => self::ESPERA,
                    default => self::NENHUM,
                },
                'respondida' => $da !== null && $deles !== [] && $faltaResponder === [],
            ];
        }, $linhas);
    }

    /** @return array<int, array<string, array<int, true>>> campaign => code of a sensitive question => the rounds with an item that asks it */
    private function rodadasQuePedem(array $campanhas): array
    {
        $pedem = [];
        foreach ($this->banco->linhas(
            'SELECT DISTINCT r.campanha_id, r.rodada_id, p.codigo FROM voluntario_rodada r JOIN voluntario_item t USING (rodada_id) JOIN voluntario_formulario_versao v USING (formulario_id) JOIN voluntario_pergunta p USING (versao_id)
             WHERE t.ativo = 1 AND p.sensivel = 1 AND r.campanha_id IN (' . Banco::marcas($campanhas) . ')',
            $campanhas
        ) as $l) {
            $pedem[$l['campanha_id']][$l['codigo']][(int) $l['rodada_id']] = true;
        }
        return $pedem;
    }

    /** @param int[]|null $raizes null: everybody. @return array<int, array<int, list<array<string, mixed>>>> campaign => person => their candidacies */
    private function lugares(array $campanhas, ?array $raizes): array
    {
        $hoje = $this->relogio->now()->format('Y-m-d');
        $lugares = $respondeu = [];
        $em = 'i.campanha_id IN (' . Banco::marcas($campanhas) . ')';
        foreach ($this->banco->linhas(
            "SELECT DISTINCT e.candidatura_id, p.codigo FROM voluntario_envio e JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_resposta_sigilosa s USING (envio_id) JOIN voluntario_pergunta p USING (pergunta_id)
             WHERE $em AND e.estado = 'enviado' AND e.candidatura_id IS NOT NULL",
            $campanhas
        ) as $l) {
            $respondeu[(int) $l['candidatura_id']][$l['codigo']] = true;
        }
        foreach ($this->banco->linhas(
            ($raizes === null ? Pessoas::DONO : Pessoas::donoDe($raizes)) . " SELECT i.campanha_id, d.raiz, c.candidatura_id, c.rodada_id, c.estado, r.fim, r.resultado_publicado_em
             FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN voluntario_rodada r USING (rodada_id) WHERE $em",
            $campanhas
        ) as $c) {
            $lugares[$c['campanha_id']][$c['raiz']][] = [
                'candidatura_id' => (int) $c['candidatura_id'], 'rodada_id' => (int) $c['rodada_id'], 'respondeu' => $respondeu[(int) $c['candidatura_id']] ?? [],
                'situacao' => self::situacao(EstadoCandidatura::from($c['estado']), $c['resultado_publicado_em'] !== null, $c['fim'] >= $hoje),
            ];
        }
        return $lugares;
    }

    private static function situacao(EstadoCandidatura $estado, bool $publicado, bool $aindaVem): string
    {
        return match (true) {
            $publicado && (in_array($estado, EstadoCandidatura::COM_LUGAR, true) || $estado->conclusao() !== null) => self::LUGAR,
            !$aindaVem, in_array(EstadoPublico::de($estado, $publicado), [EstadoPublico::DESISTIU, EstadoPublico::RECUSADO, EstadoPublico::NAO_ELEGIVEL], true) => self::NENHUM,
            default => self::ESPERA,
        };
    }

    /** @return array<int, array<int, true>> campaign => the rounds that did not end yet */
    private function abertas(array $campanhas): array
    {
        $abertas = [];
        foreach ($this->banco->linhas('SELECT campanha_id, rodada_id FROM voluntario_rodada WHERE fim >= ? AND campanha_id IN (' . Banco::marcas($campanhas) . ')', [$this->relogio->now()->format('Y-m-d'), ...$campanhas]) as $l) {
            $abertas[$l['campanha_id']][(int) $l['rodada_id']] = true;
        }
        return $abertas;
    }

    /**
     * On a sign-up it is written down that they were deleted. Not on an item:
     * there it would mean "answered" (Envios::respondidos), and somebody who
     * left and came back must be asked again.
     */
    private function apagar(array $respostas): int
    {
        $apagadas = 0;
        foreach (array_chunk($respostas, 500) as $parte) {
            $pares = implode(', ', array_fill(0, count($parte), '(?, ?)'));
            $apagadas += $this->banco->executar("DELETE FROM voluntario_resposta_sigilosa WHERE (envio_id, pergunta_id) IN ($pares)", array_merge(...array_map(static fn(array $r) => [$r['envio_id'], $r['pergunta_id']], $parte)));
            $daInscricao = array_values(array_unique(array_column(array_filter($parte, static fn(array $r) => $r['item_id'] === null), 'envio_id')));
            if ($daInscricao !== []) {
                $this->banco->executar('UPDATE voluntario_envio SET sensiveis_apagadas_em = ? WHERE sensiveis_apagadas_em IS NULL AND envio_id IN (' . Banco::marcas($daInscricao) . ')', [$this->relogio->now()->format('Y-m-d H:i:s'), ...$daInscricao]);
            }
        }
        return $apagadas;
    }
}
