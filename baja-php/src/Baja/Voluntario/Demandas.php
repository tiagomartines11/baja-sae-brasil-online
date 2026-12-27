<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Baja\Voluntario\Alocacao\Confirmacao;
use Baja\Voluntario\Alocacao\Retratos;
use DateTimeImmutable;

/**
 * How many volunteers a round needs, and for what (BAJAAPP-119).
 *
 * A LINE is one person's job on one day, times how many people. The job may be
 * several activities, one after the other: FIN, then DIN, then SPP. Nobody has
 * two lines on one day. In a round of reports a line has no day.
 *
 * WHOM IT ASKS FOR. "Comitê", which is whoever has a seat at that event (see
 * Papel, the only place with that rule), or one rank, or a rank or any above
 * it, or nobody in particular. Somebody who is Comitê does not count for a
 * line that asks for exactly one rank (Motor::aceita).
 *
 * WHO. Needs voluntario.demand on EVERY activity of the line, to change it. HR
 * has it on the program. Who leads an activity has it there and below: they
 * edit the lines that are only theirs, and only see a line shared with another
 * activity. Every change is written down.
 *
 * A LINE WITH PEOPLE ON IT. Before the result is published, it may always
 * change, also when an approved selection put people on it: the approval stops
 * counting, and the next run places them again (Selecoes). After that, people
 * know what they will do. Its note may change, and its quantity, not below how
 * many they are. HR may also change its hours and its activities. The people
 * on it are checked again: whoever no longer fits has to be confirmed with a
 * reason, and somebody who is kept away from one of the new activities has to
 * be moved first. Its day, rank and credential never change.
 */
final class Demandas
{
    private LinhasDemanda $linhas;

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Retratos $retratos)
    {
        $this->linhas = new LinhasDemanda($banco);
    }

    /**
     * The lines this user may see, by day and hour. Not in pages: they are the round's timetable.
     *
     * @return list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, horas_proprias: bool, quantidade: int, ocupadas: int, estado: string,
     *         comite: bool, cargo: array{cargo_id: int, codigo: string, nome: string, exato: bool}|null, credencial: array{tipo_credencial_id: int, codigo: string, nome: string}|null,
     *         atividades: list<array{atividade_id: int, codigo: string, nome: string}>, nota: ?string, pode_editar: bool}>
     *         inicio and fim: AAAA-MM-DD HH:MM:SS, the round's normal day when horas_proprias is false. ocupadas: people counted on it now.
     *         comite: it asks for whoever is Comitê at the event. cargo is null then, which does not mean "any"
     * @throws Recusado SEM_PERMISSAO when they may see no activity of the round
     */
    public function listar(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId) ?? throw AcessoRodada::recusar();
        $suas = $this->suas($r, $leitor);
        if ($suas === []) {
            throw AcessoRodada::recusar();
        }
        $lista = [];
        foreach ($this->linhas->daRodada($r) as $l) {
            $ids = array_column($l['atividades'], 'atividade_id');
            if ($suas === null || array_intersect($ids, $suas) !== []) {
                $lista[] = $l + ['pode_editar' => $suas === null || array_diff($ids, $suas) === []];
            }
        }
        return $lista;
    }

    /**
     * The rounds where this user has voluntario.demand, the latest first. HR has it in the whole program, and who leads an activity, in that one.
     *
     * @return list<array{rodada_id: int, nome: string, campanha: string, programa_id: string, programa: string, evento: ?string, inicio: string, fim: string, publicada: bool, tudo: bool, atividades: list<array{atividade_id: int, nome: string}>}>
     *         tudo: every activity of the round. atividades: where they have it. It counts for the ones below too, which are not repeated here
     */
    public function minhas(User $usuario): array
    {
        $programas = array_values(array_filter(
            $this->banco->coluna('SELECT DISTINCT programa_id FROM voluntario_campanha'),
            static fn(string $p) => Authorization::can($usuario, Permission::VOLUNTARIO_DEMAND, ScopeNode::programa($p))
        ));
        [$onde, $valores] = [['1 = 0'], []];
        $entre = static function (string $sql, array $ids) use (&$onde, &$valores): void {
            if ($ids !== []) {
                $onde[] = sprintf($sql, Banco::marcas($ids));
                $valores = [...$valores, ...$ids];
            }
        };
        $dadas = static fn(ScopeType $tipo): array => array_values(array_map(static fn(ScopeNode $n) => $n->id, array_filter(Authorization::nodesGiving($usuario, Permission::VOLUNTARIO_DEMAND), static fn(ScopeNode $n) => $n->type === $tipo)));
        $entre('c.programa_id IN (%s)', $programas);
        $entre('r.evento_id IN (%s)', $dadas(ScopeType::EVENTO));
        $entre('r.rodada_id IN (SELECT rodada_id FROM voluntario_atividade WHERE atividade_id IN (%s))', $dadas(ScopeType::ATIVIDADE));
        $rodadas = $this->banco->linhas(
            'SELECT r.*, c.nome AS campanha, c.programa_id, p.nome AS programa, e.titulo, e.nome AS evento_nome FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) JOIN programa p ON p.programa_id = c.programa_id
             LEFT JOIN evento e ON e.evento_id = r.evento_id WHERE ' . implode(' OR ', $onde) . ' ORDER BY r.inicio DESC, r.rodada_id DESC',
            $valores
        );
        $atividades = [];
        foreach ($rodadas === [] ? [] : $this->banco->linhas('SELECT a.rodada_id, a.atividade_id, a.parent_id, COALESCE(a.nome, k.nome) AS nome FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id IN (' . Banco::marcas($rodadas) . ') ORDER BY a.ordem, a.atividade_id', array_column($rodadas, 'rodada_id')) as $a) {
            $atividades[$a['rodada_id']][(int) $a['atividade_id']] = $a;
        }
        $lista = [];
        foreach ($rodadas as $r) {
            $todas = $atividades[$r['rodada_id']] ?? [];
            $suas = $this->suas($r, $usuario);
            $delas = $suas === null ? $todas : array_intersect_key($todas, array_flip($suas));
            if ($suas === []) {
                continue;
            }
            $lista[] = [
                'rodada_id' => (int) $r['rodada_id'], 'nome' => $r['nome'], 'campanha' => $r['campanha'], 'programa_id' => $r['programa_id'], 'programa' => $r['programa'], 'evento' => self::evento($r),
                'inicio' => $r['inicio'], 'fim' => $r['fim'], 'publicada' => $r['resultado_publicado_em'] !== null, 'tudo' => count($delas) === count($todas),
                'atividades' => array_values(array_map(static fn(array $a) => ['atividade_id' => (int) $a['atividade_id'], 'nome' => $a['nome']], array_filter($delas, static fn(array $a) => !isset($delas[(int) $a['parent_id']])))),
            ];
        }
        return $lista;
    }

    /**
     * What a line of this round may have, for the page where it is written. For whoever may write one: HR, and who leads an activity of the round.
     *
     * @return array{rodada_id: int, nome: string, campanha: string, evento: ?string, conclusao: string, inicio: string, fim: string, dias: string[], horas: array{inicio: string, fim: string}|null, publicada: bool,
     *         atividades: list<array{atividade_id: int, nome: string, parent_id: ?int, nivel: int, pode_usar: bool}>, comite: array{codigo: string, nome: string}, cargos: list<array{cargo_id: int, codigo: string, nome: string}>, credenciais: list<array{tipo_credencial_id: int, codigo: string, nome: string}>}
     *         conclusao: presenca, or entrega (reports, whose lines have no day). dias: empty for reports. horas: of a normal day, "HH:MM"; null while HR has not set them. atividades: a tree in order. cargos: the lowest first. comite: the choice that is not a rank, sent as comite in salvar()
     * @throws Recusado SEM_PERMISSAO, also when there is no such round
     */
    public function opcoes(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::ler($this->banco, $rodadaId) ?? throw AcessoRodada::recusar();
        $suas = $this->suas($r, $leitor);
        if ($suas === []) {
            throw AcessoRodada::recusar();
        }
        $programas = $this->cadastros->programaEAcima((string) $r['programa_id']);
        $lista = fn(string $sql): array => $this->banco->linhas(sprintf($sql, Banco::marcas($programas)), $programas);
        return [
            'rodada_id' => $rodadaId, 'nome' => $r['nome'], 'campanha' => $r['campanha_nome'], 'evento' => self::evento($this->banco->linha('SELECT titulo, nome AS evento_nome FROM evento WHERE evento_id = ?', [$r['evento_id']]) ?? []),
            'conclusao' => $r['conclusao'], 'inicio' => $r['inicio'], 'fim' => $r['fim'], 'dias' => $r['conclusao'] === 'entrega' ? [] : LinhasDemanda::dias($r),
            'horas' => $r['dia_comeca'] === null ? null : ['inicio' => substr($r['dia_comeca'], 0, 5), 'fim' => substr($r['dia_termina'], 0, 5)], 'publicada' => $r['resultado_publicado_em'] !== null,
            'atividades' => array_map(static fn(array $a) => array_diff_key($a, ['atividade_catalogo_id' => 0]) + ['pode_usar' => $suas === null || in_array($a['atividade_id'], $suas, true)], $this->arvore($rodadaId)),
            'comite' => Papel::de(true, null),
            'cargos' => $lista('SELECT cargo_id, codigo, nome FROM cargo WHERE ativo = 1 AND programa_id IN (%s) ORDER BY ordem, cargo_id'),
            'credenciais' => $lista('SELECT tipo_credencial_id, codigo, nome FROM tipo_credencial WHERE ativo = 1 AND programa_id IN (%s) ORDER BY nome, tipo_credencial_id'),
        ];
    }

    /**
     * How many people one event needs and has, by activity, day and what the line asks for. It adds up every round of the event that people go to
     * (graduates and comissários are two rounds), and leaves out the rounds of reports and the closed lines.
     *
     * A place is counted under what its LINE asks for, not under what the person on it is: a Comitê whom HR put on a line for Juiz fills a place of Juiz.
     * "Juiz or above" is under Juiz, and ou_acima says how many of those places it is.
     *
     * A line with several activities is counted in each of them, because each needs the person. In "dias" and "total" it is counted once. So the activities may add up to more than the total.
     *
     * HR sees everything. Who leads an activity sees only the lines of theirs, under their activities only, and tudo is false.
     *
     * @return array{evento_id: string, nome: string, tudo: bool, rodadas: list<array{rodada_id: int, nome: string, publicada: bool}>,
     *         papeis: list<array{chave: string, codigo: ?string, nome: ?string}>,
     *         atividades: list<array{atividade_catalogo_id: int, nome: string, dias: array<string, array<string, array{precisa: int, ocupadas: int, ou_acima: int}>>, total: array<string, array{precisa: int, ocupadas: int, ou_acima: int}>}>,
     *         dias: array<string, array<string, array{precisa: int, ocupadas: int, ou_acima: int}>>, total: array<string, array{precisa: int, ocupadas: int, ou_acima: int}>}
     *         papeis: the columns, in order: Comitê, the ranks from the highest to the lowest, and last the lines that ask for nothing (codigo and nome null). From the ranks on file, and a rank no longer used is here only if a line asks for it.
     *         atividades: those with a line, in the order of the rounds' trees. Everywhere else, the numbers are by the "chave" of papeis, and one with no line is left out. dias: by AAAA-MM-DD, every day of the rounds, also one with no line
     * @throws Recusado SEM_PERMISSAO, also when there is no such event, or it has no round people go to
     */
    public function doEvento(string $eventoId, User $leitor): array
    {
        $rodadas = $dias = $papeis = $programas = $atividades = $porDia = $total = [];
        $tudo = true;
        foreach ($this->banco->coluna("SELECT rodada_id FROM voluntario_rodada WHERE evento_id = ? AND conclusao = 'presenca' ORDER BY inicio, rodada_id", [$eventoId]) as $id) {
            $r = AcessoRodada::ler($this->banco, (int) $id);
            $suas = $r === null ? [] : $this->suas($r, $leitor);
            $tudo = $tudo && $suas === null;
            if ($suas === []) {
                continue;
            }
            $rodadas[] = ['rodada_id' => (int) $id, 'nome' => $r['nome'], 'publicada' => $r['resultado_publicado_em'] !== null];
            $dias = [...$dias, ...LinhasDemanda::dias($r)];
            $programas = [...$programas, ...$this->cadastros->programaEAcima((string) $r['programa_id'])];
            foreach ($this->arvore((int) $id) as $a) {
                $atividades[$a['atividade_catalogo_id']] ??= ['atividade_catalogo_id' => $a['atividade_catalogo_id'], 'nome' => $a['nome'], 'dias' => [], 'total' => []];
            }
            foreach ($this->linhas->daRodada($r, soAbertas: true) as $l) {
                $delas = $suas === null ? $l['atividades'] : array_filter($l['atividades'], static fn(array $a) => in_array($a['atividade_id'], $suas, true));
                if ($delas === []) {
                    continue;
                }
                $chave = self::chave($l);
                $papeis[$chave] = $l['cargo'];
                self::somar($porDia[$l['dia']][$chave], $l);
                self::somar($total[$chave], $l);
                foreach ($delas as $a) {
                    self::somar($atividades[$a['atividade_catalogo_id']]['dias'][$l['dia']][$chave], $l);
                    self::somar($atividades[$a['atividade_catalogo_id']]['total'][$chave], $l);
                }
            }
        }
        if ($rodadas === []) {
            throw AcessoRodada::recusar();
        }
        $dias = array_fill_keys(array_unique($dias), []);
        ksort($dias);
        return [
            'evento_id' => $eventoId, 'nome' => (string) self::evento($this->banco->linha('SELECT titulo, nome AS evento_nome FROM evento WHERE evento_id = ?', [$eventoId]) ?? []), 'tudo' => $tudo, 'rodadas' => $rodadas,
            'papeis' => $this->papeis(array_values(array_unique($programas)), $papeis),
            'atividades' => array_values(array_map(static fn(array $a) => ['dias' => array_replace($dias, $a['dias'])] + $a, array_filter($atividades, static fn(array $a) => $a['total'] !== []))),
            'dias' => array_replace($dias, $porDia), 'total' => $total,
        ];
    }

    /** What doEvento() counts a line under. Not a rank's code, which could be the same in two programs, or be one of these words. */
    private static function chave(array $linha): string
    {
        return $linha['comite'] ? Papel::COMITE : ($linha['cargo'] === null ? 'qualquer' : "cargo-{$linha['cargo']['cargo_id']}");
    }

    /** Adds the places of this line. @param array{precisa: int, ocupadas: int, ou_acima: int}|null $conta */
    private static function somar(?array &$conta, array $linha): void
    {
        $conta ??= ['precisa' => 0, 'ocupadas' => 0, 'ou_acima' => 0];
        $conta['precisa'] += $linha['quantidade'];
        $conta['ocupadas'] += $linha['ocupadas'];
        $conta['ou_acima'] += $linha['cargo'] !== null && !$linha['cargo']['exato'] ? $linha['quantidade'] : 0;
    }

    /**
     * The columns of doEvento(): Comitê, the ranks in use and those a line asks for, from the highest down, and the lines that ask for nothing.
     *
     * @param array<string, ?array> $usados by chave, what the lines ask for
     * @return list<array{chave: string, codigo: ?string, nome: ?string}>
     */
    private function papeis(array $programas, array $usados): array
    {
        $cargos = [];
        foreach ($this->banco->linhas('SELECT cargo_id, codigo, nome, ativo FROM cargo WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY ordem DESC, cargo_id DESC', $programas) as $c) {
            if ($c['ativo'] || isset($usados["cargo-{$c['cargo_id']}"])) {
                $cargos[] = ['chave' => "cargo-{$c['cargo_id']}", 'codigo' => $c['codigo'], 'nome' => $c['nome']];
            }
        }
        return [['chave' => Papel::COMITE] + Papel::de(true, null), ...$cargos, ['chave' => 'qualquer', 'codigo' => null, 'nome' => null]];
    }

    /** @return list<array{atividade_id: int, atividade_catalogo_id: int, nome: string, parent_id: ?int, nivel: int}> the activities of a round, each one followed by those under it */
    private function arvore(int $rodadaId): array
    {
        $abaixo = [];
        foreach ($this->banco->linhas('SELECT a.atividade_id, a.atividade_catalogo_id, COALESCE(a.nome, k.nome) AS nome, a.parent_id FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? ORDER BY a.ordem, a.atividade_id', [$rodadaId]) as $a) {
            $abaixo[(int) $a['parent_id']][] = $a;
        }
        $arvore = static function (int $de, int $nivel) use (&$arvore, $abaixo): array {
            return array_merge(...array_map(static fn(array $a) => [
                ['atividade_id' => (int) $a['atividade_id'], 'atividade_catalogo_id' => (int) $a['atividade_catalogo_id'], 'nome' => $a['nome'], 'parent_id' => $de === 0 ? null : $de, 'nivel' => $nivel],
                ...$arvore((int) $a['atividade_id'], $nivel + 1),
            ], $abaixo[$de] ?? []));
        };
        return $arvore(0, 0);
    }

    /** The name of a round's event; null while it has none. */
    private static function evento(array $linha): ?string
    {
        return NomeEvento::de(['titulo' => $linha['titulo'] ?? null, 'nome' => $linha['evento_nome'] ?? null]) ?: null;
    }

    /**
     * Creates a line, or changes one ($demandaId).
     *
     * @param array{atividades: int[], quantidade: int, dia?: ?string, inicio?: ?string, fim?: ?string, comite?: bool, cargo_id?: ?int, cargo_exato?: bool, tipo_credencial_id?: ?int, nota?: ?string} $dados
     *        the whole line, also when changing it. atividades: atividade_id of this round, in order. dia: AAAA-MM-DD, required in a round people go to.
     *        inicio and fim: "HH:MM", or neither, for the round's normal day. An end before the start is on the next day.
     *        comite: asks for whoever is Comitê at the event, and then cargo_id is null. cargo_exato: that rank only, also when left out; false: that rank or any above it
     * @param string $motivo     why, when the change no longer suits somebody on the line
     * @param bool   $mesmoAssim HR saw previa(), or the refusal CONFIRMAR, and changes it all the same
     * @return int demanda_id
     * @throws Recusado VALOR_INVALIDO, with what to correct. ESTADO: no hours, and the round has no normal day yet.
     *         EM_USO: the result is published, people are counted on it, and this may not change any more, or somebody is kept away from one of the new activities.
     *         CONFIRMAR: somebody on it no longer fits
     */
    public function salvar(int $rodadaId, ?int $demandaId, array $dados, User $autor, string $motivo = '', bool $mesmoAssim = false): int
    {
        return $this->banco->transacao(function () use ($rodadaId, $demandaId, $dados, $autor, $motivo, $mesmoAssim): int {
            $r = AcessoRodada::ler($this->banco, $rodadaId, travar: true) ?? throw AcessoRodada::recusar();
            $antes = $demandaId === null ? null : ($this->linhas->daRodada($r, soEsta: $demandaId)[$demandaId] ?? throw AcessoRodada::recusar());
            $this->exigirTodas($r, $autor, $antes === null ? [] : array_column($antes['atividades'], 'atividade_id'));
            [$valores, $atividades] = $this->conferir($r, $dados);
            $this->exigirTodas($r, $autor, $atividades);
            $porque = null;
            if ($antes !== null && self::prende($r, $antes) && $this->mudaOcupada($r, $antes, $valores, $atividades, $autor)) {
                $efeito = $this->efeito($r, $antes, $valores, $atividades);
                if ($efeito['impedem'] !== []) {
                    throw new Recusado(Recusado::EM_USO, count($efeito['impedem']) . ' pessoa(s) desta linha ficam fora de uma das novas atividades, por decisão do RH. Mude-as de lugar antes.');
                }
                $porque = Confirmacao::motivo($efeito['nao_cabem'] === [] ? [] : [count($efeito['nao_cabem']) . ' pessoa(s) desta linha não cabem mais nela.'], $motivo, $mesmoAssim, '%s Veja quem são. Para mudar mesmo assim, confirme e diga o motivo.');
            }
            if ($demandaId === null) {
                $demandaId = $this->banco->inserir('voluntario_demanda', ['rodada_id' => $rodadaId, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora()] + $valores);
            } else {
                $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($valores)));
                $this->banco->executar("UPDATE voluntario_demanda SET $atribuicoes WHERE demanda_id = ?", [...array_values($valores), $demandaId]);
                $this->banco->executar('DELETE FROM voluntario_demanda_atividade WHERE demanda_id = ?', [$demandaId]);
            }
            foreach ($atividades as $i => $atividadeId) {
                $this->banco->inserir('voluntario_demanda_atividade', ['demanda_id' => $demandaId, 'ordem' => $i + 1, 'atividade_id' => $atividadeId]);
            }
            $this->registrar($r, $demandaId, $antes, $autor, $porque);
            return $demandaId;
        });
    }

    /**
     * What salvar() would do to the people on the line, before saving. After the result is published, HR (voluntario.manage) may change the hours and the
     * activities of a line that has people. The day never changes.
     *
     * @param array<string, mixed> $dados as in salvar()
     * @return array{nao_cabem: list<array{candidatura_id: int, nome: string, avisos: string[]}>, impedem: list<array{candidatura_id: int, nome: string}>, confirmar_de_novo: int}
     *         nao_cabem: to be confirmed with a reason. impedem: kept away from one of the new activities, so salvar() refuses until they are moved. confirmar_de_novo: people who were sent something that would now be different
     */
    public function previa(int $demandaId, array $dados, User $leitor): array
    {
        [$r, $antes] = $this->linha($demandaId);
        [$valores, $atividades] = $this->conferir($r, $dados);
        $this->exigirTodas($r, $leitor, [...array_column($antes['atividades'], 'atividade_id'), ...$atividades]);
        return self::prende($r, $antes) && $this->mudaOcupada($r, $antes, $valores, $atividades, $leitor) ? $this->efeito($r, $antes, $valores, $atividades) : ['nao_cabem' => [], 'impedem' => [], 'confirmar_de_novo' => 0];
    }

    /** No longer needed. It stays on file, and may be opened again. @throws Recusado EM_USO when the result is published and people are counted on it */
    public function fechar(int $demandaId, User $autor): void
    {
        $this->mudarEstado($demandaId, 'fechada', $autor);
    }

    public function reabrir(int $demandaId, User $autor): void
    {
        $this->mudarEstado($demandaId, 'aberta', $autor);
    }

    /**
     * @return list<array{antes: ?array, depois: array, motivo: ?string, quem: ?string, quando: string}> the newest first. antes and depois: atividades (names), dia, horas ("HH:MM-HH:MM", null for
     *         the normal day), quantidade, comite, cargo, cargo_exato, credencial, nota, estado. motivo: why it was changed although somebody no longer fitted; only for HR, null for who leads the activity
     */
    public function mudancas(int $demandaId, User $leitor): array
    {
        [$r, $linha] = $this->linha($demandaId);
        $suas = $this->suas($r, $leitor);
        if ($suas !== null && array_intersect(array_column($linha['atividades'], 'atividade_id'), $suas) === []) {
            throw AcessoRodada::recusar();
        }
        $ler = static fn(string $json): array => json_decode($json, true) + ['comite' => false]; // Written before a line could ask for Comitê.
        return array_map(static fn(array $m) => ['motivo' => $suas === null ? $m['motivo'] : null, 'antes' => $m['antes'] === null ? null : $ler($m['antes']), 'depois' => $ler($m['depois']), 'quem' => $m['quem'], 'quando' => $m['quando']], $this->banco->linhas(
            'SELECT m.antes, m.depois, m.motivo, u.username AS quem, m.criado_em AS quando FROM voluntario_demanda_mudanca m LEFT JOIN user u ON u.user_id = m.autor_id WHERE m.demanda_id = ? ORDER BY m.mudanca_id DESC',
            [$demandaId]
        ));
    }

    private function mudarEstado(int $demandaId, string $estado, User $autor): void
    {
        $rodadaId = $this->rodadaDa($demandaId);
        $this->banco->transacao(function () use ($rodadaId, $demandaId, $estado, $autor): void {
            [$r, $antes] = $this->linha($demandaId, AcessoRodada::ler($this->banco, $rodadaId, travar: true));
            $this->exigirTodas($r, $autor, array_column($antes['atividades'], 'atividade_id'));
            if ($antes['estado'] === $estado) {
                return;
            }
            if (self::prende($r, $antes)) {
                throw new Recusado(Recusado::EM_USO, 'Há pessoas contadas nesta linha. Tire-as antes de fechar.');
            }
            $this->banco->executar('UPDATE voluntario_demanda SET estado = ? WHERE demanda_id = ?', [$estado, $demandaId]);
            $this->registrar($r, $demandaId, $antes, $autor);
        });
    }

    /** @return array{0: array, 1: array} the round and the line */
    private function linha(int $demandaId, ?array $rodada = null): array
    {
        $r = $rodada ?? AcessoRodada::ler($this->banco, $this->rodadaDa($demandaId)) ?? throw AcessoRodada::recusar();
        return [$r, $this->linhas->daRodada($r, soEsta: $demandaId)[$demandaId]];
    }

    private function rodadaDa(int $demandaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_demanda WHERE demanda_id = ?', [$demandaId]);
    }

    /** @return array{0: array<string, mixed>, 1: int[]} the columns, and the activities in order */
    private function conferir(array $r, array $d): array
    {
        $erro = static fn(string $m) => new Recusado(Recusado::VALOR_INVALIDO, $m);
        $d += ['atividades' => [], 'quantidade' => null, 'dia' => null, 'inicio' => null, 'fim' => null, 'comite' => false, 'cargo_id' => null, 'cargo_exato' => true, 'tipo_credencial_id' => null, 'nota' => null];
        if (array_diff_key($d, array_flip(['atividades', 'quantidade', 'dia', 'inicio', 'fim', 'comite', 'cargo_id', 'cargo_exato', 'tipo_credencial_id', 'nota'])) !== []) {
            throw $erro('Há um campo desconhecido na linha da demanda.');
        }
        $atividades = is_array($d['atividades']) ? array_values($d['atividades']) : [];
        $daRodada = array_map('intval', $this->banco->coluna('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ?', [$r['rodada_id']]));
        if ($atividades === [] || count($atividades) > 10 || array_filter($atividades, static fn(mixed $id) => !in_array($id, $daRodada, true)) !== [] || count(array_unique($atividades)) !== count($atividades)) {
            throw $erro('Escolha as atividades da linha entre as desta rodada, cada uma só uma vez.');
        }
        if (!is_int($d['quantidade']) || $d['quantidade'] < 1 || $d['quantidade'] > 1000) {
            throw $erro('Diga quantas pessoas são precisas, de 1 a 1000.');
        }
        $nota = $d['nota'] === null || trim((string) $d['nota']) === '' ? null : trim((string) $d['nota']);
        if (mb_strlen((string) $nota) > 200) {
            throw $erro('A observação tem até 200 caracteres.');
        }
        if (!is_bool($d['comite']) || !is_bool($d['cargo_exato'])) {
            throw $erro('Diga com sim ou não se a linha pede Comitê, e se pede só este cargo.');
        }
        if ($d['comite'] && $d['cargo_id'] !== null) {
            throw $erro('Uma linha pede Comitê ou um cargo, não os dois.');
        }
        $programas = $this->cadastros->programaEAcima((string) $r['programa_id']);
        foreach (['cargo_id' => ['cargo', 'Este cargo'], 'tipo_credencial_id' => ['tipo_credencial', 'Esta credencial']] as $campo => [$tabela, $qual]) {
            if ($d[$campo] !== null && $this->banco->valor("SELECT 1 FROM $tabela WHERE $campo = ? AND programa_id IN (" . Banco::marcas($programas) . ')', [$d[$campo], ...$programas]) === null) {
                throw $erro("$qual não é deste programa.");
            }
        }
        [$inicio, $fim] = $this->horas($r, $d);
        return [[
            'dia' => $d['dia'], 'inicio' => $inicio, 'fim' => $fim, 'quantidade' => $d['quantidade'], 'cargo_id' => $d['cargo_id'], 'cargo_exato' => (int) ($d['cargo_id'] !== null && $d['cargo_exato']), 'pede_comite' => (int) $d['comite'],
            'tipo_credencial_id' => $d['tipo_credencial_id'], 'nota' => $nota,
        ], $atividades];
    }

    /** @return array{0: ?string, 1: ?string} the line's own hours, as they are stored; both null for the normal day */
    private function horas(array $r, array $d): array
    {
        if ($r['conclusao'] === 'entrega') {
            return $d['dia'] === null && $d['inicio'] === null && $d['fim'] === null ? [null, null] : throw new Recusado(Recusado::VALOR_INVALIDO, 'Numa rodada de relatórios a demanda não tem dia nem horas.');
        }
        if (!is_string($d['dia']) || !Datas::valida($d['dia']) || $d['dia'] < $r['inicio'] || $d['dia'] > $r['fim']) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha um dia da rodada.');
        }
        if ($d['inicio'] === null && $d['fim'] === null) {
            if ($r['dia_comeca'] === null) {
                throw new Recusado(Recusado::ESTADO, "A rodada \"{$r['nome']}\" ainda não tem as horas de um dia normal. Informe-as nos ajustes da rodada, ou dê a esta linha o seu próprio início e fim.");
            }
            return [null, null];
        }
        foreach ([$d['inicio'], $d['fim']] as $hora) {
            if (!is_string($hora) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $hora) !== 1 || $d['inicio'] === $d['fim']) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'As horas da linha são HH:MM, início e fim, e diferentes. Deixe as duas vazias para usar as do dia normal.');
            }
        }
        $ate = $d['fim'] > $d['inicio'] ? $d['dia'] : (new DateTimeImmutable($d['dia']))->modify('+1 day')->format('Y-m-d');
        return ["{$d['dia']} {$d['inicio']}:00", "$ate {$d['fim']}:00"];
    }

    /** Are there people on this line who know it already? Before publishing, another run places everybody again. */
    private static function prende(array $r, array $linha): bool
    {
        return $r['resultado_publicado_em'] !== null && $linha['ocupadas'] > 0;
    }

    /**
     * People are counted on this line, and were chosen for what it says.
     *
     * @return bool does what they would do, or when, change?
     * @throws Recusado EM_USO when this may not change any more
     */
    private function mudaOcupada(array $r, array $antes, array $valores, array $atividades, User $autor): bool
    {
        $fixo = $antes['dia'] === $valores['dia'] && ($antes['cargo']['cargo_id'] ?? null) === $valores['cargo_id'] && (int) ($antes['cargo']['exato'] ?? false) === $valores['cargo_exato'] && (int) $antes['comite'] === $valores['pede_comite']
            && ($antes['credencial']['tipo_credencial_id'] ?? null) === $valores['tipo_credencial_id'];
        $igual = ($antes['horas_proprias'] ? [$antes['inicio'], $antes['fim']] : [null, null]) === [$valores['inicio'], $valores['fim']] && array_column($antes['atividades'], 'atividade_id') === $atividades;
        $rh = AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_MANAGE);
        if (!$fixo || $valores['quantidade'] < $antes['ocupadas'] || (!$igual && !$rh)) {
            throw new Recusado(Recusado::EM_USO, "Há {$antes['ocupadas']} pessoa(s) contada(s) nesta linha: só dá para mudar a observação e a quantidade, que não pode ser menor"
                . ($rh ? ', e também as horas e as atividades' : '') . '. Para o resto, crie outra linha.');
        }
        return !$igual;
    }

    /** What the new hours and activities do to the people on the line. @return array{nao_cabem: list<array>, impedem: list<array>, confirmar_de_novo: int} see previa() */
    private function efeito(array $r, array $antes, array $valores, array $atividades): array
    {
        $id = $antes['demanda_id'];
        $catalogo = array_column($this->banco->linhas('SELECT a.atividade_id, a.atividade_catalogo_id, k.codigo, COALESCE(a.nome, k.nome) AS nome FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ?', [$r['rodada_id']]), null, 'atividade_id');
        [$inicio, $fim] = $valores['inicio'] !== null ? [$valores['inicio'], $valores['fim']] : LinhasDemanda::diaNormal($r, $antes['dia']);
        $atual = $this->retratos->de($r);
        $novo = $atual->com(['inicio' => $inicio, 'fim' => $fim, 'atividades' => array_map(static fn(int $a) => ['atividade_id' => $a] + $catalogo[$a], $atividades)] + $antes);
        $nomes = array_column($this->retratos->gente($r), 'nome', 'candidatura_id');
        $aqui = array_keys(array_filter($atual->lugares(), static fn(array $linhas) => in_array($id, $linhas, true)));
        $naoCabem = $impedem = [];
        foreach ($aqui as $c) {
            $quem = ['candidatura_id' => $c, 'nome' => $nomes[$c] ?? '?'];
            $avisos = array_values(array_diff($novo->avisos($c, $id), $atual->avisos($c, $id))); // What HR already knew is not asked again.
            if ($novo->impede($c, $id) !== null) {
                $impedem[] = $quem;
            } elseif ($avisos !== []) {
                $naoCabem[] = $quem + ['avisos' => $avisos];
            }
        }
        return ['nao_cabem' => $naoCabem, 'impedem' => $impedem, 'confirmar_de_novo' => $aqui === [] ? 0 : $this->retratos->confirmariamDeNovo($atual, $novo, $aqui)['todas']];
    }

    /**
     * @return int[]|null the activities of the round where the user has voluntario.demand; null: all of them, through the program
     */
    private function suas(array $r, User $usuario): ?array
    {
        if (AcessoRodada::pode($r, $usuario, Permission::VOLUNTARIO_DEMAND)) {
            return null;
        }
        if (!Authorization::canAnywhere($usuario, Permission::VOLUNTARIO_DEMAND)) {
            return [];
        }
        $ids = array_map('intval', $this->banco->coluna('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ?', [$r['rodada_id']]));
        return array_values(array_filter($ids, static fn(int $id) => Authorization::can($usuario, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($id))));
    }

    /** @param int[] $atividadeIds */
    private function exigirTodas(array $r, User $autor, array $atividadeIds): void
    {
        $suas = $this->suas($r, $autor);
        if ($suas === [] || ($suas !== null && array_diff($atividadeIds, $suas) !== [])) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você só pode mudar a demanda das atividades que lidera.');
        }
    }

    private function registrar(array $r, int $demandaId, ?array $antes, User $autor, ?string $motivo = null): void
    {
        $antes = $antes === null ? null : self::resumo($antes);
        $depois = self::resumo($this->linhas->daRodada($r, soEsta: $demandaId)[$demandaId]);
        if ($antes !== $depois) {
            $json = static fn(array $resumo) => json_encode($resumo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->banco->inserir('voluntario_demanda_mudanca', ['demanda_id' => $demandaId, 'antes' => $antes === null ? null : $json($antes), 'depois' => $json($depois), 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora(), 'motivo' => $motivo]);
        }
    }

    private static function resumo(array $l): array
    {
        return [
            'atividades' => array_column($l['atividades'], 'nome'), 'dia' => $l['dia'], 'horas' => $l['horas_proprias'] ? substr($l['inicio'], 11, 5) . '-' . substr($l['fim'], 11, 5) : null, 'quantidade' => $l['quantidade'],
            'comite' => $l['comite'], 'cargo' => $l['cargo']['nome'] ?? null, 'cargo_exato' => $l['cargo']['exato'] ?? false, 'credencial' => $l['credencial']['nome'] ?? null, 'nota' => $l['nota'], 'estado' => $l['estado'],
        ];
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
