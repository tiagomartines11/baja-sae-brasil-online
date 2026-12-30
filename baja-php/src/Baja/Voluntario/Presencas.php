<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Alocacao\Retrato;
use Baja\Voluntario\Alocacao\Retratos;
use DateTimeImmutable;

/**
 * Who came to work, day by day (BAJAAPP-154).
 *
 * A MARK is about one person, one activity and one day:
 *
 *     veio      they came
 *     parte     they came for part of the day
 *     faltou    they did not come
 *
 * NO MARK MEANS THAT NOBODY CHECKED. It is never read as "faltou". A mark can
 * be changed or taken away, and each change is in the record of every change,
 * with who and when. It changes nothing else: no e-mail, no place, no state.
 *
 * WHO SEES. Whoever marks, and voluntario.read, which marks nothing.
 *
 * WHO MARKS. Whoever has voluntario.demand on the activity: HR, on all of
 * them and at any time, and who leads an activity, there and below. A leader's
 * role ends with the event's last day. For DIAS_DEPOIS more days they may
 * still mark here, and only here: the role itself does not get longer.
 *
 * TWO PEOPLE MAY MARK THE SAME PERSON, and a phone without signal sends its
 * marks hours later. So each mark comes with what its author was looking at
 * ("vista"). If there is something else by now, nothing is written, and they
 * get both to choose from.
 */
final class Presencas
{
    public const VEIO = 'veio';
    public const PARTE = 'parte';
    public const FALTOU = 'faltou';
    public const MARCAS = [self::VEIO, self::PARTE, self::FALTOU];

    /** For how many days after the event who led an activity may still mark. */
    public const DIAS_DEPOIS = 2;

    /** How many marks one call may bring. Each takes a moment, and the round is locked meanwhile. */
    public const POR_VEZ = 100;

    // What happened to a mark, see marcar().
    public const SALVA = 'salva';
    public const OUTRA = 'outra';
    public const RECUSADA = 'recusada';

    public function __construct(private Banco $banco, private Clock $relogio, private Retratos $retratos, private Registro $registro)
    {
    }

    /**
     * The rounds this user may mark now, the latest first: from their first day until DIAS_DEPOIS after the last.
     *
     * @return list<array{rodada_id: int, nome: string, campanha: string, evento: ?string, inicio: string, fim: string, ate: ?string}> ate: the last day on which they may mark; null: no end, for HR
     */
    public function rodadas(User $usuario): array
    {
        $hoje = $this->hoje();
        $lista = [];
        foreach ($this->banco->linhas(
            "SELECT r.rodada_id, r.nome, r.inicio, r.fim, c.programa_id, c.nome AS campanha, e.titulo, e.nome AS evento_nome FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) LEFT JOIN evento e ON e.evento_id = r.evento_id
             WHERE r.conclusao = 'presenca' AND r.resultado_publicado_em IS NOT NULL AND r.inicio <= ? AND r.fim >= ? ORDER BY r.inicio DESC, r.rodada_id DESC",
            [$hoje, self::mais($hoje, -self::DIAS_DEPOIS)]
        ) as $r) {
            $suas = $this->suas($r, $usuario);
            if ($suas !== []) {
                $lista[] = [
                    'rodada_id' => (int) $r['rodada_id'], 'nome' => $r['nome'], 'campanha' => $r['campanha'], 'evento' => NomeEvento::de(['titulo' => $r['titulo'], 'nome' => $r['evento_nome']]) ?: null,
                    'inicio' => $r['inicio'], 'fim' => $r['fim'], 'ate' => $suas === null ? null : self::ate($r),
                ];
            }
        }
        return $lista;
    }

    /**
     * Who works on one day, by activity, and what is marked.
     *
     * Somebody on two activities is in both, and has a mark in each. Somebody moved in the middle of the day is where they worked before, too.
     *
     * @param string|null $dia AAAA-MM-DD; null: today, or the nearest day of the round
     * @param bool $soSuas only what they mark, also for who may see all of it: the page of who leads an activity
     * @return array{rodada_id: int, nome: string, campanha: string, inicio: string, fim: string, hoje: string, ate: ?string, dia: string,
     *         dias: list<array{dia: string, futuro: bool, atividades: int, conferidas: int, lugares: int, veio: int, parte: int, faltou: int, sem_marca: int}>,
     *         atividades: list<array{atividade_id: int, nome: string, pode_marcar: bool, pessoas: list<array{candidatura_id: int, nome: string, horas: list<array{inicio: string, fim: string}>, saiu: bool, marca: ?string, por: ?string, em: ?string}>}>}
     *         ate: as in rodadas(). dias: every day of the round. lugares: how many marks the day needs, one for each person on each activity. conferidas: activities with nobody left to mark
     *         atividades: only those with somebody. pode_marcar: false for who has only voluntario.read, who sees all of them. saiu: they are marked, and the allocation no longer has them there. por: the username of who marked it last. em: AAAA-MM-DD HH:MM:SS
     * @throws Recusado SEM_PERMISSAO, also when there is no such round. ESTADO: nobody has a place there yet, or it is a round of reports, or a leader's time to mark is over. VALOR_INVALIDO: not a day of the round
     */
    public function quadro(int $rodadaId, ?string $dia, User $leitor, bool $soSuas = false): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId) ?? throw AcessoRodada::recusar();
        $ve = !$soSuas && AcessoRodada::pode($r, $leitor, Permission::VOLUNTARIO_READ); // All of it, also without marking any.
        $suas = $ve ? $this->suas($r, $leitor) : $this->exigir($r, $leitor);
        self::conferir($r);
        $hoje = $this->hoje();
        $dia ??= max($r['inicio'], min($hoje, $r['fim']));
        $todos = $this->lugares($r, $ve ? null : $suas);
        $dias = array_unique([...LinhasDemanda::dias($r), ...array_keys($todos)]);
        sort($dias);
        if (!in_array($dia, $dias, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha um dia do evento.');
        }
        return [
            'rodada_id' => $rodadaId, 'nome' => $r['nome'], 'campanha' => $r['campanha_nome'], 'inicio' => $r['inicio'], 'fim' => $r['fim'], 'hoje' => $hoje, 'ate' => $suas === null || $suas === [] ? null : self::ate($r), 'dia' => $dia,
            'dias' => array_map(static fn(string $d): array => ['dia' => $d, 'futuro' => $d > $hoje] + self::conta($todos[$d] ?? []), $dias),
            'atividades' => array_map(static fn(array $a): array => $a + ['pode_marcar' => $suas === null || in_array($a['atividade_id'], $suas, true)], $todos[$dia] ?? []),
        ];
    }

    /**
     * Writes these marks. Each one stands by itself: some may be saved and others not.
     *
     * Sending the same twice is the same as once, so a phone that does not know whether its marks arrived sends them again.
     *
     * @param list<array{candidatura_id: int, atividade_id: int, marca: ?string, vista: ?string}> $marcas up to POR_VEZ. marca: null takes the mark away. vista: the mark that was there when they decided; null: none
     * @return list<array{candidatura_id: int, atividade_id: int, resultado: string, marca: ?string, por: ?string, minha: bool, em: ?string, motivo: ?string}> in the same order
     *         resultado: SALVA. OUTRA: somebody marked something else meanwhile, and nothing was written. RECUSADA: it can never be saved, and motivo says why, in words
     *         marca, por and em: what is there now. minha: this same user marked it
     * @throws Recusado as in quadro(), and VALOR_INVALIDO for a day that did not begin yet
     */
    public function marcar(int $rodadaId, string $dia, array $marcas, User $autor): array
    {
        if ($marcas === [] || count($marcas) > self::POR_VEZ) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Mande de 1 a ' . self::POR_VEZ . ' marcas por vez.');
        }
        foreach ($marcas as $m) {
            foreach ([$m['marca'], $m['vista']] as $marca) {
                if ($marca !== null && !in_array($marca, self::MARCAS, true)) {
                    throw new Recusado(Recusado::VALOR_INVALIDO, 'Marca desconhecida.');
                }
            }
        }
        return $this->banco->transacao(function () use ($rodadaId, $dia, $marcas, $autor): array {
            $r = AcessoRodada::ler($this->banco, $rodadaId, travar: true) ?? throw AcessoRodada::recusar();
            $suas = $this->exigir($r, $autor);
            if (!Datas::valida($dia) || $dia > $this->hoje()) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Este dia ainda não chegou: a presença é marcada no próprio dia, ou depois.');
            }
            $ha = $this->guardadas($rodadaId, $dia);
            $trabalham = $this->trabalhamEm($rodadaId, $dia);
            $feitas = [];
            foreach ($marcas as $m) {
                $chave = "{$m['candidatura_id']} {$m['atividade_id']}";
                $atual = $ha[$chave] ?? null;
                $motivo = match (true) {
                    $suas !== null && !in_array($m['atividade_id'], $suas, true) => 'Você não marca a presença desta atividade.',
                    $atual === null && !isset($trabalham[$chave]) => 'A pessoa não está nesta atividade neste dia. Se ela trabalhou aí, avise o RH.',
                    default => null,
                };
                $resultado = match (true) {
                    $motivo !== null => self::RECUSADA,
                    // The same as is there already, whoever marked it: nothing to decide.
                    ($atual['marca'] ?? null) === $m['marca'] => self::SALVA,
                    ($atual['marca'] ?? null) !== $m['vista'] => self::OUTRA,
                    default => null,
                };
                if ($resultado === null) {
                    $atual = $ha[$chave] = $this->gravar($m, $dia, $atual !== null, $autor);
                    $resultado = self::SALVA;
                }
                // Somebody who may not mark there is not told what is marked either.
                $mostra = $resultado === self::RECUSADA ? null : $atual;
                $feitas[] = [
                    'candidatura_id' => $m['candidatura_id'], 'atividade_id' => $m['atividade_id'], 'resultado' => $resultado, 'marca' => $mostra['marca'] ?? null, 'por' => $mostra['por'] ?? null,
                    'minha' => $mostra !== null && (int) $mostra['autor_id'] === (int) $autor->getUserId(), 'em' => $mostra['em'] ?? null, 'motivo' => $motivo,
                ];
            }
            return $feitas;
        });
    }

    /** Does this user mark somewhere because they lead, or led until a day or two ago? For the menu: what they may do is asked again everywhere. */
    public function lideraAlgo(User $usuario): bool
    {
        return array_filter($this->rodadas($usuario), static fn(array $r): bool => $r['ate'] !== null) !== [];
    }

    /** The last day on which who led an activity of this round may mark. */
    public static function ate(array $rodada): string
    {
        return self::mais($rodada['fim'], self::DIAS_DEPOIS);
    }

    /**
     * Where somebody works, or worked before they were moved during the day: each activity and day once, with the hours. Only what the allocation says; for the services that need it.
     *
     * @return array<string, array{atividade: array{atividade_id: int, atividade_catalogo_id: int, codigo: string, nome: string}, dia: ?string, horas: list<array{inicio: string, fim: string}>}>
     */
    public static function trabalhos(Retrato $retrato, int $candidaturaId): array
    {
        $agora = array_map(static fn(int $d): array => ['inicio' => $retrato->inicio($candidaturaId, $d)] + $retrato->linhas()[$d], $retrato->lugares()[$candidaturaId] ?? []);
        $trabalhos = [];
        foreach ([...$retrato->feitas($candidaturaId), ...$agora] as $l) {
            foreach ($l['atividades'] as $a) {
                $chave = "{$a['atividade_id']} {$l['dia']}";
                $trabalhos[$chave] ??= ['atividade' => $a, 'dia' => $l['dia'], 'horas' => []];
                if ($l['inicio'] !== null) {
                    $trabalhos[$chave]['horas'][] = ['inicio' => $l['inicio'], 'fim' => $l['fim']];
                }
            }
        }
        return $trabalhos;
    }

    /** @return list<array{candidatura_id: int, pessoa_id: int, atividade_id: int, atividade_catalogo_id: int, dia: string, marca: string}> every mark of a round, for the services that need them. pessoa_id: the surviving record */
    public function daRodada(int $rodadaId): array
    {
        return array_map(static fn(array $m): array => ['candidatura_id' => (int) $m['candidatura_id'], 'pessoa_id' => (int) $m['pessoa_id'], 'atividade_id' => (int) $m['atividade_id'], 'atividade_catalogo_id' => (int) $m['atividade_catalogo_id']] + $m, $this->banco->linhas(
            Pessoas::DONO . ' SELECT m.candidatura_id, d.raiz AS pessoa_id, m.atividade_id, a.atividade_catalogo_id, m.dia, m.marca
             FROM voluntario_presenca m JOIN voluntario_atividade a USING (atividade_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             WHERE a.rodada_id = ? ORDER BY m.candidatura_id, m.dia, m.atividade_id',
            [$rodadaId]
        ));
    }

    // ---- Who may -----------------------------------------------------------

    /** @return int[]|null the activities this user may mark; null: all of them */
    private function exigir(array $r, User $usuario): ?array
    {
        $suas = $this->suas($r, $usuario);
        if ($suas === [] && $this->liderava($r, $usuario) !== []) {
            throw new Recusado(Recusado::ESTADO, 'O prazo para marcar a presença terminou em ' . (new DateTimeImmutable(self::ate($r)))->format('d/m/Y') . '. Se falta marcar ou corrigir algo, avise o RH.');
        }
        if ($suas === []) {
            throw AcessoRodada::recusar();
        }
        self::conferir($r);
        return $suas;
    }

    /** Is there any attendance in this round? */
    private static function conferir(array $r): void
    {
        if ($r['conclusao'] !== 'presenca') {
            throw new Recusado(Recusado::ESTADO, 'Numa rodada de relatórios não há presença para marcar.');
        }
        if ($r['resultado_publicado_em'] === null) {
            throw new Recusado(Recusado::ESTADO, 'O resultado desta rodada não foi publicado.');
        }
    }

    /** @param array<string, mixed> $r with rodada_id, programa_id and fim @return int[]|null as in exigir(), without refusing: empty for none */
    private function suas(array $r, User $usuario): ?array
    {
        if (AcessoRodada::pode($r, $usuario, Permission::VOLUNTARIO_DEMAND)) {
            return null;
        }
        $lidera = $this->hoje() > $r['fim'] && $this->hoje() <= self::ate($r) ? $this->liderava($r, $usuario) : [];
        $pode = Authorization::canAnywhere($usuario, Permission::VOLUNTARIO_DEMAND)
            ? array_filter(array_keys($this->arvore($r)), static fn(int $id): bool => Authorization::can($usuario, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($id)))
            : [];
        return array_values(array_unique([...$pode, ...$lidera]));
    }

    /**
     * What this user led until the round ended, and what is below.
     *
     * Two things say so, and both are needed: they are on the activity's list, and the role lasted until the last day. HR takes somebody off the list also after the event, when there is no role left to take away.
     *
     * @return int[]
     */
    private function liderava(array $r, User $usuario): array
    {
        $lideradas = array_map(intval(...), $this->banco->coluna(
            Pessoas::DONO . " SELECT DISTINCT l.atividade_id FROM voluntario_atividade_lider l JOIN voluntario_atividade a USING (atividade_id) JOIN dono d ON d.pessoa_id = l.pessoa_id JOIN dono e ON e.raiz = d.raiz JOIN pessoa q ON q.pessoa_id = e.pessoa_id
             JOIN user_role g ON g.user_id = q.user_id AND g.scope_type = 'atividade' AND g.scope_id = CAST(l.atividade_id AS CHAR) JOIN role o ON o.role_id = g.role_id AND o.code = ?
             WHERE a.rodada_id = ? AND q.user_id = ? AND g.revoked_at IS NULL AND g.valid_until >= ?",
            [Lideres::PAPEL, $r['rodada_id'], $usuario->getUserId(), $r['fim']]
        ));
        if ($lideradas === []) {
            return [];
        }
        $arvore = new ArvoreAtividades($this->arvore($r));
        return array_values(array_unique(array_merge(...array_map(static fn(int $id): array => [$id, ...$arvore->abaixoDe($id)], $lideradas))));
    }

    /** @return array<int, int|null> every activity of the round => the one above it */
    private function arvore(array $r): array
    {
        return array_map(static fn(mixed $id): ?int => $id === null ? null : (int) $id, array_column($this->banco->linhas('SELECT atividade_id, parent_id FROM voluntario_atividade WHERE rodada_id = ?', [$r['rodada_id']]), 'parent_id', 'atividade_id'));
    }

    // ---- What is there -----------------------------------------------------

    /**
     * Everybody who works, or is marked, by day and activity.
     *
     * @param int[]|null $suas only these activities; null: all
     * @return array<string, list<array{atividade_id: int, nome: string, pessoas: list<array<string, mixed>>}>> as in quadro()
     */
    private function lugares(array $r, ?array $suas): array
    {
        $retrato = $this->retratos->de($r);
        $marcas = $this->guardadas((int) $r['rodada_id']);
        $lugares = [];
        $por = static function (int $atividadeId, string $dia, array $pessoa) use (&$lugares, $suas): void {
            if ($suas === null || in_array($atividadeId, $suas, true)) {
                $lugares[$dia][$atividadeId][] = $pessoa;
            }
        };
        $marca = static fn(?array $m): array => ['marca' => $m['marca'] ?? null, 'por' => $m['por'] ?? null, 'em' => $m['em'] ?? null];
        foreach ($this->retratos->gente($r) as $id => $p) {
            foreach (self::trabalhos($retrato, $id) as $t) {
                $chave = "$id {$t['atividade']['atividade_id']} {$t['dia']}";
                $por($t['atividade']['atividade_id'], $t['dia'], ['candidatura_id' => $id, 'nome' => $p['nome'], 'horas' => $t['horas'], 'saiu' => false] + $marca($marcas[$chave] ?? null));
                unset($marcas[$chave]);
            }
        }
        // Marked, and HR moved them or somebody took their place since. The mark stays: it says who was there.
        foreach ($marcas as $m) {
            $por((int) $m['atividade_id'], $m['dia'], ['candidatura_id' => (int) $m['candidatura_id'], 'nome' => $m['nome'], 'horas' => [], 'saiu' => true] + $marca($m));
        }
        $nomes = array_column($retrato->atividades(), 'nome', 'atividade_id');
        $ordem = array_flip(array_map(intval(...), $this->banco->coluna('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ? ORDER BY ordem, atividade_id', [$r['rodada_id']])));
        return array_map(static function (array $doDia) use ($nomes, $ordem): array {
            uksort($doDia, static fn(int $a, int $b): int => $ordem[$a] <=> $ordem[$b]);
            return array_map(static fn(int $id, array $pessoas): array => ['atividade_id' => $id, 'nome' => $nomes[$id], 'pessoas' => $pessoas], array_keys($doDia), $doDia);
        }, $lugares);
    }

    /** @param list<array{pessoas: list<array{marca: ?string}>}> $atividades of one day */
    private static function conta(array $atividades): array
    {
        $marcas = array_merge(...array_map(static fn(array $a): array => array_column($a['pessoas'], 'marca'), $atividades));
        $quantas = static fn(?string $marca): int => count(array_keys($marcas, $marca, true));
        return [
            'atividades' => count($atividades), 'conferidas' => count(array_filter($atividades, static fn(array $a): bool => !in_array(null, array_column($a['pessoas'], 'marca'), true))),
            'lugares' => count($marcas), 'veio' => $quantas(self::VEIO), 'parte' => $quantas(self::PARTE), 'faltou' => $quantas(self::FALTOU), 'sem_marca' => $quantas(null),
        ];
    }

    /** @return array<string, array<string, mixed>> the marks of a round, by "person activity day"; of one day, by "person activity" */
    private function guardadas(int $rodadaId, ?string $dia = null): array
    {
        $marcas = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . ' SELECT m.candidatura_id, m.atividade_id, m.dia, m.marca, m.autor_id, u.username AS por, m.marcado_em AS em, p.nome
             FROM voluntario_presenca m JOIN voluntario_atividade a USING (atividade_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
             LEFT JOIN user u ON u.user_id = m.autor_id WHERE a.rodada_id = ?' . ($dia === null ? '' : ' AND m.dia = ?') . ' ORDER BY p.nome, m.candidatura_id',
            [$rodadaId, ...($dia === null ? [] : [$dia])]
        ) as $m) {
            $marcas["{$m['candidatura_id']} {$m['atividade_id']}" . ($dia === null ? " {$m['dia']}" : '')] = $m;
        }
        return $marcas;
    }

    /**
     * Whom the allocation has, or had on the day itself, on each activity.
     *
     * Also whoever was taken off the place that day: the leader's phone may not know yet, and what they saw is worth keeping. Not somebody moved before the day came.
     *
     * @return array<string, true> "person activity"
     */
    private function trabalhamEm(int $rodadaId, string $dia): array
    {
        return array_fill_keys($this->banco->coluna(
            "SELECT DISTINCT CONCAT(a.candidatura_id, ' ', x.atividade_id) FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) JOIN voluntario_demanda_atividade x USING (demanda_id)
             WHERE d.rodada_id = ? AND d.dia = ? AND (a.encerrada_em IS NULL OR a.encerrada_em >= ?)",
            [$rodadaId, $dia, $dia]
        ), true);
    }

    /** @return array{marca: string, por: string, autor_id: int, em: string}|null as it is now; null: the mark was taken away */
    private function gravar(array $m, string $dia, bool $havia, User $autor): ?array
    {
        $chave = [$m['candidatura_id'], $m['atividade_id'], $dia];
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        $autorId = (int) $autor->getUserId();
        $this->registro->mudanca(Assunto::PRESENCA, $chave, Quem::usuario($autorId), fn(): int => match (true) {
            $m['marca'] === null => $this->banco->executar('DELETE FROM voluntario_presenca WHERE candidatura_id = ? AND atividade_id = ? AND dia = ?', $chave),
            $havia => $this->banco->executar('UPDATE voluntario_presenca SET marca = ?, autor_id = ?, marcado_em = ? WHERE candidatura_id = ? AND atividade_id = ? AND dia = ?', [$m['marca'], $autorId, $agora, ...$chave]),
            default => $this->banco->inserir('voluntario_presenca', ['candidatura_id' => $chave[0], 'atividade_id' => $chave[1], 'dia' => $dia, 'marca' => $m['marca'], 'autor_id' => $autorId, 'marcado_em' => $agora]),
        });
        return $m['marca'] === null ? null : ['marca' => $m['marca'], 'por' => $autor->getUsername(), 'autor_id' => $autorId, 'em' => $agora];
    }

    private function hoje(): string
    {
        return $this->relogio->now()->format('Y-m-d');
    }

    private static function mais(string $dia, int $dias): string
    {
        return (new DateTimeImmutable($dia))->modify(sprintf('%+d days', $dias))->format('Y-m-d');
    }
}
