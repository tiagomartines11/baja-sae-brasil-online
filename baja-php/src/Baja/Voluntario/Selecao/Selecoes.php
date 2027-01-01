<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Candidaturas;
use Baja\Voluntario\Datas;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Ordem;
use Baja\Voluntario\Pagina;
use Baja\Voluntario\Papel;
use Baja\Voluntario\Publicacao;
use Baja\Voluntario\RelacoesEquipe;
use Baja\Voluntario\Rodadas;

/**
 * The runs of the selection of a round (BAJAAPP-119).
 *
 *     rodar()   copies everything the decision needs, decides (Motor), and
 *               stores a PROPOSAL. Nobody's state changes and nothing is sent.
 *     mudar()   a person of HR disagrees about somebody, with a reason. The
 *               proposal is worked out again from the SAME copies and the same
 *               draw, so the limits still hold: a place given to one person
 *               may be another's no more, and the answer says whose.
 *     aprovar() when enough people approved, the candidates get their states
 *               and their lines. They still read "Inscrito" until HR
 *               publishes the round (Publicacao).
 *
 * AN APPROVAL COUNTS for one exact result of one exact input. Changing the
 * proposal, the demand, the rules, the limit or the hours of the round undoes
 * it, also after it took effect: until a new run is approved, the round
 * cannot be published.
 *
 * Seeing and running need voluntario.manage. Changing and approving need
 * voluntario.approve.
 */
final class Selecoes
{
    /** One of the things falta() may say. */
    public const FALTA_EVENTO = 'Vincule a rodada ao evento.';
    /** What a person may decide about somebody in a proposal. */
    public const DECISOES = ['selecionar', 'concorrer', 'espera', 'nao_elegivel'];
    /** How many people of the waitlist ler() names for an empty place. */
    private const CABEM = 20;
    private const POR_RESULTADO = "FIELD(resultado, 'selecionado', 'lista_de_espera', 'decidir', 'nao_elegivel')";
    private const RESULTADOS = ['selecionado' => EstadoCandidatura::SELECIONADO, 'lista_de_espera' => EstadoCandidatura::LISTA_DE_ESPERA, 'nao_elegivel' => EstadoCandidatura::NAO_ELEGIVEL];

    public function __construct(private Banco $banco, private Clock $relogio, private Entrada $entrada, private Regras $regras, private Rodadas $rodadas, private Candidaturas $candidaturas)
    {
    }

    /** @return list<array{selecao_id: int, estado: string, criado_em: string, por: ?string, aprovada_em: ?string}> the newest first */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        return array_map(static fn(array $s) => ['selecao_id' => (int) $s['selecao_id']] + $s, $this->banco->linhas(
            'SELECT s.selecao_id, s.estado, s.criado_em, u.username AS por, s.aprovada_em FROM voluntario_selecao s LEFT JOIN user u ON u.user_id = s.autor_id WHERE s.rodada_id = ? ORDER BY s.selecao_id DESC',
            [$rodadaId]
        ));
    }

    /**
     * What is still missing before a run, in words. Empty: it can run.
     * With FALTA_EVENTO in it, HR has to link the round to its event.
     *
     * @return string[]
     */
    public function falta(int $rodadaId, User $leitor): array
    {
        return $this->faltaNa(AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ));
    }

    /**
     * @param string|null $semente of the draw; null for a new one
     * @return int selecao_id. What people changed in the last proposal of the round comes along, except "not eligible" by a rule that is no longer there
     * @throws Recusado ESTADO: something is missing (falta), or the result is already published. With the codigo SEM_EVENTO when the event is among what is missing
     */
    public function rodar(int $rodadaId, User $autor, ?string $semente = null): int
    {
        if ($semente !== null && preg_match('/^[\x21-\x7e]{1,32}$/D', $semente) !== 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'A semente do sorteio tem até 32 letras, números ou sinais, sem espaços.');
        }
        return $this->banco->transacao(function () use ($rodadaId, $autor, $semente): int {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $falta = $this->faltaNa($r);
            if ($falta !== []) {
                throw new Recusado(Recusado::ESTADO, implode(' ', $falta), in_array(self::FALTA_EVENTO, $falta, true) ? Recusado::SEM_EVENTO : null);
            }
            $versao = $this->regras->maisNova($rodadaId);
            $configuracao = $this->entrada->configuracao($r, $versao['definicao']);
            $pessoas = $this->entrada->pessoas($r, $configuracao);
            if ($pessoas === []) {
                throw new Recusado(Recusado::ESTADO, 'Ninguém se inscreveu nesta rodada ainda.');
            }
            $anterior = $this->banco->linha('SELECT selecao_id, configuracao FROM voluntario_selecao WHERE rodada_id = ? ORDER BY selecao_id DESC LIMIT 1', [$rodadaId]);
            $this->banco->executar("UPDATE voluntario_selecao SET estado = 'substituida' WHERE rodada_id = ? AND estado = 'proposta'", [$rodadaId]);
            $id = $this->banco->inserir('voluntario_selecao', [
                'rodada_id' => $rodadaId, 'estado' => 'proposta', 'algoritmo' => Motor::VERSAO, 'semente' => $semente ?? bin2hex(random_bytes(16)), 'regra_versao_id' => $versao['versao_id'],
                'configuracao' => json_encode($configuracao, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'configuracao_sha256' => Entrada::impressao($configuracao),
                'entrada_sha256' => Entrada::sha([$configuracao, $pessoas]), 'resultado_sha256' => str_repeat('0', 64), 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora(),
            ]);
            if ($anterior !== null) {
                $this->trazerAlteracoes((int) $anterior['selecao_id'], json_decode($anterior['configuracao'], true)['regras'], $id, $configuracao, $pessoas);
            }
            $this->calcular($this->selecao($id), $pessoas);
            return $id;
        });
    }

    /**
     * The head of a run: everything but the people.
     *
     * @return array{selecao_id: int, rodada_id: int, estado: string, impressao: string, criado_em: string, por: ?string, semente: string, regra_versao: int, regra_publicada: bool,
     *         contagem: array{selecionado: int, lista_de_espera: int, nao_elegivel: int, decidir: int}, limite: int, reservadas: array{lugares: int, ocupadas: int},
     *         faltas: list<array{demanda_id: int, dia: ?string, atividades: string[], quantidade: int, faltam: int, cabem: list<array{candidatura_id: int, nome: string, ordem: int}>, cabem_total: int}>,
     *         padrao: list<array{demanda_id: int, dia: string, atividade: string, maximo: ?int, pessoas: int}>,
     *         aprovacoes: list<array{quem: ?string, quando: string, vale: bool}>, aprovacoes_necessarias: int, aprovada_em: ?string,
     *         desatualizada: string[]}
     *         impressao: which result this is, for aprovar(). faltas: lines with places nobody fills. Their cabem: the first people of the waitlist who fit there, and cabem_total how many there are. The limit
     *         left them out, or the least days a person must cover: HR may select one of them (mudar) or raise the limit. Without who HR itself sent to the waitlist. padrao: the default activity of each day. desatualizada: what changed since the run, in words; not empty: it cannot be approved, run again
     */
    public function ler(int $selecaoId, User $leitor): array
    {
        $s = $this->selecao($selecaoId);
        $r = AcessoRodada::exigir($this->banco, (int) $s['rodada_id'], $leitor, Permission::VOLUNTARIO_READ);
        $versao = $this->banco->linha('SELECT numero, publicada_em FROM voluntario_regra_versao WHERE versao_id = ?', [$s['regra_versao_id']]);
        $contagem = ['selecionado' => 0, 'lista_de_espera' => 0, 'nao_elegivel' => 0, 'decidir' => 0];
        $ocupadas = [];
        $reservadas = 0;
        foreach ($this->banco->linhas('SELECT resultado, reservado, lugares FROM voluntario_selecao_candidato WHERE selecao_id = ?', [$selecaoId]) as $c) {
            $contagem[$c['resultado']]++;
            $reservadas += (int) $c['reservado'];
            foreach (json_decode((string) $c['lugares'], true) ?? [] as $l) {
                $ocupadas[$l] = ($ocupadas[$l] ?? 0) + 1;
            }
        }
        $faltas = $padrao = [];
        $esperam = null;
        foreach ($s['configuracao']['demanda'] as $l) {
            if ($l['padrao'] ?? false) {
                $padrao[] = ['demanda_id' => $l['demanda_id'], 'dia' => $l['dia'], 'atividade' => $l['atividades'][0]['nome'], 'maximo' => $l['quantidade'], 'pessoas' => $ocupadas[$l['demanda_id']] ?? 0];
                continue;
            }
            $faltam = $l['quantidade'] - ($ocupadas[$l['demanda_id']] ?? 0);
            if ($faltam > 0) {
                $cabem = array_filter($esperam ??= $this->esperam($selecaoId), static fn(array $p) => Motor::podeFazer($l, $p['dados']));
                $faltas[] = [
                    'demanda_id' => $l['demanda_id'], 'dia' => $l['dia'], 'atividades' => array_column($l['atividades'], 'nome'), 'quantidade' => $l['quantidade'], 'faltam' => $faltam,
                    'cabem' => array_map(static fn(array $p) => array_diff_key($p, ['dados' => 0]), array_slice($cabem, 0, self::CABEM)), 'cabem_total' => count($cabem),
                ];
            }
        }
        $mudou = $this->mudou($s, $r);
        return [
            'selecao_id' => $selecaoId, 'rodada_id' => (int) $s['rodada_id'], 'estado' => $s['estado'], 'impressao' => $s['resultado_sha256'], 'criado_em' => $s['criado_em'], 'por' => $s['por'], 'semente' => $s['semente'],
            'regra_versao' => (int) $versao['numero'], 'regra_publicada' => $versao['publicada_em'] !== null, 'contagem' => $contagem, 'limite' => $s['configuracao']['rodada']['limite'],
            'reservadas' => ['lugares' => Motor::reserva($s['configuracao']), 'ocupadas' => $reservadas], 'faltas' => $faltas, 'padrao' => $padrao,
            'aprovacoes' => array_map(static fn(array $a) => ['quem' => $a['quem'], 'quando' => $a['quando'], 'vale' => $a['resultado_sha256'] === $s['resultado_sha256'] && $mudou === [] && $s['estado'] !== 'substituida'], $this->banco->linhas(
                'SELECT u.username AS quem, a.criado_em AS quando, a.resultado_sha256 FROM voluntario_selecao_aprovacao a LEFT JOIN user u ON u.user_id = a.autor_id WHERE a.selecao_id = ? ORDER BY a.aprovacao_id',
                [$selecaoId]
            )),
            'aprovacoes_necessarias' => (int) $r['aprovacoes_necessarias'], 'aprovada_em' => $s['aprovada_em'], 'desatualizada' => $mudou,
        ];
    }

    /**
     * The people of a run: the selected, then the waitlist in order, then the others. Or as they chose.
     *
     * @param array{resultado?: string, texto?: string, faixa?: string, dia?: string, atividade?: string, alterado?: string, reservado?: string} $filtros
     *        resultado: selecionado, lista_de_espera, nao_elegivel or decidir; texto: part of a name, nickname or e-mail; faixa: number of the priority, or "sem";
     *        dia: AAAA-MM-DD, counted on a line of that day; atividade: atividade_id, counted there or below; alterado, reservado: "sim"
     * @param string $ordem nome; resultado, and inside it the waitlist's order; or lugar: the day and the activity they got, and who got none by the reason, at the end both ways. "-" before it: the other way round
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, resultado, ordem, faixa (numero and nome, or null), reservado, motivo (HR's own: it may quote a decision, a head judge's request or the CPF), explicacao (what the person will read, or null), bloqueios (what is in the way of a place, as codes: see Motor::bloqueios), papel (codigo and nome: what they are at the event, see Papel; or null), cargo (name of the rank),
     *         equipes_vedadas (names: HR keeps them away from these teams, and no line says which team it is about), lugares (demanda_id, dia, atividades, padrao: it is the default activity of the day), alteracao (alteracao_id, decisao, motivo, quem, quando, or null)
     */
    public function candidatos(int $selecaoId, array $filtros, User $leitor, int $pagina = 1, string $ordem = ''): Pagina
    {
        $s = $this->selecao($selecaoId);
        AcessoRodada::exigir($this->banco, (int) $s['rodada_id'], $leitor, Permission::VOLUNTARIO_READ);
        [$onde, $valores] = [['1 = 1'], []];
        foreach ($filtros as $filtro => $valor) {
            $invalido = new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
            if (!is_string($valor)) {
                throw $invalido;
            }
            if (trim($valor) === '') {
                continue;
            }
            switch ($filtro) {
                case 'resultado':
                    [$onde[], $valores[]] = ['resultado = ?', isset(self::RESULTADOS[$valor]) || $valor === 'decidir' ? $valor : throw $invalido];
                    break;
                case 'texto':
                    [$onde[], $partes] = Pessoas::comTexto($valor);
                    $valores = [...$valores, ...$partes];
                    break;
                case 'faixa':
                    $onde[] = $valor === 'sem' ? 'faixa IS NULL' : 'faixa = ?';
                    $valores = [...$valores, ...($valor === 'sem' ? [] : [ctype_digit($valor) ? (int) $valor : throw $invalido])];
                    break;
                case 'alterado':
                case 'reservado':
                    $onde[] = $valor === 'sim' ? ($filtro === 'alterado' ? 'alteracao_id IS NOT NULL' : 'reservado = 1') : throw $invalido;
                    break;
                case 'dia':
                case 'atividade':
                    if ($filtro === 'dia' ? !Datas::valida($valor) : !ctype_digit($valor)) {
                        throw $invalido;
                    }
                    $abaixo = $filtro === 'dia' ? [] : [(int) $valor, ...$this->rodadas->arvore((int) $s['rodada_id'])->abaixoDe((int) $valor)];
                    $linhas = array_filter($s['configuracao']['demanda'], static fn(array $l) => $filtro === 'dia' ? $l['dia'] === $valor : array_intersect(array_column($l['atividades'], 'atividade_id'), $abaixo) !== []);
                    [$onde[], $valores[]] = ['JSON_OVERLAPS(COALESCE(lugares, \'[]\'), ?)', json_encode(array_column($linhas, 'demanda_id'), JSON_THROW_ON_ERROR)];
                    break;
                default:
                    throw $invalido;
            }
        }
        $com = Pessoas::DONO . ", lista AS (
                SELECT c.candidatura_id, d.raiz AS pessoa_id, p.nome, p.apelido, c.resultado, c.ordem, c.faixa, c.reservado, c.motivo, c.explicacao, c.lugares, c.dados, a.alteracao_id, a.decisao, a.motivo AS porque, u.username AS quem, a.criado_em AS quando
                FROM voluntario_selecao_candidato c JOIN voluntario_candidatura k USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
                LEFT JOIN voluntario_selecao_alteracao a ON a.selecao_id = c.selecao_id AND a.candidatura_id = c.candidatura_id AND a.desfeita_em IS NULL LEFT JOIN user u ON u.user_id = a.autor_id
                WHERE c.selecao_id = ?
            )";
        $onde = implode(' AND ', $onde);
        $pagina = max(1, $pagina);
        $semLugar = 'COALESCE(JSON_LENGTH(lugares), 0) = 0';
        $porOrdem = Ordem::sql([
            'nome' => 'nome {sentido}', 'resultado' => self::POR_RESULTADO . ' {sentido}, ordem {sentido}',
            'lugar' => "$semLugar, FIELD(CAST(JSON_EXTRACT(lugares, '$[0]') AS UNSIGNED), " . self::linhasEmOrdem($s['configuracao']['demanda']) . ") {sentido}, IF($semLugar, motivo, '') {sentido}",
        ], $ordem, self::POR_RESULTADO . ', ordem');
        $total = (int) $this->banco->valor("$com SELECT COUNT(*) FROM lista WHERE $onde", [$selecaoId, ...$valores]);
        $linhas = $this->banco->linhas(
            "$com SELECT * FROM lista WHERE $onde ORDER BY $porOrdem, nome, candidatura_id LIMIT " . Pagina::POR_PAGINA . ' OFFSET ' . ($pagina - 1) * Pagina::POR_PAGINA,
            [$selecaoId, ...$valores]
        );
        $demanda = array_column($s['configuracao']['demanda'], null, 'demanda_id');
        $cargos = array_column($this->banco->linhas('SELECT codigo, nome FROM cargo'), 'nome', 'codigo');
        $comites = Papel::comites($this->banco, (int) $s['rodada_id']);
        $todos = array_map(static fn(string $json) => json_decode($json, true, 32, JSON_THROW_ON_ERROR), array_column($linhas, 'dados', 'candidatura_id'));
        $bloqueios = Motor::bloqueios($s['configuracao'], $todos, array_filter(array_column($linhas, 'alteracao_id', 'candidatura_id')));
        return new Pagina(array_map(static function (array $l) use ($s, $demanda, $cargos, $comites, $todos, $bloqueios): array {
            $dados = $todos[$l['candidatura_id']];
            $cargo = $dados['fatos']['cargo'];
            return [
                'candidatura_id' => (int) $l['candidatura_id'], 'pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'apelido' => $l['apelido'], 'resultado' => $l['resultado'],
                'ordem' => $l['ordem'] === null ? null : (int) $l['ordem'],
                'faixa' => $l['faixa'] === null ? null : ['numero' => (int) $l['faixa'], 'nome' => $s['configuracao']['regras']['prioridades'][$l['faixa'] - 1]['nome']],
                'reservado' => (bool) $l['reservado'], 'motivo' => $l['motivo'], 'explicacao' => $l['explicacao'], 'bloqueios' => $bloqueios[$l['candidatura_id']],
                'papel' => Papel::de(isset($comites[$l['pessoa_id']]), $cargo === null ? null : ['codigo' => $cargo, 'nome' => $cargos[$cargo] ?? $cargo]), 'cargo' => $cargo === null ? null : $cargos[$cargo] ?? $cargo, 'equipes_vedadas' => $dados['relacao']['equipes'] ?? [],
                'lugares' => array_map(static fn(int $d) => ['demanda_id' => $d, 'dia' => $demanda[$d]['dia'], 'atividades' => array_column($demanda[$d]['atividades'], 'nome'), 'padrao' => $demanda[$d]['padrao'] ?? false], json_decode((string) $l['lugares'], true) ?? []),
                'alteracao' => $l['alteracao_id'] === null ? null : ['alteracao_id' => (int) $l['alteracao_id'], 'decisao' => $l['decisao'], 'motivo' => $l['porque'], 'quem' => $l['quem'], 'quando' => $l['quando']],
            ];
        }, $linhas), $total, $pagina);
    }

    /** The lines of the demand by day and activity, as numbers for FIELD(): the database has only their numbers. */
    private static function linhasEmOrdem(array $demanda): string
    {
        usort($demanda, static fn(array $a, array $b): int => [$a['dia'], $a['atividades'][0]['nome'] ?? ''] <=> [$b['dia'], $b['atividades'][0]['nome'] ?? '']);
        return implode(', ', array_map(static fn(array $l): int => (int) $l['demanda_id'], $demanda)) ?: '0';
    }

    /** @return array<string, mixed> resultado, ordem, motivo, bloqueios (as in candidatos()), explicacao (what the person will read), cadastro, relacao (what HR decided about their answer on teams when it ran: resultado, equipes, atividades (atividade_id); null: never asked), and "fatos": what the rules read about the person (codigo, nome, valor; null: not known) */
    public function candidato(int $selecaoId, int $candidaturaId, User $leitor): array
    {
        $s = $this->selecao($selecaoId);
        $r = AcessoRodada::exigir($this->banco, (int) $s['rodada_id'], $leitor);
        $c = $this->banco->linha('SELECT * FROM voluntario_selecao_candidato WHERE selecao_id = ? AND candidatura_id = ?', [$selecaoId, $candidaturaId]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não está nesta seleção.');
        $nomes = array_column($this->regras->fatos((int) $r['rodada_id'], $leitor), 'nome', 'codigo');
        $dados = json_decode($c['dados'], true);
        return [
            'candidatura_id' => $candidaturaId, 'resultado' => $c['resultado'], 'ordem' => $c['ordem'] === null ? null : (int) $c['ordem'], 'motivo' => $c['motivo'],
            'bloqueios' => Motor::bloqueios($s['configuracao'], [$candidaturaId => $dados], $this->alteracoes($selecaoId))[$candidaturaId], 'explicacao' => $c['explicacao'], 'cadastro' => $dados['cadastro'],
            'relacao' => $dados['relacao'],
            'fatos' => array_map(static fn(string $codigo, mixed $valor) => ['codigo' => $codigo, 'nome' => $nomes[$codigo] ?? $codigo, 'valor' => $valor], array_keys($dados['fatos']), $dados['fatos']),
        ];
    }

    /**
     * Decides about one or several people at once.
     *
     * @param int[]  $candidaturaIds
     * @param string $decisao selecionar: has a place, before everybody else. concorrer: takes part with the others, whatever the rules of eligibility say, and what is missing does not stop them.
     *               espera: at the end of the waitlist. nao_elegivel: kept out by a rule, only one that has a public text
     * @param int|null $regra for nao_elegivel: which rule of "elegibilidade", 1 being the first
     * @return list<array{candidatura_id: int, nome: string, de: string, para: string}> everybody whose result changed, also the ones nobody decided about
     * @throws Recusado ESTADO: the run is not a proposal any more; or the registration was not approved, or the answer about teams not evaluated, and then nobody can give
     *         them a place; or HR called them not eligible because of a team, which only another evaluation changes
     */
    public function mudar(int $selecaoId, array $candidaturaIds, string $decisao, string $motivo, User $autor, ?int $regra = null): array
    {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escreva o motivo da mudança, com até 500 caracteres.');
        }
        if (!in_array($decisao, self::DECISOES, true) || $candidaturaIds === [] || ($regra !== null) !== ($decisao === 'nao_elegivel')) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha as pessoas e uma decisão. Só "não elegível" precisa de uma regra.');
        }
        $rodadaId = (int) $this->selecao($selecaoId)['rodada_id'];
        return $this->banco->transacao(function () use ($rodadaId, $selecaoId, $candidaturaIds, $decisao, $motivo, $autor, $regra): array {
            $s = $this->proposta($rodadaId, $selecaoId, $autor);
            if ($regra !== null && ($s['configuracao']['regras']['elegibilidade'][$regra - 1]['texto_publico'] ?? null) === null) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Esta regra não existe ou não tem texto público, então a pessoa não poderia ler por que não é elegível.');
            }
            $pessoas = $this->dados($selecaoId);
            foreach ($candidaturaIds = array_values(array_unique($candidaturaIds)) as $id) {
                if (!isset($pessoas[$id])) {
                    throw new Recusado(Recusado::NAO_EXISTE, 'Esta pessoa não está nesta seleção.');
                }
                $impede = Motor::impede($pessoas[$id]);
                if ($impede !== null && Motor::vinculoExclui($pessoas[$id])) {
                    throw new Recusado(Recusado::ESTADO, "$impede Para mudar isso, avalie a resposta de novo e rode a seleção outra vez.");
                }
                if ($impede !== null && ($pessoas[$id]['cadastro'] === EstadoCadastro::APROVADO->value ? in_array($decisao, ['selecionar', 'concorrer'], true) : $decisao !== 'espera')) {
                    throw new Recusado(Recusado::ESTADO, "$impede Por enquanto a pessoa só pode ficar na lista de espera.");
                }
            }
            $this->esquecer($selecaoId, $candidaturaIds);
            foreach ($candidaturaIds as $id) {
                $this->banco->inserir('voluntario_selecao_alteracao', [
                    'selecao_id' => $selecaoId, 'candidatura_id' => $id, 'decisao' => $decisao, 'regra' => $regra, 'motivo' => $motivo, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora(),
                ]);
            }
            return $this->calcular($s, $pessoas);
        });
    }

    /** Takes back what was decided about somebody. @return list<array{candidatura_id: int, nome: string, de: string, para: string}> as in mudar() */
    public function desfazer(int $selecaoId, int $candidaturaId, User $autor): array
    {
        $rodadaId = (int) $this->selecao($selecaoId)['rodada_id'];
        return $this->banco->transacao(function () use ($rodadaId, $selecaoId, $candidaturaId, $autor): array {
            $s = $this->proposta($rodadaId, $selecaoId, $autor);
            if ($this->esquecer($selecaoId, [$candidaturaId]) === 0) {
                throw new Recusado(Recusado::NAO_EXISTE, 'Ninguém mudou nada sobre esta pessoa.');
            }
            return $this->calcular($s, $this->dados($selecaoId));
        });
    }

    /**
     * @param string $impressao what ler() gave to the page this user is looking at. So nobody approves a result that a colleague changed a second earlier
     * @return bool true: it had enough approvals and took effect. False: waiting for others
     * @throws Recusado DESATUALIZADO: the result is another one now, show it again. ESTADO: somebody still needs a decision, the rules are a draft, or something changed since the run. EM_USO: this user already approved it
     */
    public function aprovar(int $selecaoId, User $autor, string $impressao): bool
    {
        $rodadaId = (int) $this->selecao($selecaoId)['rodada_id'];
        return $this->banco->transacao(function () use ($rodadaId, $selecaoId, $autor, $impressao): bool {
            $s = $this->proposta($rodadaId, $selecaoId, $autor);
            if ($impressao !== $s['resultado_sha256']) {
                throw new Recusado(Recusado::DESATUALIZADO, 'O resultado mudou depois que você abriu a página. Confira de novo antes de aprovar.');
            }
            $r = (array) AcessoRodada::ler($this->banco, (int) $s['rodada_id']);
            $indecisos = (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_selecao_candidato WHERE selecao_id = ? AND resultado = 'decidir'", [$selecaoId]);
            $impede = $indecisos > 0 ? ["$indecisos pessoa(s) ainda precisam de uma decisão."] : [];
            if ($this->banco->valor('SELECT publicada_em FROM voluntario_regra_versao WHERE versao_id = ?', [$s['regra_versao_id']]) === null) {
                $impede[] = 'As regras ainda são um rascunho: publique-as.';
            }
            $mudou = $this->mudou($s, $r);
            if ($mudou !== []) {
                $impede = [...$impede, ...$mudou, 'Rode a seleção de novo.'];
            }
            if ($impede !== []) {
                throw new Recusado(Recusado::ESTADO, implode(' ', $impede));
            }
            if ($this->banco->valor('SELECT 1 FROM voluntario_selecao_aprovacao WHERE selecao_id = ? AND resultado_sha256 = ? AND autor_id = ?', [$selecaoId, $s['resultado_sha256'], $autor->getUserId()]) !== null) {
                throw new Recusado(Recusado::EM_USO, 'Você já aprovou esta seleção. Falta a aprovação de outra pessoa.');
            }
            $this->banco->inserir('voluntario_selecao_aprovacao', ['selecao_id' => $selecaoId, 'resultado_sha256' => $s['resultado_sha256'], 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora()]);
            $quantas = (int) $this->banco->valor('SELECT COUNT(DISTINCT autor_id) FROM voluntario_selecao_aprovacao WHERE selecao_id = ? AND resultado_sha256 = ?', [$selecaoId, $s['resultado_sha256']]);
            if ($quantas < (int) $r['aprovacoes_necessarias']) {
                return false;
            }
            $this->efetivar($s, $autor);
            return true;
        });
    }

    /** Does the stored run give the same result when done again? False means the code changed (algoritmo) or somebody was erased. */
    public function reproduz(int $selecaoId, User $leitor): bool
    {
        $s = $this->selecao($selecaoId);
        AcessoRodada::exigir($this->banco, (int) $s['rodada_id'], $leitor);
        return self::shaDoResultado(Motor::decidir($s['configuracao'], $this->dados($selecaoId), $s['semente'], $this->alteracoes($selecaoId))) === $s['resultado_sha256'];
    }

    /**
     * May the result of this round be published? Only what the selection has to say about it.
     *
     * @return array{selecao_id: ?int, impede: string[]} selecao_id: the approved one; null when there was never a run, and then nothing stops it
     */
    public function paraPublicar(array $rodada): array
    {
        if ($this->banco->valor('SELECT 1 FROM voluntario_selecao WHERE rodada_id = ? LIMIT 1', [$rodada['rodada_id']]) === null) {
            return ['selecao_id' => null, 'impede' => []];
        }
        $id = $this->banco->valor("SELECT selecao_id FROM voluntario_selecao WHERE rodada_id = ? AND estado = 'aprovada'", [$rodada['rodada_id']]);
        if ($id === null) {
            return ['selecao_id' => null, 'impede' => ['A seleção desta rodada ainda não foi aprovada.']];
        }
        $s = $this->selecao((int) $id);
        $comLugar = $this->relacoesDeQuemTemLugar($rodada, $s['configuracao']);
        $mudou = [...$this->mudou($s, $rodada), ...($comLugar['fora'] === 0 ? [] : ["{$comLugar['fora']} pessoa(s) não podem ocupar o lugar que têm, pelo vínculo com uma equipe."])];
        return ['selecao_id' => (int) $id, 'impede' => [
            ...($comLugar['aguardam'] === 0 ? [] : ["Falta avaliar o que {$comLugar['aguardam']} pessoa(s) com lugar responderam sobre vínculo com equipes."]),
            ...($mudou === [] ? [] : ['A aprovação da seleção não vale mais.', ...$mudou, 'Rode a seleção de novo e aprove.']),
        ]];
    }

    /**
     * People may answer again, and HR may evaluate again, after the approval.
     * Nobody may read "Selecionado" with an answer nobody read, or in a place
     * they cannot take.
     *
     * @return array{aguardam: int, fora: int} of the people with a place now
     */
    private function relacoesDeQuemTemLugar(array $rodada, array $configuracao): array
    {
        $estados = array_column(EstadoCandidatura::COM_LUGAR, 'value');
        $comLugar = array_flip($this->banco->coluna('SELECT candidatura_id FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($estados) . ')', [$rodada['rodada_id'], ...$estados]));
        $lugares = [];
        foreach ($this->banco->linhas('SELECT a.candidatura_id, a.demanda_id FROM voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) WHERE d.rodada_id = ? AND a.encerrada_em IS NULL', [$rodada['rodada_id']]) as $l) {
            $lugares[$l['candidatura_id']][$l['demanda_id']] = true;
        }
        $demanda = array_column($configuracao['demanda'], null, 'demanda_id');
        $conta = ['aguardam' => 0, 'fora' => 0];
        foreach (array_intersect_key($this->entrada->pessoas($rodada, $configuracao), $comLugar) as $id => $p) {
            $conta['aguardam'] += (int) (($p['relacao']['resultado'] ?? null) === RelacoesEquipe::AGUARDA);
            $conta['fora'] += (int) (Motor::vinculoExclui($p) || array_filter(array_intersect_key($demanda, $lugares[$id] ?? []), static fn(array $l) => Motor::vedada($l, $p)) !== []);
        }
        return $conta;
    }

    /** @return string[] */
    private function faltaNa(array $r): array
    {
        return array_keys(array_filter([
            'O resultado desta rodada já foi publicado: agora se chama da lista de espera.' => $r['resultado_publicado_em'] !== null,
            self::FALTA_EVENTO => $r['evento_id'] === null,
            'Informe o limite de pessoas da rodada, nos ajustes.' => $r['limite_pessoas'] === null,
            'Cadastre a demanda da rodada.' => $this->banco->valor("SELECT 1 FROM voluntario_demanda WHERE rodada_id = ? AND estado = 'aberta' AND tipo = 'pedida' LIMIT 1", [$r['rodada_id']]) === null,
            'Escreva as regras da rodada.' => $this->regras->maisNova((int) $r['rodada_id']) === null,
            Publicacao::FALTA_CONFIRMACAO => Publicacao::semConfirmacao($this->banco, $r, $this->relogio->now()->format('Y-m-d')),
        ]));
    }

    /** Runs Motor with what is stored and writes the result. @return list<array{candidatura_id: int, nome: string, de: string, para: string}> whose result changed */
    private function calcular(array $s, array $pessoas): array
    {
        $alteracoes = $this->alteracoes((int) $s['selecao_id']);
        $forcadas = count(array_filter($alteracoes, static fn(array $a, int $id) => $a['decisao'] === 'selecionar' && Motor::impede($pessoas[$id]) === null, ARRAY_FILTER_USE_BOTH));
        if ($forcadas > $s['configuracao']['rodada']['limite']) {
            throw new Recusado(Recusado::ESTADO, "Há $forcadas pessoas com lugar por decisão do RH, e a rodada recebe {$s['configuracao']['rodada']['limite']}. Desfaça alguma decisão ou aumente o limite.");
        }
        $resultado = Motor::decidir($s['configuracao'], $pessoas, $s['semente'], $alteracoes);
        $antes = array_column($this->banco->linhas('SELECT candidatura_id, resultado FROM voluntario_selecao_candidato WHERE selecao_id = ?', [$s['selecao_id']]), 'resultado', 'candidatura_id');
        foreach (array_chunk($resultado, 100, true) as $parte) {
            $valores = [];
            foreach ($parte as $id => $p) {
                array_push(
                    $valores, (int) $s['selecao_id'], $id, json_encode($pessoas[$id], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $p['resultado'], $p['ordem'], $p['faixa'], (int) $p['reservado'], $p['motivo'], $p['motivo_codigo'], $p['explicacao'],
                    $p['lugares'] === [] ? null : json_encode($p['lugares'], JSON_THROW_ON_ERROR)
                );
            }
            $this->banco->executar(
                'INSERT INTO voluntario_selecao_candidato (selecao_id, candidatura_id, dados, resultado, ordem, faixa, reservado, motivo, motivo_codigo, explicacao, lugares) VALUES ' . implode(', ', array_fill(0, count($parte), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'))
                . ' ON DUPLICATE KEY UPDATE resultado = VALUES(resultado), ordem = VALUES(ordem), faixa = VALUES(faixa), reservado = VALUES(reservado), motivo = VALUES(motivo), motivo_codigo = VALUES(motivo_codigo), explicacao = VALUES(explicacao), lugares = VALUES(lugares)',
                $valores
            );
        }
        $this->banco->executar('UPDATE voluntario_selecao SET resultado_sha256 = ? WHERE selecao_id = ?', [self::shaDoResultado($resultado), $s['selecao_id']]);
        $mudaram = array_filter($antes, static fn(string $de, int $id) => $de !== $resultado[$id]['resultado'], ARRAY_FILTER_USE_BOTH);
        $nomes = $mudaram === [] ? [] : $this->banco->linhas(
            Pessoas::DONO . ' SELECT c.candidatura_id, p.nome FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
             WHERE c.candidatura_id IN (' . Banco::marcas($mudaram) . ') ORDER BY p.nome, c.candidatura_id',
            array_keys($mudaram)
        );
        return array_map(static fn(array $n) => ['candidatura_id' => (int) $n['candidatura_id'], 'nome' => $n['nome'], 'de' => $antes[$n['candidatura_id']], 'para' => $resultado[$n['candidatura_id']]['resultado']], $nomes);
    }

    /** The approved proposal becomes everybody's state and place. They read nothing yet. */
    private function efetivar(array $s, User $autor): void
    {
        $id = (int) $s['selecao_id'];
        $this->banco->executar("UPDATE voluntario_selecao SET estado = 'substituida' WHERE rodada_id = ? AND estado = 'aprovada'", [$s['rodada_id']]);
        $this->banco->executar("UPDATE voluntario_selecao SET estado = 'aprovada', aprovada_em = ? WHERE selecao_id = ?", [$this->agora(), $id]);
        $linhas = $this->banco->linhas('SELECT candidatura_id, resultado, lugares FROM voluntario_selecao_candidato WHERE selecao_id = ?', [$id]);
        $feitas = array_flip($this->candidaturas->aplicarSelecao(array_map(static fn(string $r) => self::RESULTADOS[$r], array_column($linhas, 'resultado', 'candidatura_id')), "Seleção nº $id", $autor->getUserId()));
        $this->banco->executar('UPDATE voluntario_alocacao a JOIN voluntario_demanda d USING (demanda_id) SET a.encerrada_em = ? WHERE d.rodada_id = ? AND a.encerrada_em IS NULL', [$this->agora(), $s['rodada_id']]);
        $valores = [];
        foreach ($linhas as $l) {
            foreach (isset($feitas[$l['candidatura_id']]) ? json_decode((string) $l['lugares'], true) ?? [] : [] as $demandaId) {
                array_push($valores, (int) $l['candidatura_id'], $demandaId, 'selecao', $autor->getUserId(), $this->agora());
            }
        }
        foreach (array_chunk($valores, 5 * 200) as $parte) {
            $this->banco->executar('INSERT INTO voluntario_alocacao (candidatura_id, demanda_id, origem, autor_id, criado_em) VALUES ' . implode(', ', array_fill(0, intdiv(count($parte), 5), '(?, ?, ?, ?, ?)')), $parte);
        }
    }

    /**
     * What changed since the run, in words. People only matter while it is a
     * proposal: after that, HR deals with them one at a time.
     *
     * @return string[]
     */
    private function mudou(array $s, array $rodada): array
    {
        $antes = $s['configuracao'];
        $agora = $this->entrada->configuracao($rodada, $antes['regras']);
        $mudou = [];
        if ($s['estado'] === 'substituida') {
            return ['Outra seleção já tomou o lugar desta.'];
        }
        if (Entrada::impressao($agora) !== $s['configuracao_sha256']) {
            $mudou = array_keys(array_filter([
                'As horas do dia normal mudaram.' => $antes['rodada']['horas'] !== $agora['rodada']['horas'],
                'O limite de pessoas mudou.' => $antes['rodada']['limite'] !== $agora['rodada']['limite'],
                'Os dias ou o evento da rodada mudaram.' => array_diff_key($antes['rodada'], ['horas' => 0, 'limite' => 0]) !== array_diff_key($agora['rodada'], ['horas' => 0, 'limite' => 0]),
                // The hours show in every line that has none of its own.
                'A demanda mudou.' => self::semDiaNormal($antes['demanda']) !== self::semDiaNormal($agora['demanda']),
            ]));
        }
        $versao = $this->banco->linha('SELECT numero, definicao, publicada_em, descartada_em FROM voluntario_regra_versao WHERE versao_id = ?', [$s['regra_versao_id']]);
        if ($versao['descartada_em'] !== null || json_decode($versao['definicao'], true) !== $antes['regras'] || ($this->regras->publicada((int) $rodada['rodada_id'])['numero'] ?? 0) > (int) $versao['numero']) {
            $mudou[] = 'As regras mudaram.';
        }
        if ($s['estado'] === 'proposta') {
            $era = $this->dados((int) $s['selecao_id']);
            $e = $this->entrada->pessoas($rodada, $antes);
            $novas = count(array_diff_key($e, $era));
            // As they are read back from JSON, so that only real differences count.
            $diferentes = count(array_filter(array_intersect_key($e, $era), static fn(array $p, int $id) => json_decode(json_encode($p, JSON_THROW_ON_ERROR), true) !== $era[$id], ARRAY_FILTER_USE_BOTH));
            $mudou = [...$mudou, ...($novas === 0 ? [] : ["$novas pessoa(s) se inscreveram depois."]), ...($diferentes === 0 ? [] : ["O que sabemos de $diferentes pessoa(s) mudou."])];
        }
        return $mudou;
    }

    private static function semDiaNormal(array $demanda): string
    {
        return Entrada::impressao(['demanda' => array_map(static fn(array $l) => $l['horas_proprias'] ? $l : array_diff_key($l, ['inicio' => 0, 'fim' => 0]), $demanda)]);
    }

    /** The decisions of the run before, for whoever is still a candidate. */
    private function trazerAlteracoes(int $deId, array $regrasAntes, int $paraId, array $configuracao, array $pessoas): void
    {
        foreach ($this->banco->linhas('SELECT candidatura_id, decisao, regra, motivo, autor_id, criado_em FROM voluntario_selecao_alteracao WHERE selecao_id = ? AND desfeita_em IS NULL ORDER BY alteracao_id', [$deId]) as $a) {
            if (!isset($pessoas[$a['candidatura_id']])) {
                continue;
            }
            if ($a['regra'] !== null) {
                $onde = array_search($regrasAntes['elegibilidade'][$a['regra'] - 1], $configuracao['regras']['elegibilidade'], true);
                if ($onde === false) {
                    continue; // The rule is not there any more, so nobody can be out because of it.
                }
                $a['regra'] = $onde + 1;
            }
            $this->banco->inserir('voluntario_selecao_alteracao', ['selecao_id' => $paraId] + $a);
        }
    }

    /** @param int[] $candidaturaIds @return int how many decisions were taken back */
    private function esquecer(int $selecaoId, array $candidaturaIds): int
    {
        return $this->banco->executar('UPDATE voluntario_selecao_alteracao SET desfeita_em = ? WHERE selecao_id = ? AND desfeita_em IS NULL AND candidatura_id IN (' . Banco::marcas($candidaturaIds) . ')', [$this->agora(), $selecaoId, ...$candidaturaIds]);
    }

    /** @return array<int, array{decisao: string, regra: ?int, motivo: string}> the decisions that stand, by candidatura_id */
    private function alteracoes(int $selecaoId): array
    {
        $alteracoes = [];
        foreach ($this->banco->linhas('SELECT candidatura_id, decisao, regra, motivo FROM voluntario_selecao_alteracao WHERE selecao_id = ? AND desfeita_em IS NULL', [$selecaoId]) as $a) {
            $alteracoes[(int) $a['candidatura_id']] = ['decisao' => $a['decisao'], 'regra' => $a['regra'] === null ? null : (int) $a['regra'], 'motivo' => $a['motivo']];
        }
        return $alteracoes;
    }

    /** @return list<array{candidatura_id: int, nome: string, ordem: int, dados: array<string, mixed>}> the waitlist of the run in order, without who HR put there */
    private function esperam(int $selecaoId): array
    {
        return array_map(static fn(array $l) => ['candidatura_id' => (int) $l['candidatura_id'], 'nome' => $l['nome'], 'ordem' => (int) $l['ordem'], 'dados' => json_decode($l['dados'], true, 32, JSON_THROW_ON_ERROR)], $this->banco->linhas(
            Pessoas::DONO . " SELECT c.candidatura_id, p.nome, c.ordem, c.dados FROM voluntario_selecao_candidato c JOIN voluntario_candidatura k USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id)
             JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz LEFT JOIN voluntario_selecao_alteracao a ON a.selecao_id = c.selecao_id AND a.candidatura_id = c.candidatura_id AND a.desfeita_em IS NULL
             WHERE c.selecao_id = ? AND c.resultado = 'lista_de_espera' AND COALESCE(a.decisao, '') <> 'espera' ORDER BY c.ordem",
            [$selecaoId]
        ));
    }

    /** @return array<int, array<string, mixed>> the frozen copies about people */
    private function dados(int $selecaoId): array
    {
        return array_map(
            static fn(string $json) => json_decode($json, true, 32, JSON_THROW_ON_ERROR),
            array_column($this->banco->linhas('SELECT candidatura_id, dados FROM voluntario_selecao_candidato WHERE selecao_id = ? ORDER BY candidatura_id', [$selecaoId]), 'dados', 'candidatura_id')
        );
    }

    /** The run, its round locked, for whoever may decide about it. */
    private function proposta(int $rodadaId, int $selecaoId, User $autor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
        $s = $this->selecao($selecaoId);
        if ($s['estado'] !== 'proposta') {
            throw new Recusado(Recusado::ESTADO, $s['estado'] === 'aprovada' ? 'Esta seleção já foi aprovada. Para mudar alguma coisa, rode outra.' : 'Outra seleção já tomou o lugar desta.');
        }
        return $s;
    }

    /** @return array<string, mixed> the row, with the configuration read */
    private function selecao(int $selecaoId): array
    {
        $s = $this->banco->linha('SELECT s.*, u.username AS por FROM voluntario_selecao s LEFT JOIN user u ON u.user_id = s.autor_id WHERE s.selecao_id = ?', [$selecaoId]) ?? throw AcessoRodada::recusar();
        return ['configuracao' => json_decode($s['configuracao'], true, 32, JSON_THROW_ON_ERROR)] + $s;
    }

    /** Without the reasons, which are words about the same result. */
    private static function shaDoResultado(array $resultado): string
    {
        ksort($resultado);
        return Entrada::sha(array_map(static fn(array $p) => [$p['resultado'], $p['ordem'], $p['faixa'], $p['reservado'], $p['explicacao'], $p['lugares']], $resultado));
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
