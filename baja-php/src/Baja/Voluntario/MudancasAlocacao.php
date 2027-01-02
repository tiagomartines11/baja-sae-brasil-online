<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Nome;
use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\Alocacao\AlcadaLider;

/**
 * Every change of the allocation of a round, as a list (BAJAAPP-174): who
 * changed it, whom, when, from where and to where.
 *
 *     Leo moved Ana on Thursday   Tenda 1 -> Tenda 2
 *     HR included Duda            nothing -> Final
 *     Caio gave up                Projeto -> nothing
 *
 * NOTHING IS STORED FOR IT. Each row of voluntario_alocacao already says when
 * somebody got a place and when they left it, and who did that. Two rows of the
 * same person, by the same author and in the same second, are one change: the
 * place they left and the one they got.
 *
 * WHAT IS NOT A CHANGE: the places the selection gave. They are where it starts.
 *
 * WHO READS WHAT. HR reads all of it, with the reasons. Who leads an activity
 * reads what touches their activities, after HR's first sending. They may read
 * the name of the place somebody came from or went to, also of another area, and
 * never a reason.
 *
 * @phpstan-type Evento array{id: string, quando: string, quem: ?string, autor_id: ?int, por: string, candidatura_id: int, dia: ?string, de: ?array<string, mixed>, para: ?array<string, mixed>, saiu: bool, motivos: string[]}
 *         id: no two are the same, and the later ones have the bigger numbers. por: see POR. de and para: lines as in LinhasDemanda; null: no place. saiu: they have no place in the round any more
 */
final class MudancasAlocacao
{
    /** Who made it: HR, who leads the activity, HR calling from the waitlist, or the person, who gave up. */
    public const POR = ['rh', 'lider', 'espera', 'pessoa'];
    /** What the list can be sorted by. */
    public const ORDENS = ['quando', 'quem', 'pessoa', 'dia', 'de', 'para'];

    public function __construct(private Banco $banco)
    {
    }

    /**
     * For HR: all of them, newest first.
     *
     * @param string $por only the ones made by one of POR; '': all
     * @param string $ordem one of ORDENS, with "-" before it for the other way round; '': newest first
     * @return Pagina each item: id, quando, quem (username; null: the person, or an account that is gone), por, candidatura_id, nome, dia, de and para (null: no place; otherwise nome, inicio, fim), saiu, motivos
     * @throws Recusado SEM_PERMISSAO. VALOR_INVALIDO: unknown order or filter
     */
    public function daRodada(int $rodadaId, User $leitor, string $por = '', string $ordem = '', int $pagina = 1): Pagina
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        if ($por !== '' && !in_array($por, self::POR, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
        }
        return $this->pagina(array_filter($this->eventos($r), static fn(array $e) => $por === '' || $e['por'] === $por), $ordem, $pagina, comMotivos: true);
    }

    /**
     * For who leads something in the round: what touches their activities.
     *
     * @return Pagina as in daRodada(), with motivos always empty
     */
    public function deQuemLidera(int $rodadaId, User $lider, string $ordem = '', int $pagina = 1): Pagina
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId) ?? throw AcessoRodada::recusar();
        $suas = AlcadaLider::suas($this->banco, $r, $lider);
        if ($suas === []) {
            throw AcessoRodada::recusar();
        }
        return $this->pagina($this->quePodeLer($r, $suas), $ordem, $pagina, comMotivos: false);
    }

    /**
     * What who leads these activities may read: what came after HR's first sending. Until then HR was preparing.
     *
     * @param array<string, mixed> $rodada its row
     * @param int[] $suas the activities they lead, and the ones below
     * @return list<Evento>
     */
    public function quePodeLer(array $rodada, array $suas): array
    {
        $desde = AlcadaLider::primeiroEnvio($this->banco, (int) $rodada['rodada_id']);
        return $desde === null ? [] : array_values(array_filter($this->eventos($rodada, $desde), static fn(array $e) => $e['quando'] > $desde && array_intersect(self::atividades($e), $suas) !== []));
    }

    /**
     * All of them, newest first, without names.
     *
     * @param array<string, mixed> $rodada its row
     * @param string|null $desde AAAA-MM-DD HH:MM:SS: only from this moment on
     * @return list<Evento>
     */
    public function eventos(array $rodada, ?string $desde = null): array
    {
        if ($rodada['resultado_publicado_em'] === null) {
            return [];
        }
        $linhas = (new LinhasDemanda($this->banco))->daRodada($rodada);
        [$entraram, $sairam] = [[], []];
        foreach ($this->banco->linhas(
            'SELECT a.alocacao_id, a.candidatura_id, a.demanda_id, a.origem, a.criado_em, a.autor_id, a.motivo, a.encerrada_em, a.encerrada_por, a.encerrada_motivo, u.username AS quem_pos, v.username AS quem_tirou
             FROM voluntario_alocacao a JOIN voluntario_candidatura c USING (candidatura_id) LEFT JOIN user u ON u.user_id = a.autor_id LEFT JOIN user v ON v.user_id = a.encerrada_por
             WHERE c.rodada_id = ? AND (a.criado_em >= ? OR a.encerrada_em >= ?) ORDER BY a.alocacao_id',
            [$rodada['rodada_id'], $desde ?? '1000-01-01', $desde ?? '1000-01-01']
        ) as $a) {
            $linha = $linhas[$a['demanda_id']];
            $comum = ['id' => (int) $a['alocacao_id'], 'candidatura_id' => (int) $a['candidatura_id'], 'linha' => $linha];
            if ($a['origem'] !== 'selecao' && $a['criado_em'] >= ($desde ?? '')) {
                $entraram[] = $comum + ['quando' => $a['criado_em'], 'autor_id' => self::numero($a['autor_id']), 'quem' => $a['quem_pos'], 'por' => ['lider' => 'lider', 'chamada' => 'espera'][$a['origem']] ?? 'rh', 'motivo' => $a['motivo']];
            }
            // With neither: a new selection, before the result was out, took the place of an older one.
            if ($a['encerrada_em'] !== null && $a['encerrada_em'] >= ($desde ?? '') && ($a['encerrada_por'] !== null || $a['encerrada_motivo'] !== null)) {
                $sairam[] = $comum + ['quando' => $a['encerrada_em'], 'autor_id' => self::numero($a['encerrada_por']), 'quem' => $a['quem_tirou'], 'por' => $a['encerrada_por'] === null ? 'pessoa' : 'rh', 'motivo' => $a['encerrada_motivo']];
            }
        }
        $eventos = [];
        foreach ($sairam as $s) {
            $i = self::paraOnde($s, $entraram);
            $e = $i === null ? null : $entraram[$i];
            if ($i !== null) {
                unset($entraram[$i]);
            }
            $saiu = $s['motivo'] === Candidaturas::SEM_LUGAR;
            $eventos[] = self::evento($e ?? $s, $s['linha'], $e['linha'] ?? null, $saiu, [$saiu ? null : $s['motivo'], $e['motivo'] ?? null]);
        }
        foreach ($entraram as $e) {
            $eventos[] = self::evento($e, null, $e['linha'], false, [$e['motivo']]);
        }
        usort($eventos, static fn(array $a, array $b) => [$b['quando'], (int) $b['id']] <=> [$a['quando'], (int) $a['id']]);
        return $eventos;
    }

    /** @param Evento $evento @return int[] every activity it touches: of the place they left, and of the one they got */
    public static function atividades(array $evento): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn(?array $l) => $l === null ? [] : array_column($l['atividades'], 'atividade_id'), [$evento['de'], $evento['para']]))));
    }

    /**
     * Where somebody who left a place went in the same change: on the same day, if there is one.
     *
     * @param array<string, mixed> $saida
     * @param array<int, array<string, mixed>> $entraram
     * @return int|null its key; null: nowhere
     */
    private static function paraOnde(array $saida, array $entraram): ?int
    {
        $mesmas = array_filter($entraram, static fn(array $e) => $e['id'] > $saida['id'] && [$e['candidatura_id'], $e['quando'], $e['autor_id']] === [$saida['candidatura_id'], $saida['quando'], $saida['autor_id']]);
        $noDia = array_filter($mesmas, static fn(array $e) => $e['linha']['dia'] === $saida['linha']['dia']);
        return array_key_first($noDia !== [] ? $noDia : $mesmas);
    }

    /** @param array<string, mixed> $quem the row that says who did it, and when @param array<?string> $motivos @return Evento */
    private static function evento(array $quem, ?array $de, ?array $para, bool $saiu, array $motivos): array
    {
        // Getting a place and leaving it are in one row: with an "s", the second is another change.
        return ['id' => $quem['id'] . ($para === null ? 's' : '')] + array_intersect_key($quem, array_flip(['quando', 'quem', 'autor_id', 'por', 'candidatura_id']))
            + ['dia' => ($para ?? $de)['dia'], 'de' => $de, 'para' => $para, 'saiu' => $saiu, 'motivos' => array_values(array_unique(array_filter($motivos, static fn(?string $m) => $m !== null)))];
    }

    /** @param array<Evento> $eventos newest first */
    private function pagina(array $eventos, string $ordem, int $pagina, bool $comMotivos): Pagina
    {
        $nomes = $this->nomes(array_column($eventos, 'candidatura_id'));
        $lugar = static fn(?array $l): ?array => $l === null ? null : ['nome' => LinhasDemanda::nomes($l), 'inicio' => $l['inicio'], 'fim' => $l['fim']];
        $itens = array_map(static fn(array $e) => ['nome' => $nomes[$e['candidatura_id']], 'de' => $lugar($e['de']), 'para' => $lugar($e['para']), 'motivos' => $comMotivos ? $e['motivos'] : []] + array_diff_key($e, ['autor_id' => 0]), array_values($eventos));
        $pagina = max(1, $pagina);
        return new Pagina(array_slice(self::ordenar($itens, $ordem), ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA), count($itens), $pagina);
    }

    /** PHP's sort keeps the order of what is equal, so "by person" has each person's newest change first. */
    private static function ordenar(array $itens, string $ordem): array
    {
        if ($ordem === '') {
            return $itens;
        }
        $campo = ltrim($ordem, '-');
        if (!in_array($campo, self::ORDENS, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Ordem desconhecida.');
        }
        $valor = static fn(array $i): string => match ($campo) {
            'quando' => $i['quando'],
            'quem' => Nome::fold((string) $i['quem']),
            'pessoa' => Nome::fold($i['nome']),
            'dia' => (string) $i['dia'],
            'de', 'para' => Nome::fold($i[$campo]['nome'] ?? ''),
        };
        $sentido = str_starts_with($ordem, '-') ? -1 : 1;
        usort($itens, static fn(array $a, array $b) => $sentido * strcmp($valor($a), $valor($b)));
        return $itens;
    }

    /** @param int[] $candidaturaIds @return array<int, string> */
    private function nomes(array $candidaturaIds): array
    {
        $ids = array_values(array_unique($candidaturaIds));
        return $ids === [] ? [] : array_column($this->banco->linhas(
            Pessoas::DONO . ' SELECT c.candidatura_id, p.nome FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz WHERE c.candidatura_id IN (' . Banco::marcas($ids) . ')',
            $ids
        ), 'nome', 'candidatura_id');
    }

    private static function numero(mixed $id): ?int
    {
        return $id === null ? null : (int) $id;
    }
}
