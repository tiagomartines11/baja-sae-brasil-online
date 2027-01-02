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
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Selecao\Entrada;
use Baja\Voluntario\Selecao\Motor;
use Baja\Voluntario\Selecao\Regras;

/**
 * HR decides about one candidate at a time, outside a run (BAJAAPP-119):
 * refusing somebody, and calling from the waitlist, which is used until the
 * event ends.
 *
 * Seeing needs voluntario.manage, deciding voluntario.approve.
 */
final class Candidatos
{
    /** The states HR may put somebody in with decidir(). A place is only given by a selection or by chamar(). */
    public const DECISOES = [EstadoCandidatura::RECUSADO, EstadoCandidatura::DESISTIU, EstadoCandidatura::LISTA_DE_ESPERA, EstadoCandidatura::CONFIRMADO, EstadoCandidatura::INSCRITO];
    /** Who can be called: after publishing, all of these read "Lista de espera". */
    private const ESPERAM = [EstadoCandidatura::LISTA_DE_ESPERA, EstadoCandidatura::INSCRITO, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::NAO_SELECIONADO];
    /** The order of the waitlist, as candidatura_id and ordem: the approved selection's. Its value: the round. */
    private const ORDENS = "SELECT k.candidatura_id, k.ordem FROM voluntario_selecao_candidato k JOIN voluntario_selecao s USING (selecao_id) WHERE s.rodada_id = ? AND s.estado = 'aprovada' AND k.resultado = 'lista_de_espera'";

    private LinhasDemanda $linhas;

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Cadastros $cadastros,
        private Candidaturas $candidaturas,
        private Itens $itens,
        private Fila $fila,
        private Entrada $entrada,
        private Regras $regras,
        private MarcasInclusao $marcas,
        private AvisosMudanca $avisos,
    ) {
        $this->linhas = new LinhasDemanda($banco);
    }

    /**
     * Everybody of a round, in whatever state, also who left and who was refused: to find somebody HR has to decide about. By name;
     * with the filter "lista_de_espera", in the order of the waitlist.
     *
     * @param array{estado?: string, texto?: string, incluida?: string} $filtros estado: an EstadoCandidatura; texto: part of a name, nickname or e-mail; incluida: who HR put here without a sign-up, "sim" (all) or "falta_completar"
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, estado (the internal one), falta_publicar (the person cannot read this state yet), ordem (on the waitlist; null: not waiting, or no selection put them there), papel (codigo and nome: what they are at the event, see Papel; or null), cargo (name of the rank),
     *         lugares (demanda_id, dia, inicio, fim, atividades, padrao: it is the default activity of the day), incluida (quem, quando, motivo, falta_completar; null: they signed up. See MarcasInclusao)
     */
    public function daRodada(int $rodadaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        [$onde, $valores] = [['1 = 1'], []];
        $marcas = $this->marcas->daRodada($r);
        foreach ($filtros as $filtro => $valor) {
            if (!is_string($valor) || !in_array($filtro, ['estado', 'texto', 'incluida'], true)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
            }
            if (trim($valor) === '') {
                continue;
            }
            if ($filtro === 'texto') {
                [$onde[], $partes] = Pessoas::comTexto($valor);
                $valores = [...$valores, ...$partes];
            } elseif ($filtro === 'incluida') {
                $ids = array_keys(match ($valor) {
                    'sim' => $marcas, 'falta_completar' => array_filter($marcas, static fn(array $m) => $m['falta_completar']),
                    default => throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.'),
                });
                $onde[] = $ids === [] ? '1 = 0' : 'candidatura_id IN (' . Banco::marcas($ids) . ')';
                $valores = [...$valores, ...$ids];
            } else {
                [$onde[], $valores[]] = ['estado = ?', EstadoCandidatura::tryFrom($valor)->value ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.')];
            }
        }
        $programas = $this->cadastros->programaEAcima((string) $r['programa_id']);
        $esperam = array_column(self::ESPERAM, 'value');
        $com = Pessoas::DONO . ', cargos AS (' . \Baja\Pessoa\FichaPessoa::cargosSql(Banco::marcas($programas)) . '), ordens AS (' . self::ORDENS . '), lista AS (
                SELECT c.candidatura_id, p.pessoa_id, p.nome, p.apelido, p.telefone, c.estado, IF(c.estado IN (' . Banco::marcas($esperam) . '), o.ordem, NULL) AS ordem, k.nome AS cargo, k.codigo AS cargo_codigo
                FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
                LEFT JOIN cargos k ON k.raiz = d.raiz AND k.lugar = 1 LEFT JOIN ordens o ON o.candidatura_id = c.candidatura_id WHERE c.rodada_id = ?
            )';
        $valores = [...$programas, $r['inicio'], $r['inicio'], $rodadaId, ...$esperam, $rodadaId, ...$valores];
        $onde = implode(' AND ', $onde);
        $pagina = max(1, $pagina);
        $total = (int) $this->banco->valor("$com SELECT COUNT(*) FROM lista WHERE $onde", $valores);
        $primeiro = ($filtros['estado'] ?? '') === EstadoCandidatura::LISTA_DE_ESPERA->value ? 'ordem IS NULL, ordem, ' : '';
        $pessoas = $this->banco->linhas("$com SELECT * FROM lista WHERE $onde ORDER BY {$primeiro}nome, candidatura_id LIMIT " . Pagina::POR_PAGINA . ' OFFSET ' . ($pagina - 1) * Pagina::POR_PAGINA, $valores);
        $linhas = $this->linhas->daRodada($r);
        $onde = [];
        foreach ($pessoas === [] ? [] : $this->banco->linhas(
            'SELECT candidatura_id, demanda_id FROM voluntario_alocacao WHERE encerrada_em IS NULL AND candidatura_id IN (' . Banco::marcas($pessoas) . ')', array_column($pessoas, 'candidatura_id')
        ) as $a) {
            $onde[$a['candidatura_id']][$a['demanda_id']] = true;
        }
        $comites = Papel::comites($this->banco, $rodadaId);
        $hoje = $this->relogio->now()->format('Y-m-d');
        return new Pagina(array_map(static fn(array $p) => [
            'falta_publicar' => Publicacao::falta($r, EstadoCandidatura::from($p['estado']), $hoje),
            'candidatura_id' => (int) $p['candidatura_id'], 'pessoa_id' => (int) $p['pessoa_id'], 'ordem' => $p['ordem'] === null ? null : (int) $p['ordem'],
            'papel' => Papel::de(isset($comites[$p['pessoa_id']]), $p['cargo'] === null ? null : ['codigo' => $p['cargo_codigo'], 'nome' => $p['cargo']]),
            'lugares' => self::lugares(array_intersect_key($linhas, $onde[$p['candidatura_id']] ?? [])), 'incluida' => $marcas[$p['candidatura_id']] ?? null,
        ] + array_diff_key($p, ['cargo_codigo' => 0]), $pessoas), $total, $pagina);
    }

    /**
     * The open places: demand lines with fewer people than they need, and that are not over yet.
     *
     * @return list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, atividades: string[], quantidade: int, faltam: int, cabem: int}> cabem: people on the waitlist who fit
     */
    public function vagas(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $esperam = $this->esperam($r);
        $vagas = [];
        foreach ($this->abertas($r) as $l) {
            $vagas[] = [
                'demanda_id' => $l['demanda_id'], 'dia' => $l['dia'], 'inicio' => $l['inicio'], 'fim' => $l['fim'], 'atividades' => array_column($l['atividades'], 'nome'), 'quantidade' => $l['quantidade'],
                'faltam' => $l['quantidade'] - $l['ocupadas'], 'cabem' => count(array_filter($esperam, static fn(array $p) => Motor::podeFazer($l, $p))),
            ];
        }
        return $vagas;
    }

    /**
     * Who on the waitlist fits this place: they can work then, and are what it asks for (Comitê, a rank, a credential). In the order of the selection.
     *
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, ordem (null: signed up after the selection), papel (codigo and nome: what they are at the event, see Papel; or null), cargo (name of the rank), experiencia (events in these activities),
     *         preferencia (their place for it, or null), outros_lugares (other open lines they fit: demanda_id, dia, atividades), avisos (in words: registration not approved, answer about teams not evaluated, teams they stay away from, and what confirmar is about),
     *         confirmar (true: they do not meet a rule of eligibility, a fact is missing to know, or their CPF is on another record. chamar() then asks for a confirmation)
     */
    public function quemCabe(int $demandaId, User $leitor, int $pagina = 1): Pagina
    {
        $r = AcessoRodada::exigir($this->banco, (int) $this->banco->valor('SELECT rodada_id FROM voluntario_demanda WHERE demanda_id = ?', [$demandaId]), $leitor, Permission::VOLUNTARIO_READ);
        $abertas = $this->abertas($r);
        $linha = $abertas[$demandaId] ?? throw new Recusado(Recusado::ESTADO, 'Este lugar não está aberto: já foi preenchido, foi fechado ou já passou.');
        $cabem = array_filter($this->esperam($r), static fn(array $p) => Motor::podeFazer($linha, $p));
        $pagina = max(1, $pagina);
        $itens = [];
        $daPagina = array_slice($cabem, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA, true);
        $pessoas = $daPagina === [] ? [] : array_column($this->banco->linhas(
            Pessoas::DONO . ' SELECT c.candidatura_id, d.raiz AS pessoa_id, p.nome, p.apelido, p.telefone FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
             WHERE c.candidatura_id IN (' . Banco::marcas($daPagina) . ')',
            array_keys($daPagina)
        ), null, 'candidatura_id');
        $programas = $this->cadastros->programaEAcima((string) $r['programa_id']);
        $cargos = array_column($this->banco->linhas('SELECT codigo, nome FROM cargo WHERE programa_id IN (' . Banco::marcas($programas) . ')', $programas), 'nome', 'codigo');
        $comites = Papel::comites($this->banco, (int) $r['rodada_id']);
        foreach ($daPagina as $id => $p) {
            $cargo = $cargos[$p['fatos']['cargo']] ?? null;
            $outros = array_filter($abertas, static fn(array $l) => $l['demanda_id'] !== $demandaId && $l['dia'] !== $linha['dia'] && Motor::podeFazer($l, $p));
            $preferencia = Motor::preferencia($linha, $p);
            $itens[] = ['candidatura_id' => $id, 'pessoa_id' => (int) $pessoas[$id]['pessoa_id'], 'nome' => $pessoas[$id]['nome'], 'apelido' => $pessoas[$id]['apelido'], 'telefone' => $pessoas[$id]['telefone'],
                'ordem' => $p['ordem'], 'papel' => Papel::de(isset($comites[$pessoas[$id]['pessoa_id']]), $cargo === null ? null : ['codigo' => $p['fatos']['cargo'], 'nome' => $cargo]), 'cargo' => $cargo, 'experiencia' => Motor::experiencia($linha, $p), 'preferencia' => $preferencia === PHP_INT_MAX ? null : $preferencia,
                'outros_lugares' => array_map(static fn(array $l) => ['demanda_id' => $l['demanda_id'], 'dia' => $l['dia'], 'atividades' => array_column($l['atividades'], 'nome')], array_values($outros)),
                'confirmar' => $p['confirmar'] !== [],
                'avisos' => [...array_keys(array_filter([
                    'O cadastro de voluntário ainda não foi aprovado: aprove antes de chamar.' => $p['cadastro'] !== EstadoCadastro::APROVADO->value,
                    'Falta avaliar o que a pessoa respondeu sobre vínculo com equipes: avalie antes de chamar.' => ($p['relacao']['resultado'] ?? null) === RelacoesEquipe::AGUARDA,
                    'O RH decidiu que a pessoa fica fora destas equipes: ' . implode(', ', $p['relacao']['equipes'] ?? []) . '.' => ($p['relacao']['equipes'] ?? []) !== [],
                ])), ...array_column($p['confirmar'], 'aviso')],
            ];
        }
        return new Pagina($itens, count($cabem), $pagina);
    }

    /**
     * Calls somebody from the waitlist, after the result was published. They read "Selecionado" and get the e-mail at once, and the round is not published again.
     *
     * Whoever signed up after the selection was never checked against the rules of eligibility, and for anybody a fact or a rule may have changed since. So the rules are looked at now.
     *
     * @param int[] $demandaIds the lines they are counted on, one a day at most; empty: a place with no line yet
     * @param bool $mesmoAssim HR saw what the refusal CONFIRMAR says, and calls them all the same. $motivo is why; the record also says what was confirmed
     * @throws Recusado ESTADO: not published yet, not on the waitlist, registration not approved, answer about teams not evaluated or not eligible because of it, or the round is full. EM_USO: that place was taken meanwhile. VALOR_INVALIDO: they do not fit it, or no reason.
     *         CONFIRMAR: everything else is fine, but they do not meet a rule, a fact is missing to know, or their CPF is on another record
     */
    public function chamar(int $candidaturaId, array $demandaIds, string $motivo, User $autor, bool $mesmoAssim = false): void
    {
        $c = $this->candidatura($candidaturaId);
        $this->banco->transacao(function () use ($c, $candidaturaId, $demandaIds, $motivo, $autor, $mesmoAssim): void {
            $r = AcessoRodada::exigir($this->banco, $c['rodada_id'], $autor, Permission::VOLUNTARIO_APPROVE, travar: true) + $c;
            if ($r['resultado_publicado_em'] === null) {
                throw new Recusado(Recusado::ESTADO, 'O resultado desta rodada ainda não foi publicado. Antes disso, mude a proposta da seleção.');
            }
            $p = $this->esperam($r)[$candidaturaId] ?? throw new Recusado(Recusado::ESTADO, 'Esta pessoa não está na lista de espera.');
            $impede = Motor::impede($p);
            if ($impede !== null) {
                throw new Recusado(Recusado::ESTADO, $impede);
            }
            $comLugar = array_column(EstadoCandidatura::COM_LUGAR, 'value');
            $quantas = (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($comLugar) . ')', [$r['rodada_id'], ...$comLugar]);
            if ($r['limite_pessoas'] !== null && $quantas >= (int) $r['limite_pessoas']) {
                throw new Recusado(Recusado::ESTADO, "A rodada já tem $quantas pessoas, que é o limite. Mude o limite nos ajustes, se for o caso.");
            }
            $abertas = $this->abertas($r);
            $quando = $this->agora();
            $dias = [];
            foreach (array_unique($demandaIds) as $id) {
                $l = $abertas[$id] ?? throw new Recusado(Recusado::EM_USO, 'Este lugar já foi preenchido, foi fechado ou já passou. Veja de novo os lugares abertos.');
                if (!Motor::podeFazer($l, $p) || isset($dias[(string) $l['dia']])) {
                    throw new Recusado(Recusado::VALOR_INVALIDO, 'Esta pessoa não cabe nestes lugares: confira os dias e horários, o que o lugar pede (Comitê, cargo ou credencial), as atividades de que ela fica fora pelo vínculo com uma equipe, e um lugar só por dia.');
                }
                $dias[(string) $l['dia']] = $id;
            }
            $this->levar($candidaturaId, EstadoCandidatura::SELECIONADO, $this->confirmado($p['confirmar'], $motivo, $mesmoAssim), $autor);
            foreach ($dias as $demandaId) {
                $this->banco->inserir('voluntario_alocacao', ['candidatura_id' => $candidaturaId, 'demanda_id' => $demandaId, 'origem' => 'chamada', 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora()]);
            }
            $onde = array_merge(...array_map(static fn(int $id) => array_column($abertas[$id]['atividades'], 'atividade_id'), array_values($dias)));
            $this->avisos->avisar((int) $r['rodada_id'], $autor->getUserId(), deLider: false, atividades: $onde, quando: $quando);
            $this->itens->darPrazo((int) $r['rodada_id'], $candidaturaId, $autor->getUserId());
            $mudanca = $this->banco->valor('SELECT MAX(mudanca_id) FROM voluntario_candidatura_mudanca WHERE candidatura_id = ?', [$candidaturaId]);
            $this->fila->colocarVarios(Modelos::RESULTADO_SELECIONADO, (string) $r['programa_id'], (int) $r['campanha_id'], ["chamada:$mudanca" => ['pessoa_id' => (int) $r['pessoa_id'], 'candidatura_id' => $candidaturaId]], Fila::URGENTE);
        });
    }

    /**
     * Any other decision, one person at a time. RECUSADO: HR does not want them at the event; the reason is never shown to them. DESISTIU: they told HR that they
     * are not coming. CONFIRMADO: they told HR that they are. LISTA_DE_ESPERA: takes the place back. INSCRITO: undoes a refusal or a withdrawal.
     *
     * @throws Recusado ESTADO when that is not possible from the state they are in
     */
    public function decidir(int $candidaturaId, EstadoCandidatura $para, string $motivo, User $autor): void
    {
        if (!in_array($para, self::DECISOES, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Um lugar só é dado pela seleção, ou chamando da lista de espera.');
        }
        $rodadaId = $this->candidatura($candidaturaId)['rodada_id'];
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $para, $motivo, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            if ($para === EstadoCandidatura::LISTA_DE_ESPERA) {
                $this->levar($candidaturaId, $para, $motivo, $autor);
            } else {
                $this->candidaturas->mudar($candidaturaId, $para, 'rh', $motivo, $autor->getUserId());
            }
        });
    }

    /** motivo is HR's own: whoever only has voluntario.read must not get it. @return list<array{de: ?string, para: string, origem: string, motivo: ?string, quem: ?string, quando: string}> everything that happened to a candidate, oldest first */
    public function mudancas(int $candidaturaId, User $leitor): array
    {
        $this->rodadaDa($candidaturaId, $leitor, Permission::VOLUNTARIO_READ);
        return $this->banco->linhas(
            'SELECT m.de, m.para, m.origem, m.motivo, u.username AS quem, m.criado_em AS quando FROM voluntario_candidatura_mudanca m LEFT JOIN user u ON u.user_id = m.autor_id WHERE m.candidatura_id = ? ORDER BY m.mudanca_id',
            [$candidaturaId]
        );
    }

    /**
     * Who is counted on an activity and on those below it. For HR, and for who leads it (voluntario.demand there). Empty until the result is published.
     *
     * @return Pagina each item: candidatura_id, nome, apelido, telefone (null while the person has not confirmed their place, unless the reader has voluntario.read), estado, papel (codigo and nome, or null), cargo (name of the rank), lugares (demanda_id, dia, inicio, fim, atividades), only the ones in these activities, and
     *         longe_de (names of the teams HR keeps them away from: they must not evaluate them. Not why)
     */
    public function daAtividade(int $atividadeId, User $leitor, int $pagina = 1): Pagina
    {
        $r = AcessoRodada::ler($this->banco, (int) $this->banco->valor('SELECT rodada_id FROM voluntario_atividade WHERE atividade_id = ?', [$atividadeId]));
        if ($r === null || !(AcessoRodada::pode($r, $leitor, Permission::VOLUNTARIO_DEMAND) || Authorization::can($leitor, Permission::VOLUNTARIO_DEMAND, ScopeNode::atividade($atividadeId)))) {
            throw AcessoRodada::recusar();
        }
        $pagina = max(1, $pagina);
        if ($r['resultado_publicado_em'] === null) {
            return new Pagina([], 0, $pagina);
        }
        $arvore = new ArvoreAtividades(array_column($this->banco->linhas('SELECT atividade_id, parent_id FROM voluntario_atividade WHERE rodada_id = ?', [$r['rodada_id']]), 'parent_id', 'atividade_id'));
        $aqui = [$atividadeId, ...$arvore->abaixoDe($atividadeId)];
        $linhas = array_filter($this->linhas->daRodada($r), static fn(array $l) => array_intersect(array_column($l['atividades'], 'atividade_id'), $aqui) !== []);
        if ($linhas === []) {
            return new Pagina([], 0, $pagina);
        }
        $em = Banco::marcas($linhas);
        $programas = $this->cadastros->programaEAcima((string) $r['programa_id']);
        $total = (int) $this->banco->valor("SELECT COUNT(DISTINCT candidatura_id) FROM voluntario_alocacao WHERE encerrada_em IS NULL AND demanda_id IN ($em)", array_keys($linhas));
        $pessoas = $this->banco->linhas(
            Pessoas::DONO . ', cargos AS (' . \Baja\Pessoa\FichaPessoa::cargosSql(Banco::marcas($programas)) . ") SELECT c.candidatura_id, p.pessoa_id, p.nome, p.apelido, p.telefone, c.estado, k.nome AS cargo, k.codigo AS cargo_codigo, JSON_ARRAYAGG(a.demanda_id) AS lugares
             FROM voluntario_alocacao a JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
             LEFT JOIN cargos k ON k.raiz = d.raiz AND k.lugar = 1 WHERE a.encerrada_em IS NULL AND a.demanda_id IN ($em)
             GROUP BY c.candidatura_id, p.pessoa_id, p.nome, p.apelido, p.telefone, c.estado, k.nome, k.codigo ORDER BY p.nome, c.candidatura_id LIMIT " . Pagina::POR_PAGINA . ' OFFSET ' . ($pagina - 1) * Pagina::POR_PAGINA,
            [...$programas, $r['inicio'], $r['inicio'], ...array_keys($linhas)]
        );
        $sabemos = $this->entrada->relacoesDe($r);
        $comites = Papel::comites($this->banco, (int) $r['rodada_id']);
        $rh = AcessoRodada::pode($r, $leitor, Permission::VOLUNTARIO_READ);
        return new Pagina(array_map(static function (array $p) use ($linhas, $comites, $sabemos, $rh): array {
            if (!$rh && !EstadoCandidatura::from($p['estado'])->confirmou()) {
                $p['telefone'] = null;
            }
            $lugares = array_intersect_key($linhas, array_flip(json_decode($p['lugares'], true))); // In the order of the lines: day and hour.
            return ['candidatura_id' => (int) $p['candidatura_id'], 'papel' => Papel::de(isset($comites[$p['pessoa_id']]), $p['cargo'] === null ? null : ['codigo' => $p['cargo_codigo'], 'nome' => $p['cargo']]), 'lugares' => self::lugares($lugares), 'longe_de' => $sabemos[$p['pessoa_id']]['equipes'] ?? []] + array_diff_key($p, ['pessoa_id' => 0, 'cargo_codigo' => 0]);
        }, $pessoas), $total, $pagina);
    }

    /** @return list<array{demanda_id: int, dia: ?string, inicio: ?string, fim: ?string, atividades: string[]}> these lines, as a list shows them */
    private static function lugares(array $linhas): array
    {
        return array_map(static fn(array $l) => ['demanda_id' => $l['demanda_id'], 'dia' => $l['dia'], 'inicio' => $l['inicio'], 'fim' => $l['fim'], 'atividades' => array_column($l['atividades'], 'nome'), 'padrao' => $l['tipo'] === LinhasDemanda::PADRAO], array_values($linhas));
    }

    /** @param list<array{resumo: string, aviso: string}> $confirmar @return string the reason, with what was confirmed when there was something */
    private function confirmado(array $confirmar, string $motivo, bool $mesmoAssim): string
    {
        if ($confirmar === []) {
            return $motivo;
        }
        $quais = implode('; ', array_column($confirmar, 'resumo'));
        if (!$mesmoAssim) {
            throw new Recusado(Recusado::CONFIRMAR, "Falta a sua confirmação sobre esta pessoa: $quais. Para chamar mesmo assim, confirme e diga o motivo.");
        }
        $motivo = trim($motivo);
        // With no reason, or one that is too long, mudar() refuses. What HR wrote is never cut to make room.
        return $motivo === '' ? '' : $motivo . mb_substr(" [Confirmado: $quais]", 0, max(0, 500 - mb_strlen($motivo)));
    }

    /** @return array<int, array> the lines with a place nobody has, and that are not over */
    private function abertas(array $r): array
    {
        $agora = $this->agora();
        return array_filter($this->linhas->daRodada($r, soAbertas: true, tipos: [LinhasDemanda::PEDIDA]), static fn(array $l) => $l['ocupadas'] < $l['quantidade'] && ($l['fim'] === null || $l['fim'] > $agora));
    }

    /** @return array<int, array> everybody waiting, by candidatura_id, in the order of the selection; what Entrada says of each, "ordem", and "confirmar" (see Motor::aConfirmar) */
    private function esperam(array $r): array
    {
        $ordens = array_column($this->banco->linhas(self::ORDENS, [$r['rodada_id']]), 'ordem', 'candidatura_id');
        $esperam = array_column(self::ESPERAM, 'value');
        $ids = array_flip($this->banco->coluna('SELECT candidatura_id FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($esperam) . ')', [$r['rodada_id'], ...$esperam]));
        $configuracao = $this->entrada->configuracao($r, $this->regras->vigente($r));
        $pessoas = array_intersect_key($this->entrada->pessoas($r, $configuracao), $ids);
        $confirmar = Motor::aConfirmar($configuracao, $pessoas);
        foreach ($pessoas as $id => $p) {
            $pessoas[$id] = $p + ['ordem' => isset($ordens[$id]) ? (int) $ordens[$id] : null, 'confirmar' => $confirmar[$id]];
        }
        uksort($pessoas, static fn(int $a, int $b) => [$pessoas[$a]['ordem'] ?? PHP_INT_MAX, $a] <=> [$pessoas[$b]['ordem'] ?? PHP_INT_MAX, $b]);
        return $pessoas;
    }

    /** One step at a time to a state that is further away, each one written down with the same reason. */
    private function levar(int $candidaturaId, EstadoCandidatura $para, string $motivo, User $autor): void
    {
        $de = EstadoCandidatura::from((string) $this->banco->valor('SELECT estado FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]));
        $caminho = Candidaturas::caminho($de, $para) ?? throw new Recusado(Recusado::ESTADO, "Não dá para passar de \"{$de->value}\" para \"{$para->value}\" nesta rodada.");
        foreach ($caminho as $estado) {
            $this->candidaturas->mudar($candidaturaId, $estado, 'rh', $motivo, $autor->getUserId());
        }
    }

    /** @return array<string, mixed> the round of this candidate, and pessoa_id */
    private function rodadaDa(int $candidaturaId, User $usuario, Permission $permissao): array
    {
        $c = $this->candidatura($candidaturaId);
        return AcessoRodada::exigir($this->banco, $c['rodada_id'], $usuario, $permissao) + $c;
    }

    /** @return array{rodada_id: int, pessoa_id: ?int} which never change; no round when there is no such candidate */
    private function candidatura(int $candidaturaId): array
    {
        return array_map(intval(...), $this->banco->linha('SELECT c.rodada_id, i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidaturaId]) ?? []) + ['rodada_id' => 0, 'pessoa_id' => null];
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
