<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Nome;
use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Alocacao\Confirmacao;
use Baja\Voluntario\Alocacao\Retrato;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Selecao\Motor;
use DateTimeImmutable;

/**
 * Who does what, on which day: HR's work on the allocation (BAJAAPP-119).
 *
 * It starts from the places the selection gave, once the result is published.
 * Volunteers see none of it until HR sends it to them (EnviosAlocacao), so HR
 * can change its mind freely here.
 *
 * ONE LINE PER PERSON PER DAY. A line that is full, and an activity that HR
 * keeps the person away from because of a team, are always refused. Anything
 * else that is not right (outside the days they gave, hours that overlap,
 * without the rank or the credential, an answer about teams that nobody
 * evaluated) is refused with CONFIRMAR: show the message, ask, and send again
 * with $mesmoAssim and a reason.
 *
 * Seeing and changing needs voluntario.manage. Everything is refused with
 * ESTADO before the result is published.
 */
final class Alocacoes
{
    private const CONFIRMAR = 'Falta a sua confirmação: %s Para fazer mesmo assim, confirme e diga o motivo.';

    public function __construct(private Banco $banco, private Clock $relogio, private Retratos $retratos)
    {
    }

    /**
     * The whole round on one page, by day and hour. Not in pages: it is the timetable.
     *
     * @return array{linhas: list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{atividade_id: int, codigo: string, nome: string}>, quantidade: int, faltam: int,
     *             pessoas: list<array{candidatura_id: int, nome: string, apelido: ?string, avisos: string[], impede: bool}>}>,
     *         faltam: list<array{dia: ?string, atividade_id: int, atividade: string, faltam: int}>, pessoas: int, sem_lugar: int}
     *         avisos: what is not right now, in words, also when it became so after they were put there. impede: one of them can no longer be confirmed, so they must be moved.
     *         faltam: places nobody has, by day and activity; a line of two activities counts in both. pessoas: with a place in the round. sem_lugar: of these, on no line
     */
    public function quadro(int $rodadaId, User $leitor): array
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
        $retrato = $this->retratos->de($r);
        $gente = $this->retratos->gente($r);
        $naLinha = [];
        foreach (array_keys($gente) as $id) {
            foreach ($retrato->lugares()[$id] ?? [] as $demandaId) {
                $impede = $retrato->impede($id, $demandaId);
                $naLinha[$demandaId][] = [
                    'candidatura_id' => $id, 'nome' => $gente[$id]['nome'], 'apelido' => $gente[$id]['apelido'],
                    'avisos' => [...array_filter([$impede]), ...$retrato->avisos($id, $demandaId)], 'impede' => $impede !== null,
                ];
            }
        }
        $linhas = $faltam = [];
        $agora = $this->agora();
        foreach ($retrato->linhas() as $id => $l) {
            if ($l['estado'] !== 'aberta') {
                continue;
            }
            $vagas = max(0, $l['quantidade'] - $l['ocupadas']);
            $linhas[] = array_intersect_key($l, array_flip(['demanda_id', 'dia', 'inicio', 'fim', 'quantidade'])) + [
                'atividades' => self::atividades($l), 'faltam' => $vagas, 'pessoas' => $naLinha[$id] ?? [],
            ];
            foreach ($vagas === 0 || ($l['fim'] !== null && $l['fim'] <= $agora) ? [] : $l['atividades'] as $a) {
                $faltam["{$l['dia']} {$a['atividade_id']}"] ??= ['dia' => $l['dia'], 'atividade_id' => $a['atividade_id'], 'atividade' => $a['nome'], 'faltam' => 0];
                $faltam["{$l['dia']} {$a['atividade_id']}"]['faltam'] += $vagas;
            }
        }
        $semLugar = array_filter(array_keys($gente), static fn(int $id) => ($retrato->lugares()[$id] ?? []) === []);
        return ['linhas' => $linhas, 'faltam' => array_values($faltam), 'pessoas' => count($gente), 'sem_lugar' => count($semLugar)];
    }

    /**
     * Everybody with a place in the round.
     *
     * @param array{texto?: string, livre_em?: string, sem_lugar?: bool} $filtros texto: part of the name; livre_em: a day (AAAA-MM-DD) on which they can come and have no line; sem_lugar: on no line at all
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, papel (codigo and nome: what they are at the event, see Papel; or null), cargo (name of the rank), estado (selecionado or confirmado), lugares (demanda_id, dia, inicio, fim, atividades (names), avisos),
     *         livre (days on which they can come, even if only for some hours, and have no line: dia, periodos (inicio, fim, nota))
     */
    public function pessoas(int $rodadaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
        $filtros += ['texto' => '', 'livre_em' => null, 'sem_lugar' => false];
        if (count($filtros) !== 3 || ($filtros['livre_em'] !== null && !in_array($filtros['livre_em'], LinhasDemanda::dias($r), true))) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido, ou um dia que não é da rodada.');
        }
        $retrato = $this->retratos->de($r);
        $gente = $this->retratos->gente($r);
        $quando = [];
        foreach ($this->banco->linhas('SELECT d.candidatura_id, d.inicio, d.fim, d.nota FROM voluntario_disponibilidade d JOIN voluntario_candidatura c USING (candidatura_id) WHERE c.rodada_id = ? ORDER BY d.inicio', [$rodadaId]) as $q) {
            $quando[$q['candidatura_id']][] = array_diff_key($q, ['candidatura_id' => 0]);
        }
        $texto = Nome::fold(trim((string) $filtros['texto']));
        $lista = [];
        foreach ($gente as $id => $p) {
            $lugares = $retrato->lugares()[$id] ?? [];
            $livre = self::livre($r, $quando[$id] ?? [], array_map(static fn(int $d) => $retrato->linhas()[$d]['dia'], $lugares));
            if (($texto === '' || str_contains(Nome::fold("{$p['nome']} {$p['apelido']}"), $texto)) && (!$filtros['sem_lugar'] || $lugares === [])
                && ($filtros['livre_em'] === null || in_array($filtros['livre_em'], array_column($livre, 'dia'), true))) {
                $lista[$id] = $p + ['livre' => $livre];
            }
        }
        $pagina = max(1, $pagina);
        return new Pagina(array_map(static fn(array $p) => $p + ['lugares' => array_map(static function (int $d) use ($retrato, $p): array {
            $l = $retrato->linhas()[$d];
            return ['demanda_id' => $d, 'dia' => $l['dia'], 'inicio' => $l['inicio'], 'fim' => $l['fim'], 'atividades' => array_column($l['atividades'], 'nome'),
                'avisos' => [...array_filter([$retrato->impede($p['candidatura_id'], $d)]), ...$retrato->avisos($p['candidatura_id'], $d)]];
        }, $retrato->lugares()[$p['candidatura_id']] ?? [])], array_values(array_slice($lista, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA))), count($lista), $pagina);
    }

    /**
     * Who could be put on this line: everybody with a place in the round, no line on that day, and nothing that forbids it. Whoever fits comes first, by experience and preference.
     *
     * @return Pagina each item: candidatura_id, nome, apelido, papel, cargo (as in pessoas()), experiencia (events in these activities), preferencia (their place for it, or null), lugares (how many days they have already), avisos (empty: they fit)
     */
    public function quemPode(int $demandaId, User $leitor, int $pagina = 1): Pagina
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $this->rodadaDaLinha($demandaId), $leitor));
        $retrato = $this->retratos->de($r);
        $linha = $retrato->linhas()[$demandaId];
        $quem = [];
        foreach ($this->retratos->gente($r) as $id => $p) {
            $sabe = $retrato->pessoa($id);
            if ($sabe === null || !self::temLugar($p) || $retrato->linhaDoDia($id, $linha['dia']) !== null || $retrato->impede($id, $demandaId) !== null) {
                continue;
            }
            $preferencia = Motor::preferencia($linha, $sabe);
            $quem[] = ['candidatura_id' => $id, 'nome' => $p['nome'], 'apelido' => $p['apelido'], 'papel' => $p['papel'], 'cargo' => $p['cargo'], 'experiencia' => Motor::experiencia($linha, $sabe),
                'preferencia' => $preferencia === PHP_INT_MAX ? null : $preferencia, 'lugares' => count($retrato->lugares()[$id] ?? []), 'avisos' => $retrato->avisos($id, $demandaId)];
        }
        $nota = static fn(array $p) => [count($p['avisos']), -$p['experiencia'], $p['preferencia'] ?? PHP_INT_MAX, $p['lugares'], $p['nome'], $p['candidatura_id']];
        usort($quem, static fn(array $a, array $b) => $nota($a) <=> $nota($b));
        $pagina = max(1, $pagina);
        return new Pagina(array_slice($quem, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA), count($quem), $pagina);
    }

    /**
     * @param string $motivo why, when something is in the way
     * @throws Recusado EM_USO: the line is full. ESTADO: no place in the round, or already on a line that day (use mover). VALOR_INVALIDO: an activity they are kept away from, or no reason.
     *         CONFIRMAR: something is not right
     */
    public function colocar(int $candidaturaId, int $demandaId, User $autor, string $motivo = '', bool $mesmoAssim = false): void
    {
        $rodadaId = $this->rodadaDaPessoa($candidaturaId);
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $demandaId, $autor, $motivo, $mesmoAssim): void {
            $retrato = $this->paraMudar($rodadaId, $autor);
            $this->por($retrato, $candidaturaId, $demandaId, $autor, $motivo, $mesmoAssim);
        });
    }

    /** Off one line and on another, of any day, or neither happens. @throws Recusado as in colocar() */
    public function mover(int $candidaturaId, int $deDemandaId, int $paraDemandaId, User $autor, string $motivo = '', bool $mesmoAssim = false): void
    {
        $rodadaId = $this->rodadaDaPessoa($candidaturaId);
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $deDemandaId, $paraDemandaId, $autor, $motivo, $mesmoAssim): void {
            $retrato = $this->paraMudar($rodadaId, $autor);
            if ($deDemandaId === $paraDemandaId) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha outro lugar.');
            }
            $this->encerrar($retrato, $candidaturaId, $deDemandaId, $autor, $motivo);
            $this->por($retrato, $candidaturaId, $paraDemandaId, $autor, $motivo, $mesmoAssim);
        });
    }

    /** They keep their place in the round. */
    public function tirar(int $candidaturaId, int $demandaId, User $autor, string $motivo = ''): void
    {
        $rodadaId = $this->rodadaDaPessoa($candidaturaId);
        $this->banco->transacao(fn() => $this->encerrar($this->paraMudar($rodadaId, $autor), $candidaturaId, $demandaId, $autor, $motivo));
    }

    /** @return list<array{demanda_id: int, dia: ?string, atividades: string[], origem: string, quem: ?string, quando: string, motivo: ?string, tirada_em: ?string, tirada_por: ?string, tirada_motivo: ?string}> every line they were on, oldest first */
    public function mudancas(int $candidaturaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $this->rodadaDaPessoa($candidaturaId), $leitor);
        $linhas = (new LinhasDemanda($this->banco))->daRodada($r);
        return array_map(static fn(array $a) => ['demanda_id' => (int) $a['demanda_id'], 'dia' => $linhas[$a['demanda_id']]['dia'], 'atividades' => array_column($linhas[$a['demanda_id']]['atividades'], 'nome')] + $a, $this->banco->linhas(
            'SELECT a.demanda_id, a.origem, u.username AS quem, a.criado_em AS quando, a.motivo, a.encerrada_em AS tirada_em, v.username AS tirada_por, a.encerrada_motivo AS tirada_motivo
             FROM voluntario_alocacao a LEFT JOIN user u ON u.user_id = a.autor_id LEFT JOIN user v ON v.user_id = a.encerrada_por WHERE a.candidatura_id = ? ORDER BY a.alocacao_id',
            [$candidaturaId]
        ));
    }

    /**
     * People for the places nobody has. It only suggests, never moves anybody, and only suggests who fits with nothing to confirm. Nothing is saved.
     *
     * @return list<array{candidatura_id: int, nome: string, demanda_id: int, dia: ?string, atividades: string[], experiencia: int, preferencia: ?int}> by day and line, at most one a day for each person
     */
    public function sugerir(int $rodadaId, User $leitor): array
    {
        $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
        $retrato = $this->retratos->de($r);
        $gente = array_filter($this->retratos->gente($r), self::temLugar(...));
        $agora = $this->agora();
        $porDia = [];
        foreach ($retrato->linhas() as $id => $l) {
            if ($l['estado'] === 'aberta' && $l['ocupadas'] < $l['quantidade'] && ($l['fim'] === null || $l['fim'] > $agora)) {
                $porDia[(string) $l['dia']][] = $id;
            }
        }
        $sugestoes = [];
        foreach ($porDia as $linhas) { // Day by day, because a line that ends after midnight counts on the next one.
            foreach (self::preencher($retrato, $linhas, array_keys($gente)) as $demandaId => $quem) {
                $l = $retrato->linhas()[$demandaId];
                foreach ($quem as $id) {
                    $retrato->por($id, $demandaId);
                    $preferencia = Motor::preferencia($l, $retrato->pessoa($id));
                    $sugestoes[] = ['candidatura_id' => $id, 'nome' => $gente[$id]['nome'], 'demanda_id' => $demandaId, 'dia' => $l['dia'], 'atividades' => array_column($l['atividades'], 'nome'),
                        'experiencia' => Motor::experiencia($l, $retrato->pessoa($id)), 'preferencia' => $preferencia === PHP_INT_MAX ? null : $preferencia];
                }
            }
        }
        return $sugestoes;
    }

    /**
     * Puts people where HR accepted the suggestion. Each one is checked again: what is no longer possible is left out and named, the others go on.
     *
     * @param list<array{candidatura_id: int, demanda_id: int}> $escolhidas
     * @return array{colocadas: int, recusadas: list<array{candidatura_id: int, demanda_id: int, motivo: string}>}
     */
    public function aceitar(int $rodadaId, array $escolhidas, User $autor): array
    {
        return $this->banco->transacao(function () use ($rodadaId, $escolhidas, $autor): array {
            $r = $this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true));
            $retrato = $this->retratos->de($r);
            $feito = ['colocadas' => 0, 'recusadas' => []];
            foreach ($escolhidas as $e) {
                try {
                    $this->por($retrato, (int) $e['candidatura_id'], (int) $e['demanda_id'], $autor, '', false);
                    $feito['colocadas']++;
                } catch (Recusado $recusa) {
                    if ($recusa->motivo === Recusado::BANCO) {
                        throw $recusa;
                    }
                    $feito['recusadas'][] = ['candidatura_id' => (int) $e['candidatura_id'], 'demanda_id' => (int) $e['demanda_id'], 'motivo' => $recusa->motivo === Recusado::CONFIRMAR ? 'Mudou enquanto você escolhia: agora falta uma confirmação. Coloque esta pessoa à mão.' : $recusa->getMessage()];
                }
            }
            return $feito;
        });
    }

    /**
     * As many of these places filled as possible, each by somebody who fits with nothing to confirm. When there is a choice: who did it more often, who asked for it,
     * who has fewer days so far.
     *
     * Places few people can do come first. If everybody who can do one is already on another, one of them changes places when that other one has somebody else (Kuhn's algorithm).
     *
     * @param int[] $linhas of one day
     * @param int[] $pessoas candidatura_id
     * @return array<int, int[]> demanda_id => candidatura_id
     */
    private static function preencher(Retrato $retrato, array $linhas, array $pessoas): array
    {
        $dia = $retrato->linhas()[$linhas[0]]['dia'];
        $livres = array_filter($pessoas, static fn(int $id) => $retrato->pessoa($id) !== null && $retrato->linhaDoDia($id, $dia) === null);
        $cabem = [];
        foreach ($linhas as $demandaId) {
            $l = $retrato->linhas()[$demandaId];
            $notas = [];
            foreach ($livres as $id) {
                if ($retrato->impede($id, $demandaId) === null && $retrato->avisos($id, $demandaId) === []) {
                    $p = $retrato->pessoa($id);
                    $notas[$id] = [-Motor::experiencia($l, $p), Motor::preferencia($l, $p), count($retrato->lugares()[$id] ?? []), $id];
                }
            }
            asort($notas);
            $cabem[$demandaId] = array_keys($notas);
        }
        uksort($cabem, static fn(int $a, int $b) => [count($cabem[$a]), $a] <=> [count($cabem[$b]), $b]);
        $onde = []; // candidatura_id => demanda_id
        $tentar = static function (int $demandaId, array &$vistas) use (&$tentar, &$onde, $cabem): bool {
            foreach ([true, false] as $soLivres) {
                foreach ($cabem[$demandaId] as $id) {
                    if (isset($onde[$id]) === $soLivres || isset($vistas[$id])) {
                        continue;
                    }
                    $vistas[$id] = true;
                    if (!isset($onde[$id]) || $tentar($onde[$id], $vistas)) {
                        $onde[$id] = $demandaId;
                        return true;
                    }
                }
            }
            return false;
        };
        foreach (array_keys($cabem) as $demandaId) {
            for ($i = $retrato->linhas()[$demandaId]['quantidade'] - $retrato->linhas()[$demandaId]['ocupadas']; $i > 0; $i--) {
                $vistas = [];
                if (!$tentar($demandaId, $vistas)) {
                    break;
                }
            }
        }
        $quem = [];
        foreach ($linhas as $demandaId) {
            $quem[$demandaId] = array_values(array_intersect($cabem[$demandaId], array_keys($onde, $demandaId, true)));
        }
        return array_filter($quem);
    }

    private function por(Retrato $retrato, int $candidaturaId, int $demandaId, User $autor, string $motivo, bool $mesmoAssim): void
    {
        $l = $retrato->linhas()[$demandaId] ?? throw new Recusado(Recusado::NAO_EXISTE, 'Este lugar não é desta rodada.');
        // Locked too: they may be giving up their place at this very moment, from their own page.
        $estado = $this->banco->valor('SELECT estado FROM voluntario_candidatura WHERE candidatura_id = ? AND rodada_id = ? FOR UPDATE', [$candidaturaId, $retrato->rodada['rodada_id']]);
        if (!self::temLugar(['estado' => $estado])) {
            throw new Recusado(Recusado::ESTADO, 'Esta pessoa não tem lugar nesta rodada: chame-a da lista de espera antes.');
        }
        if ($l['estado'] !== 'aberta' || $l['ocupadas'] >= $l['quantidade']) {
            throw new Recusado(Recusado::EM_USO, 'Este lugar já foi preenchido ou foi fechado. Veja de novo o quadro.');
        }
        if ($retrato->linhaDoDia($candidaturaId, $l['dia']) !== null) {
            throw new Recusado(Recusado::ESTADO, $l['dia'] === null ? 'Esta pessoa já tem um lugar nesta rodada. Mude-a de lugar.' : 'Esta pessoa já tem um lugar neste dia. Mude-a de lugar.');
        }
        $impede = $retrato->impede($candidaturaId, $demandaId);
        if ($impede !== null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, $impede);
        }
        $motivo = Confirmacao::motivo($retrato->avisos($candidaturaId, $demandaId), $motivo, $mesmoAssim, self::CONFIRMAR);
        $this->banco->inserir('voluntario_alocacao', ['candidatura_id' => $candidaturaId, 'demanda_id' => $demandaId, 'origem' => 'rh', 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora(), 'motivo' => $motivo]);
        $retrato->por($candidaturaId, $demandaId);
    }

    private function encerrar(Retrato $retrato, int $candidaturaId, int $demandaId, User $autor, string $motivo): void
    {
        if (!in_array($demandaId, $retrato->lugares()[$candidaturaId] ?? [], true)) {
            throw new Recusado(Recusado::ESTADO, 'Esta pessoa não está mais neste lugar. Veja de novo o quadro.');
        }
        $this->banco->executar(
            'UPDATE voluntario_alocacao SET encerrada_em = ?, encerrada_por = ?, encerrada_motivo = ? WHERE candidatura_id = ? AND demanda_id = ? AND encerrada_em IS NULL',
            [$this->agora(), $autor->getUserId(), Confirmacao::motivo([], $motivo, true, ''), $candidaturaId, $demandaId]
        );
        $retrato->tirar($candidaturaId, $demandaId);
    }

    /** The allocation as it is, with the round locked: two people of HR take turns. */
    private function paraMudar(int $rodadaId, User $autor): Retrato
    {
        return $this->retratos->de($this->publicada(AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true)));
    }

    /** @throws Recusado ESTADO before the result is out: until then the selection may still change everything */
    private function publicada(array $rodada): array
    {
        return $rodada['resultado_publicado_em'] !== null ? $rodada : throw new Recusado(Recusado::ESTADO, 'A alocação começa depois que o resultado da rodada é publicado.');
    }

    private function rodadaDaPessoa(int $candidaturaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
    }

    private function rodadaDaLinha(int $demandaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_demanda WHERE demanda_id = ?', [$demandaId]);
    }

    private static function temLugar(array $pessoa): bool
    {
        return in_array(EstadoCandidatura::tryFrom((string) $pessoa['estado']), EstadoCandidatura::COM_LUGAR, true);
    }

    /** @return list<array{atividade_id: int, codigo: string, nome: string}> */
    private static function atividades(array $linha): array
    {
        return array_map(static fn(array $a) => array_diff_key($a, ['atividade_catalogo_id' => 0]), $linha['atividades']);
    }

    /**
     * @param list<array{inicio: string, fim: string, nota: ?string}> $periodos when they can come
     * @param array<?string> $ocupados the days on which they have a line
     * @return list<array{dia: string, periodos: list<array{inicio: string, fim: string, nota: ?string}>}> periodos: only the part of that day
     */
    private static function livre(array $rodada, array $periodos, array $ocupados): array
    {
        $livre = [];
        foreach ($rodada['conclusao'] === 'entrega' ? [] : array_diff(LinhasDemanda::dias($rodada), $ocupados) as $dia) {
            [$de, $ate] = ["$dia 00:00:00", (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d 00:00:00')];
            $nele = array_filter($periodos, static fn(array $p) => $p['inicio'] < $ate && $p['fim'] > $de);
            if ($nele !== []) {
                $livre[] = ['dia' => $dia, 'periodos' => array_map(static fn(array $p) => ['inicio' => max($p['inicio'], $de), 'fim' => min($p['fim'], $ate), 'nota' => $p['nota']], array_values($nele))];
            }
        }
        return $livre;
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
