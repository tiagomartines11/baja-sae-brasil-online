<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Perfil\Perfil;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Validacao\Telefone;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * HR and the registrations of volunteers (BAJAAPP-119). The person's side is
 * Voluntariado, and their profile (Perfil).
 *
 * Every function checks who is asking: seeing needs voluntario.read, deciding
 * needs voluntario.approve. Without it: Recusado SEM_PERMISSAO.
 *
 * ONE REGISTRATION FOR ALL OF BAJA, and HR of a regional works on it too, for
 * the people AcessoPessoa says it reaches. It asks for information, approves
 * and refuses while a registration waits, and that counts for all of BAJA.
 * ONLY HR OF THE PROGRAM THAT KEEPS THE REGISTRATION (decideTudo) chooses a
 * rank, opens a decided registration again, and changes the standing. For a
 * regional the rank is the one the education suggests; whoever an old
 * spreadsheet suggests a rank for waits for the program's HR.
 *
 * TWO TEXTS. "motivo" is what HR writes for itself. "mensagem" is what the
 * person reads. Neither is ever used as the other, and a "motivo" is not for
 * who has only voluntario.read: the endpoints leave it out, with the CPF.
 *
 * Joined records are one person, and appear once: RegistroCadastro::ORDEM
 * says with which registration.
 */
final class AnaliseCadastros
{
    /** What the filter "cpf" takes, and what each item has in "cpf". */
    public const CPF = ['informado', 'nao_tem', 'em_conflito', 'nao_guardado', 'de_novo', 'nao_informado'];

    /** What listar() can be ordered by. The words are columns of lista(). Who has nothing there is at the end both ways. */
    public const ORDENS = [
        'nome' => 'nome {sentido}', 'enviado' => 'enviado_em IS NULL, enviado_em {sentido}', 'estado' => "FIELD(estado, 'em_analise', 'falta_informacao', 'aprovado', 'recusado') {sentido}",
        'cargo' => 'cargo_id IS NULL, cargo_ordem {sentido}, cargo_id {sentido}', 'a_conferir' => 'a_conferir {sentido}',
        // For who may not know about the CPF: without what only that would tell.
        'a_conferir_sem_cpf' => "a_conferir - (cpf NOT IN ('informado', 'de_novo')) - (duplicatas > 0) {sentido}",
    ];

    /**
     * THE RULE OF THE CPF'S STATE, written once: the list shows it, and
     * aprovar() decides by it. CPF_DE goes after Pessoas::DONO, or donoDe().
     * CPF_ESTADO is the column, with ditos as "s", cpfs and pares joined.
     */
    private const CPF_DE = "ditos AS (
                SELECT d.raiz, p.cpf_situacao, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY p.cpf_situacao IS NULL, p.pessoa_id = d.raiz DESC, p.pessoa_id) AS lugar FROM pessoa p JOIN dono d USING (pessoa_id)
            ), cpfs AS (
                SELECT d.raiz, MAX(doc.cpf_indice) AS indice FROM pessoa_documento doc JOIN dono d USING (pessoa_id) GROUP BY d.raiz
            ), pares AS (
                SELECT raiz, COUNT(DISTINCT outra) AS quantos, MAX(FIND_IN_SET('cpf', sinais) > 0) AS de_cpf FROM (
                    SELECT a.raiz, b.raiz AS outra, u.sinais FROM pessoa_duplicata u JOIN dono a ON a.pessoa_id = u.pessoa_a_id JOIN dono b ON b.pessoa_id = u.pessoa_b_id WHERE u.decisao IS NULL AND a.raiz <> b.raiz
                    UNION ALL SELECT b.raiz, a.raiz, u.sinais FROM pessoa_duplicata u JOIN dono a ON a.pessoa_id = u.pessoa_a_id JOIN dono b ON b.pessoa_id = u.pessoa_b_id WHERE u.decisao IS NULL AND a.raiz <> b.raiz
                ) t GROUP BY raiz
            )";
    private const CPF_ESTADO = "CASE WHEN s.cpf_situacao = 'em_conflito' AND (cpfs.raiz IS NULL OR pares.de_cpf = 1) THEN 'em_conflito'
                         WHEN cpfs.raiz IS NOT NULL THEN 'informado'
                         WHEN s.cpf_situacao IS NULL OR s.cpf_situacao = 'informado' THEN 'nao_informado' ELSE s.cpf_situacao END";

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private AcessoPessoa $acesso,
        private CofreCpf $cpf,
        private FichaPessoa $ficha,
        private Duplicatas $duplicatas,
        private Cadastros $cadastros,
        private Programas $programas,
        private RegistroCadastro $registroCadastro,
        private Fila $fila,
        private RelacoesEquipe $relacoes,
        private Perfil $perfil,
        private ParteVoluntarios $parte,
        private Registro $registro,
    ) {
    }

    /** May this user do everything with the registrations of this program? HR of a regional, only a part: see the class. */
    public function decideTudo(string $programaId, User $autor): bool
    {
        return Authorization::can($autor, Permission::VOLUNTARIO_APPROVE, ScopeNode::programa($this->programas->doCadastro($programaId)));
    }

    /**
     * The programs whose volunteers this user may see, in the site's order.
     *
     * A program that keeps no registrations of its own (Programas::doCadastro)
     * is here only when the user may do there something they may not do in the
     * one above it: otherwise its people and campaigns are already among those
     * of that one.
     *
     * @return list<array{programa_id: string, nome: string, guarda_cadastros: bool, cadastros_de: ?array{programa_id: string, nome: string}, pode_preparar: bool, pode_decidir: bool, pode_ler_cpf: bool, pode_ler_sigilosas: bool, cargos: list<array{cargo_id: int, codigo: string, nome: string}>}>
     *         cadastros_de: for a regional, the program above that keeps its registrations; pode_preparar: false for who only reads. cargos: the ranks aprovar() and promover() take, the lowest first
     */
    public function programas(User $leitor): array
    {
        $programas = [];
        foreach ($this->banco->linhas('SELECT programa_id, nome FROM programa ORDER BY ordem, programa_id') as $p) {
            $id = (string) $p['programa_id'];
            $pode = static fn(Permission $permissao, string $em): bool => Authorization::can($leitor, $permissao, ScopeNode::programa($em));
            if (!$pode(Permission::VOLUNTARIO_READ, $id)) {
                continue;
            }
            $acima = $this->programas->doCadastro($id);
            $guarda = $acima === $id && $this->banco->valor('SELECT 1 FROM voluntario_programa WHERE programa_id = ? UNION SELECT 1 FROM voluntario_cadastro WHERE programa_id = ? LIMIT 1', [$id, $id]) !== null;
            $temCampanhas = $this->banco->valor('SELECT 1 FROM voluntario_campanha WHERE programa_id = ? LIMIT 1', [$id]) !== null;
            if ($acima === $id ? !$guarda && !$temCampanhas : $pode($pode(Permission::VOLUNTARIO_MANAGE, $id) ? Permission::VOLUNTARIO_MANAGE : Permission::VOLUNTARIO_READ, $acima)) {
                continue;
            }
            $dos = $this->cadastros->programaEAcima($id);
            $programas[] = [
                'programa_id' => $id, 'nome' => $p['nome'], 'guarda_cadastros' => $guarda,
                'cadastros_de' => $acima === $id ? null : ['programa_id' => $acima, 'nome' => (string) $this->banco->valor('SELECT nome FROM programa WHERE programa_id = ?', [$acima])],
                'pode_preparar' => $pode(Permission::VOLUNTARIO_MANAGE, $id), 'pode_decidir' => $pode(Permission::VOLUNTARIO_APPROVE, $id), 'pode_ler_cpf' => $pode(Permission::VOLUNTARIO_READ_CPF, $id), 'pode_ler_sigilosas' => $pode(Permission::VOLUNTARIO_READ_SENSITIVE, $id),
                'cargos' => $this->banco->linhas('SELECT cargo_id, codigo, nome FROM cargo WHERE ativo = 1 AND programa_id IN (' . Banco::marcas($dos) . ') ORDER BY ordem, cargo_id', $dos),
            ];
        }
        return $programas;
    }

    /**
     * The registration that counts for each of these people, for a list to
     * link to it. Whoever has none, or never sent it, is left out. For a
     * regional, so is whoever it does not reach.
     *
     * @param int[] $pessoaIds
     * @return array<int, int> person => cadastro_id
     */
    public function cadastrosDe(array $pessoaIds, string $programaId, User $leitor): array
    {
        $this->exigir($leitor, Permission::VOLUNTARIO_READ, $programaId);
        $pessoaIds = array_values(array_unique(array_map('intval', $pessoaIds)));
        if ($pessoaIds === []) {
            return [];
        }
        [$ligadas, $daLigacao] = $this->ligadas($this->programas->doCadastro($programaId) === $programaId ? null : [$programaId, ...$this->cadastros->programasAbaixo($programaId)]);
        return array_map(intval(...), array_column($this->banco->linhas(
            Pessoas::DONO . ", ligadas AS ($ligadas)" . ', cada AS (
                SELECT d.raiz, k.cadastro_id, k.estado, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY ' . RegistroCadastro::ORDEM . ') AS lugar
                FROM voluntario_cadastro k JOIN dono d USING (pessoa_id) WHERE k.programa_id = ? AND d.raiz IN (' . Banco::marcas($pessoaIds) . ")" . ($daLigacao === [] ? '' : ' AND d.raiz IN (SELECT raiz FROM ligadas)') . "
             ) SELECT raiz, cadastro_id FROM cada WHERE lugar = 1 AND estado <> 'rascunho'",
            [...$daLigacao, $this->programas->doCadastro($programaId), ...$pessoaIds]
        ), 'cadastro_id', 'raiz'));
    }

    /**
     * The standing in force today. Null: nobody ever wrote one, so the person
     * is regular. Why it was changed is FichaPessoa::lerMotivoDaSituacao(),
     * which needs its own permission and is logged.
     *
     * @return array{situacao_id: int, programa_id: string, situacao: string, inicio: string, expira_em: ?string}|null
     */
    public function situacao(int $pessoaId, string $programaId, User $leitor): ?array
    {
        $this->exigir($leitor, Permission::VOLUNTARIO_READ, $programaId);
        $this->acesso->exigir($leitor, Permission::VOLUNTARIO_READ, $pessoaId);
        return $this->ficha->situacao($pessoaId, $programaId, $this->relogio->now()->format('Y-m-d'));
    }

    /**
     * Without an order, the ones waiting longest first; those only imported at the end.
     *
     * @param array{estado?: string, texto?: string, cargo?: string, identidade?: string, cpf?: string, relacao?: string, contato?: string, nome?: string, historico?: string} $filtros
     *        estado: see EstadoCadastro; texto: part of a name, nickname or e-mail; cargo: code, or "sem";
     *        identidade: "conferida" or "nao_conferida"; cpf: see CPF. "nao_informado" is somebody who was not asked yet;
     *        relacao: what they answered about teams: "aguarda" (HR has to read it), "nenhuma" (never asked), "sem_vinculo" (a "não" that needs nobody), or a ResultadoRelacao;
     *        contato: "telefone_errado" (none, or one that cannot be right) or "email_errado" (none, or our last message to it was refused);
     *        nome: "mudou", after the identity was checked (conferirNome); historico: "apontado", they said that something of ours is wrong (HistoricoProprio::responder);
     *        cargo_falta: "regional", see "espera_cargo" below
     * @param string $ordem one of ORDENS, with "-" before it for the other way round; '' is the order above. Two that are equal go by name
     * @return Pagina each item: cadastro_id, pessoa_id, nome, apelido, estado, origem, enviado_em, cpf, identidade_conferida (bool),
     *         cargo (codigo and nome, or null), cargo_sugerido (cargo_id, codigo, nome; or null: what an import asked HR to look at, else the first rank for their education),
     *         formado (bool or null), duplicatas (pairs waiting for a decision),
     *         a_conferir (how many things HR has to look at before approving: never sent by the person, the CPF, duplicates, no rank to suggest, the name changed, the answer about teams),
     *         cargo_da_planilha (bool): they have no rank, and an old spreadsheet suggests one, so only decideTudo() approves them;
     *         espera_cargo (bool): the same, of somebody who sent it and whom a regional reaches: it is HR of the program above that has to act,
     *         nome_mudou (bool), apontamentos (how many "this is wrong" wait for an answer),
     *         relacao (null: never asked; else relacao_id, tem_vinculo: bool or null, texto: their own words, null for a "não", aguarda: bool, resultado: ResultadoRelacao or null). Decide with RelacoesEquipe
     */
    public function listar(string $programaId, array $filtros, User $leitor, int $pagina = 1, string $ordem = ''): Pagina
    {
        $this->exigir($leitor, Permission::VOLUNTARIO_READ, $programaId);
        $porOrdem = Ordem::sql(self::ORDENS, $ordem, 'enviado_em IS NULL, enviado_em');
        $onde = ['1 = 1'];
        $valores = [];
        foreach ($filtros as $filtro => $valor) {
            if (!is_string($valor)) {
                throw self::filtroInvalido();
            }
            if (trim($valor) === '') {
                continue;
            }
            switch ($filtro) {
                case 'estado':
                    [$onde[], $valores[]] = ['estado = ?', (EstadoCadastro::tryFrom($valor) ?? throw self::filtroInvalido())->value];
                    break;
                case 'cpf':
                    [$onde[], $valores[]] = ['cpf = ?', in_array($valor, self::CPF, true) ? $valor : throw self::filtroInvalido()];
                    break;
                case 'identidade':
                    [$onde[], $valores[]] = ['identidade_conferida = ?', match ($valor) { 'conferida' => 1, 'nao_conferida' => 0, default => throw self::filtroInvalido() }];
                    break;
                case 'relacao':
                    $semResultado = [RelacoesEquipe::NENHUMA => 'relacao_id IS NULL', RelacoesEquipe::AGUARDA => 'relacao_aguarda = 1', RelacoesEquipe::SEM_VINCULO => 'relacao_aguarda = 0 AND relacao_resultado IS NULL'];
                    if (isset($semResultado[$valor])) {
                        $onde[] = $semResultado[$valor];
                        break;
                    }
                    [$onde[], $valores[]] = ['relacao_resultado = ?', (ResultadoRelacao::tryFrom($valor) ?? throw self::filtroInvalido())->value];
                    break;
                case 'contato':
                    $onde[] = match ($valor) { 'telefone_errado' => 'telefone_errado = 1', 'email_errado' => 'email_errado = 1', default => throw self::filtroInvalido() };
                    break;
                case 'nome':
                    $onde[] = $valor === 'mudou' ? 'nome_mudou = 1' : throw self::filtroInvalido();
                    break;
                case 'historico':
                    $onde[] = $valor === 'apontado' ? 'apontamentos > 0' : throw self::filtroInvalido();
                    break;
                case 'cargo_falta':
                    $onde[] = $valor === 'regional' ? 'espera_cargo = 1' : throw self::filtroInvalido();
                    break;
                case 'cargo':
                    $onde[] = $valor === 'sem' ? 'cargo_id IS NULL' : 'cargo_codigo = ?';
                    $valores = [...$valores, ...($valor === 'sem' ? [] : [$valor])];
                    break;
                case 'texto':
                    [$onde[], $partes] = Pessoas::comTexto($valor);
                    $valores = [...$valores, ...$partes];
                    break;
                default:
                    throw self::filtroInvalido();
            }
        }
        return $this->pagina($programaId, implode(' AND ', $onde), $valores, "$porOrdem, nome, cadastro_id", $pagina);
    }

    /**
     * One registration as listar() gives it, without going through the others.
     * To look again at each of many before aprovar(): ler() asks the database
     * for much more.
     *
     * @return array<string, mixed>
     */
    public function item(int $cadastroId, User $leitor): array
    {
        $c = $this->cadastro($cadastroId, $leitor, Permission::VOLUNTARIO_READ);
        return $this->itemDe($c['programa_id'], $this->pessoas->registros((int) $c['pessoa_id']));
    }

    /**
     * One registration, for the page where HR decides.
     *
     * @param string[]|null $alcance for a page of a regional: the duplicates are only of people it reaches, as in Duplicatas::pendentes()
     * @return array<string, mixed> what listar() gives, and: cpf_mascarado, dados (Pessoas::dados), emails, formacoes, vinculos, areas,
     *         historico (historico_id, da_pessoa: they wrote it, else HistoricoRh corrects it; pode_corrigir: and this user may; evento, evento_codigo: null for one that is not in the system, ano, dia, atividade, atividade_texto: what they wrote it was, atividade_catalogo_id, certeza, resultado; apontamento: what they say is wrong, waiting for HistoricoProprio::responder(), or null: apontamento_id, texto, quando),
     *         faltas (as in Voluntariado::situacao), corrigir ("card.field" => what is wrong on file), motivacao, nome_mudou (antes, depois, quando; or null),
     *         identidade (meio, em, por; null when it was not checked), respostas (always null: there is no registration form any more),
     *         comites (the seats they have today: comite, funcao, programa_id, abrangencia, inicio, fim),
     *         relacao (RelacoesEquipe::ler: also quando, avaliacao with who decided, when and why, and anterior), mudancas (de, para, origem, motivo, mensagem, quem, quando), duplicatas (Duplicatas::pendentes, only about them)
     */
    public function ler(int $cadastroId, User $leitor, ?array $alcance = null): array
    {
        $c = $this->cadastro($cadastroId, $leitor, Permission::VOLUNTARIO_READ);
        $registros = $this->pessoas->registros((int) $c['pessoa_id']);
        $item = $this->itemDe($c['programa_id'], $registros);
        $em = Banco::marcas($registros);
        try {
            $cpf = $this->cpf->mascarado($registros[0]);
        } catch (Recusado) {
            $cpf = null;
        }
        return [
            'cpf_mascarado' => $cpf,
            'dados' => $this->pessoas->dados($registros[0]),
            'emails' => $this->banco->coluna("SELECT DISTINCT email FROM pessoa_email WHERE pessoa_id IN ($em) ORDER BY email", $registros),
            'formacoes' => $this->banco->linhas("SELECT nivel, curso, escola, ano_conclusao, concluida FROM pessoa_formacao WHERE pessoa_id IN ($em) ORDER BY formacao_id", $registros),
            'vinculos' => $this->banco->linhas("SELECT t.nome AS tipo, v.escola, v.equipe, v.inicio, v.fim, v.origem FROM pessoa_vinculo v JOIN tipo_vinculo t USING (tipo_vinculo_id) WHERE v.pessoa_id IN ($em) ORDER BY v.vinculo_id", $registros),
            'areas' => $this->banco->coluna("SELECT DISTINCT nome FROM pessoa_area JOIN area_atuacao USING (area_id) WHERE pessoa_id IN ($em) ORDER BY nome", $registros),
            'historico' => array_map(static fn(array $h) => [
                'historico_id' => (int) $h['historico_id'], 'da_pessoa' => (bool) $h['da_pessoa'], 'pode_corrigir' => !$h['da_pessoa'] && HistoricoRh::pode($leitor, (string) $h['programa_id'], $h['evento_codigo']), 'evento' => NomeEvento::de($h, $h['evento_texto'] ?? $h['evento_codigo']),
                'apontamento' => $h['apontamento_id'] === null ? null : ['apontamento_id' => (int) $h['apontamento_id'], 'texto' => $h['texto'], 'quando' => $h['quando']],
            ] + array_diff_key($h, ['apontamento_id' => 0, 'texto' => 0, 'quando' => 0, 'titulo' => 0, 'nome' => 0, 'evento_texto' => 0, 'programa_id' => 0]), $this->banco->linhas(
                "SELECT h.historico_id, h.da_pessoa, h.ano, h.dia, h.evento_id AS evento_codigo, e.titulo, e.nome, h.evento_texto, a.programa_id, a.atividade_catalogo_id, a.nome AS atividade, h.atividade_texto, h.certeza, h.resultado, p.apontamento_id, p.texto, p.criado_em AS quando FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id)
                 LEFT JOIN evento e ON e.evento_id = h.evento_id LEFT JOIN voluntario_historico c ON c.substitui_id = h.historico_id
                 LEFT JOIN voluntario_historico_apontamento p ON p.historico_id = h.historico_id AND p.respondido_em IS NULL
                 WHERE c.historico_id IS NULL AND h.tipo = 'fato' AND h.pessoa_id IN ($em) ORDER BY h.ano DESC, h.dia, h.historico_id",
                $registros
            )),
            'faltas' => $this->perfil->faltas($registros[0], $c['programa_id'], [$this->parte]),
            'corrigir' => array_merge(...array_map(static fn(array $k) => array_combine(array_map(static fn($campo) => "{$k['codigo']}.$campo", array_keys($k['corrigir'])), $k['corrigir']), $this->perfil->todos($registros[0], $c['programa_id'], [$this->parte]))),
            'motivacao' => $this->banco->valor('SELECT motivacao FROM voluntario_cadastro WHERE cadastro_id = ?', [$item['cadastro_id']]),
            'nome_mudou' => $this->banco->linha("SELECT nome_antes AS antes, nome_depois AS depois, criado_em AS quando FROM pessoa_nome_mudanca WHERE decidido_em IS NULL AND pessoa_id IN ($em) ORDER BY mudanca_id LIMIT 1", $registros),
            'identidade' => !$item['identidade_conferida'] ? null : $this->banco->linha(
                "SELECT p.identidade_meio AS meio, p.identidade_conferida_em AS em, u.username AS por FROM pessoa p LEFT JOIN user u ON u.user_id = p.identidade_conferida_por
                 WHERE p.pessoa_id IN ($em) AND p.identidade_conferida_em IS NOT NULL ORDER BY p.identidade_conferida_em DESC LIMIT 1",
                $registros
            ),
            'respostas' => null, // The screens still read it.
            'relacao' => $this->relacoes->ler($registros[0], $c['programa_id']),
            'comites' => $this->ficha->comitesEm($registros[0], $c['programa_id'], $this->relogio->now()->format('Y-m-d')),
            'mudancas' => $this->banco->linhas(
                'SELECT m.de, m.para, m.origem, m.motivo, m.mensagem, u.username AS quem, m.criado_em AS quando FROM voluntario_cadastro_mudanca m LEFT JOIN user u ON u.user_id = m.autor_id WHERE m.cadastro_id = ? ORDER BY m.mudanca_id',
                [$item['cadastro_id']]
            ),
            'duplicatas' => $this->duplicatas->pendentes($leitor, $registros[0], $alcance),
        ] + $item;
    }

    /** Asks the person for something. They get an e-mail saying that there is news, and read the message on their page. */
    public function pedirInformacao(int $cadastroId, string $mensagem, User $autor, ?string $motivo = null): void
    {
        $this->decidir($cadastroId, EstadoCadastro::FALTA_INFORMACAO, $motivo, self::texto($mensagem, 1000, 'a mensagem para a pessoa'), $autor);
    }

    /**
     * Approves, and gives the rank.
     *
     * @param int|null $cargoId needed unless the person already has a rank in the program. HR of a regional chooses none: it is the one their education suggests
     * @param bool     $semCpf  HR accepts that there is no CPF (a foreigner)
     * @throws Recusado EM_USO: HR checked that the CPF they typed is somebody else's. VALOR_INVALIDO: no rank, or no CPF without $semCpf.
     *                  For HR of a regional: SEM_PERMISSAO with a rank; ESTADO when only the program's HR may decide it, or there is no education on file
     */
    public function aprovar(int $cadastroId, ?int $cargoId, User $autor, bool $semCpf = false, ?string $motivo = null): void
    {
        $this->banco->transacao(function () use ($cadastroId, $cargoId, $autor, $semCpf, $motivo): void {
            $c = $this->cadastro($cadastroId, $autor, Permission::VOLUNTARIO_APPROVE);
            $registros = $this->pessoas->travar((int) $c['pessoa_id']);
            $pessoaId = $registros[0];
            $cpf = $this->estadoDoCpf($registros);
            if ($cpf === 'em_conflito') {
                throw new Recusado(Recusado::EM_USO, 'O CPF informado já foi conferido com outra pessoa. Resolva antes: ou são a mesma pessoa, ou o número está errado.');
            }
            // "de_novo": they were asked, and this does not wait for the answer.
            if (!in_array($cpf, ['informado', 'de_novo'], true) && !$semCpf) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Este cadastro não tem CPF. Peça à pessoa, ou confirme que ela não tem.');
            }
            $hoje = $this->relogio->now()->format('Y-m-d');
            $atual = $this->ficha->cargoEm($pessoaId, $c['programa_id'], $hoje);
            if (!$this->decideTudo($c['programa_id'], $autor)) {
                $cargoId = $this->cargoDoRegional($c['programa_id'], $registros, $cargoId, $atual !== null);
            }
            if ($cargoId === null && $atual === null) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha o cargo.');
            }
            $this->decidir($cadastroId, EstadoCadastro::APROVADO, $motivo, null, $autor);
            if ($cargoId !== null && $cargoId !== (int) ($atual['cargo_id'] ?? 0)) {
                $this->conferirCargo($cargoId, $c['programa_id']);
                $this->ficha->darCargo($pessoaId, $cargoId, $hoje, 'Cadastro de voluntário aprovado.', $autor->getUserId());
            }
        });
    }

    /**
     * The rank somebody gets when HR of a regional approves them; null: they keep the one they have.
     *
     * @param int[] $registros as Pessoas::registros() gives them
     */
    private function cargoDoRegional(string $programaId, array $registros, ?int $pedido, bool $temCargo): ?int
    {
        if ($pedido !== null) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'O cargo é escolhido pelo RH do programa principal.');
        }
        if ($temCargo) {
            return null;
        }
        $item = $this->itemDe($programaId, $registros);
        if ($item['cargo_da_planilha']) {
            throw new Recusado(Recusado::ESTADO, "O cargo desta pessoa é decidido pelo RH da {$this->nomeDo($programaId)}, que também aprova o cadastro dela.");
        }
        return $item['cargo_sugerido'] === null
            ? throw new Recusado(Recusado::ESTADO, 'Falta a formação desta pessoa, que diz com qual cargo ela começa. Peça a ela antes de aprovar.')
            : (int) $item['cargo_sugerido']['cargo_id'];
    }

    private function nomeDo(string $programaId): string
    {
        return (string) $this->banco->valor('SELECT nome FROM programa WHERE programa_id = ?', [$programaId]);
    }

    /** @param string $mensagem what the person reads */
    public function recusar(int $cadastroId, string $motivo, string $mensagem, User $autor): void
    {
        $this->decidir($cadastroId, EstadoCadastro::RECUSADO, self::texto($motivo, 500, 'o motivo'), self::texto($mensagem, 1000, 'a mensagem para a pessoa'), $autor);
    }

    /** Back to em_analise: a refusal or an approval was a mistake, or things changed. The person gets no e-mail. Only for decideTudo(). */
    public function reabrir(int $cadastroId, string $motivo, User $autor): void
    {
        $c = $this->cadastro($cadastroId, $autor, Permission::VOLUNTARIO_APPROVE);
        $this->exigir($autor, Permission::VOLUNTARIO_APPROVE, $c['programa_id']);
        if (!in_array($c['estado'], [EstadoCadastro::APROVADO->value, EstadoCadastro::RECUSADO->value], true)) {
            throw new Recusado(Recusado::ESTADO, 'Só dá para reabrir um cadastro aprovado ou recusado.');
        }
        $this->registroCadastro->mudar($cadastroId, EstadoCadastro::EM_ANALISE, 'rh', self::texto($motivo, 500, 'o motivo'), null, $autor->getUserId());
    }

    /**
     * Approved people with the first rank of a student who say they have
     * graduated. Nothing is promoted by itself.
     *
     * @return Pagina each item is like listar()'s, and has "sugerido" (cargo_id, codigo, nome)
     */
    public function promocoesSugeridas(string $programaId, User $leitor, int $pagina = 1): Pagina
    {
        $programaId = $this->programas->doCadastro($programaId);
        $this->exigir($leitor, Permission::VOLUNTARIO_MANAGE, $programaId);
        $sugerido = $this->ficha->cargoSugerido($programaId, true);
        if ($sugerido === null) {
            return new Pagina([], 0, 1);
        }
        $cargo = $this->cargo($sugerido);
        $p = $this->pagina($programaId, "estado = 'aprovado' AND formado = 1 AND cargo_inicial_para = 'estudante' AND cargo_id <> ?", [$sugerido], 'nome, cadastro_id', $pagina);
        return new Pagina(array_map(static fn(array $i) => $i + ['sugerido' => $cargo], $p->itens), $p->total, $p->pagina);
    }

    /** Another rank, from today. Only for decideTudo(). */
    public function promover(int $pessoaId, int $cargoId, string $motivo, User $autor): void
    {
        $programaId = (string) $this->banco->valor('SELECT programa_id FROM cargo WHERE cargo_id = ?', [$cargoId]);
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $this->exigir($autor, Permission::VOLUNTARIO_APPROVE, $programaId === '' ? null : $this->programas->doCadastro($programaId));
        $this->conferirCargo($cargoId, $programaId);
        $this->ficha->darCargo($this->pessoas->sobrevivente($pessoaId), $cargoId, $this->relogio->now()->format('Y-m-d'), $motivo, $autor->getUserId());
    }

    /**
     * The person changed their name after their identity was checked. The
     * check stays until HR says, here, whether it still holds. Needs
     * voluntario.approve.
     *
     * @param bool $manterConferida false: somebody has to check the identity again
     * @throws Recusado SEM_PERMISSAO; ESTADO when there is no change waiting
     */
    public function conferirNome(int $pessoaId, bool $manterConferida, User $autor): void
    {
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $this->banco->transacao(function () use ($pessoaId, $manterConferida, $autor): void {
            $registros = $this->pessoas->travar($pessoaId);
            if ($this->banco->executar(
                'UPDATE pessoa_nome_mudanca SET decidido_em = ?, autor_id = ? WHERE decidido_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ')',
                [$this->relogio->now()->format('Y-m-d H:i:s'), $autor->getUserId(), ...$registros]
            ) === 0) {
                throw new Recusado(Recusado::ESTADO, 'Não há mudança de nome para conferir. Recarregue a página.');
            }
            if (!$manterConferida) {
                $this->registro->pessoa($pessoaId, Quem::usuario($autor->getUserId()), fn() => $this->cpf->desfazerConferencia($pessoaId));
            }
        });
    }

    /** A decision the person is told about. */
    private function decidir(int $cadastroId, EstadoCadastro $para, ?string $motivo, ?string $mensagem, User $autor): void
    {
        $c = $this->cadastro($cadastroId, $autor, Permission::VOLUNTARIO_APPROVE);
        $motivo = trim((string) $motivo) === '' ? null : self::texto((string) $motivo, 500, 'o motivo');
        $this->banco->transacao(function () use ($c, $para, $motivo, $mensagem, $autor): void {
            $mudanca = $this->registroCadastro->mudar((int) $c['cadastro_id'], $para, 'rh', $motivo, $mensagem, $autor->getUserId());
            $this->fila->colocar("cadastro:$mudanca", Modelos::CADASTRO, $c['programa_id'], $this->pessoas->sobrevivente((int) $c['pessoa_id']));
        });
    }

    /**
     * What the list says in "cpf" about one person, without reading the list:
     * HR approves many people in one request.
     *
     * @param int[] $registros as Pessoas::registros() gives them
     */
    private function estadoDoCpf(array $registros): string
    {
        return (string) $this->banco->valor(
            $this->donoComPares($registros) . ', ' . self::CPF_DE . ' SELECT ' . self::CPF_ESTADO . ' FROM ditos s LEFT JOIN cpfs ON cpfs.raiz = s.raiz LEFT JOIN pares ON pares.raiz = s.raiz WHERE s.lugar = 1 AND s.raiz = ?',
            [$registros[0]]
        );
    }

    /** @param int[] $registros as Pessoas::registros() gives them */
    private function itemDe(string $programaId, array $registros): array
    {
        [$com, $valores] = $this->lista($programaId, $this->donoComPares($registros), null, $registros);
        $linhas = $this->banco->linhas("$com SELECT * FROM lista WHERE pessoa_id = ?", [...$valores, $registros[0]]);
        return $this->itens($programaId, $linhas)[0] ?? throw new Recusado(Recusado::NAO_EXISTE, 'Cadastro não encontrado.');
    }

    /**
     * The start of a query about one person: them, and whoever may be the
     * same person as them, because a pair counts only with both in it.
     *
     * @param int[] $registros as Pessoas::registros() gives them
     */
    private function donoComPares(array $registros): string
    {
        $em = Banco::marcas($registros);
        $pares = $this->banco->linhas("SELECT pessoa_a_id, pessoa_b_id FROM pessoa_duplicata WHERE decisao IS NULL AND (pessoa_a_id IN ($em) OR pessoa_b_id IN ($em))", [...$registros, ...$registros]);
        $outras = array_diff(array_merge(...array_map(array_values(...), $pares)), $registros);
        return Pessoas::donoDe([$registros[0], ...array_map(fn(int|string $id) => $this->pessoas->sobrevivente((int) $id), $outras)]);
    }

    /**
     * A page of the registrations of a program, or of the people a regional reaches.
     *
     * @param string $onde over the columns of "lista" below; written here, never by a visitor
     */
    private function pagina(string $programaId, string $onde, array $valores, string $ordem, int $pagina): Pagina
    {
        $pagina = max(1, $pagina);
        $guarda = $this->programas->doCadastro($programaId);
        [$com, $daLista] = $this->lista($guarda, Pessoas::DONO, $programaId === $guarda ? null : $programaId);
        $programaId = $guarda;
        $valores = [...$daLista, ...$valores];
        $total = (int) $this->banco->valor("$com SELECT COUNT(*) FROM lista WHERE $onde", $valores);
        $linhas = $this->banco->linhas("$com SELECT * FROM lista WHERE $onde ORDER BY $ordem LIMIT " . Pagina::POR_PAGINA . ' OFFSET ' . ($pagina - 1) * Pagina::POR_PAGINA, $valores);
        return new Pagina($this->itens($programaId, $linhas), $total, $pagina);
    }

    /**
     * "lista": the registrations of a program, one for each person, with
     * everything worked out by MySQL. One query however many people there are.
     *
     * @param string      $dono      Pessoas::DONO, or donoComPares() for one person
     * @param string|null $regional  only the people this program under it reaches; null: everybody
     * @param int[]|null  $registros the records of the one person it is about, to look for the ties of nobody else
     * @return array{0: string, 1: list<mixed>} the start of a query, and its values
     */
    private function lista(string $programaId, string $dono, ?string $regional = null, ?array $registros = null): array
    {
        [$ligadas, $daLigacao] = $this->ligadas($regional === null ? array_slice($this->programas->familia($programaId), 1) : [$regional, ...$this->cadastros->programasAbaixo($regional)], $registros);
        // Of the people of a regional, HR there has to look at this too, since it decides no rank.
        $cargoDeFora = $regional === null ? '0' : '(k.cargo_id IS NULL AND v.cargo_sugerido_id IS NOT NULL)';
        $hoje = $this->relogio->now()->format('Y-m-d');
        $programas = $this->cadastros->programaEAcima($programaId);
        $marcas = Banco::marcas($programas);
        $formado = FichaPessoa::formadoSql((int) substr($hoje, 0, 4));
        // Is there a first rank to suggest to who has a degree, and to who does not?
        [$semCargo, $semCargoFormado] = array_map(fn(bool $f) => (int) ($this->ficha->cargoSugerido($programaId, $f) === null), [false, true]);
        return [$dono . ", ligadas AS ($ligadas), vale AS (
                SELECT c.*, d.raiz, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY " . RegistroCadastro::ORDEM . ") AS lugar
                FROM voluntario_cadastro c JOIN dono d USING (pessoa_id) WHERE c.programa_id = ? AND c.estado <> 'rascunho'
            ), cargos AS (
                " . FichaPessoa::cargosSql($marcas) . "
            ), " . self::CPF_DE . ", conferidas AS (
                SELECT DISTINCT d.raiz FROM pessoa_documento o JOIN dono d USING (pessoa_id) WHERE o.conferido = 1
            ), formados AS (
                SELECT d.raiz, $formado AS formado FROM pessoa_formacao f JOIN dono d USING (pessoa_id) GROUP BY d.raiz
            ), nomes AS (
                SELECT DISTINCT d.raiz FROM pessoa_nome_mudanca n JOIN dono d USING (pessoa_id) WHERE n.decidido_em IS NULL
            ), erros AS (
                SELECT d.raiz, COUNT(*) AS quantos FROM voluntario_historico_apontamento a JOIN voluntario_historico h USING (historico_id) JOIN dono d USING (pessoa_id) LEFT JOIN voluntario_historico c ON c.substitui_id = h.historico_id
                WHERE a.respondido_em IS NULL AND c.historico_id IS NULL GROUP BY d.raiz
            ), telefones AS (
                SELECT d.raiz, p.telefone, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY p.pessoa_id = d.raiz DESC, p.pessoa_id) AS lugar FROM pessoa p JOIN dono d USING (pessoa_id) WHERE p.telefone IS NOT NULL
            ), entregas AS (
                SELECT d.raiz, q.erro, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY q.email_fila_id DESC) AS lugar FROM voluntario_email q JOIN dono d USING (pessoa_id)
                WHERE q.email_id IS NULL AND q.pendente_id IS NULL AND (q.estado = 'enviado' OR q.erro = 'endereco_recusado')
            ), enderecos AS (
                SELECT DISTINCT d.raiz FROM pessoa_email m JOIN dono d USING (pessoa_id)
            ), relacoes AS (
                " . RelacoesEquipe::sql() . "
            ), lista AS (
                SELECT v.cadastro_id, v.raiz AS pessoa_id, p.nome, p.apelido, v.estado, v.origem, v.enviado_em,
                    " . self::CPF_ESTADO . " AS cpf,
                    conferidas.raiz IS NOT NULL AS identidade_conferida, k.cargo_id, k.codigo AS cargo_codigo, k.nome AS cargo_nome, k.ordem AS cargo_ordem, k.inicial_para AS cargo_inicial_para, v.cargo_sugerido_id,
                    formados.formado, COALESCE(pares.quantos, 0) AS duplicatas,
                    e.relacao_id, e.tem_vinculo AS relacao_tem_vinculo, e.texto AS relacao_texto, e.resultado AS relacao_resultado, e.aguarda AS relacao_aguarda,
                    (v.enviado_em IS NULL) + (" . self::CPF_ESTADO . " NOT IN ('informado', 'de_novo')) + (COALESCE(pares.quantos, 0) > 0) + (nomes.raiz IS NOT NULL) + COALESCE(e.aguarda, 0)
                        + (k.cargo_id IS NULL AND v.cargo_sugerido_id IS NULL AND CASE formados.formado WHEN 1 THEN $semCargoFormado WHEN 0 THEN $semCargo ELSE 1 END) + $cargoDeFora AS a_conferir,
                    k.cargo_id IS NULL AND v.cargo_sugerido_id IS NOT NULL AS cargo_da_planilha,
                    k.cargo_id IS NULL AND v.cargo_sugerido_id IS NOT NULL AND v.estado = 'em_analise' AND v.enviado_em IS NOT NULL AND ligadas.raiz IS NOT NULL AS espera_cargo,
                    nomes.raiz IS NOT NULL AS nome_mudou, COALESCE(erros.quantos, 0) AS apontamentos,
                    COALESCE(" . Telefone::certoSql('t.telefone') . ", 0) = 0 AS telefone_errado, enderecos.raiz IS NULL OR COALESCE(n.erro, '') = 'endereco_recusado' AS email_errado
                FROM vale v JOIN pessoa p ON p.pessoa_id = v.raiz LEFT JOIN cargos k ON k.raiz = v.raiz AND k.lugar = 1 LEFT JOIN cpfs ON cpfs.raiz = v.raiz LEFT JOIN ditos s ON s.raiz = v.raiz AND s.lugar = 1
                    LEFT JOIN conferidas ON conferidas.raiz = v.raiz LEFT JOIN pares ON pares.raiz = v.raiz LEFT JOIN formados ON formados.raiz = v.raiz
                    LEFT JOIN relacoes e ON e.raiz = v.raiz AND e.lugar = 1 LEFT JOIN nomes ON nomes.raiz = v.raiz LEFT JOIN erros ON erros.raiz = v.raiz
                    LEFT JOIN telefones t ON t.raiz = v.raiz AND t.lugar = 1 LEFT JOIN entregas n ON n.raiz = v.raiz AND n.lugar = 1 LEFT JOIN enderecos ON enderecos.raiz = v.raiz
                    LEFT JOIN ligadas ON ligadas.raiz = v.raiz
                WHERE v.lugar = 1" . ($regional === null ? '' : ' AND ligadas.raiz IS NOT NULL') . "
            )", [...$daLigacao, $programaId, ...$programas, $hoje, $hoje, $programaId]];
    }

    /**
     * The people with a tie to one of these programs, as a query that gives "raiz". To put after "dono".
     *
     * @param string[]|null $programas null, or none: nobody
     * @param int[]|null    $registros
     * @return array{0: string, 1: list<mixed>} the query and its values
     */
    private function ligadas(?array $programas, ?array $registros = null): array
    {
        if ($programas === null || $programas === []) {
            return ['SELECT NULL AS raiz', []];
        }
        [$sql, $valores] = AcessoPessoa::ligadas($programas, $registros);
        return ["SELECT DISTINCT d.raiz FROM ($sql) t JOIN dono d USING (pessoa_id)", $valores];
    }

    /** The rows of "lista", as listar() gives them. */
    private function itens(string $programaId, array $linhas): array
    {
        $sugestoes = [];
        $sugerir = function (?int $id) use (&$sugestoes): ?array {
            return $id === null ? null : $sugestoes[$id] ??= $this->cargo($id);
        };
        $inicial = [];
        foreach (array_unique(array_filter(array_column($linhas, 'formado'), static fn(mixed $f) => $f !== null)) as $f) {
            $inicial[(int) $f] = $this->ficha->cargoSugerido($programaId, (bool) $f);
        }
        return array_map(static fn(array $l) => [
            'cadastro_id' => (int) $l['cadastro_id'], 'pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'apelido' => $l['apelido'], 'estado' => $l['estado'], 'origem' => $l['origem'],
            'enviado_em' => $l['enviado_em'], 'cpf' => $l['cpf'], 'identidade_conferida' => (bool) $l['identidade_conferida'],
            'cargo' => $l['cargo_id'] === null ? null : ['codigo' => $l['cargo_codigo'], 'nome' => $l['cargo_nome']],
            'cargo_sugerido' => $sugerir($l['cargo_id'] === null && $l['cargo_sugerido_id'] !== null ? (int) $l['cargo_sugerido_id'] : ($l['formado'] === null ? null : $inicial[(int) $l['formado']])),
            'formado' => $l['formado'] === null ? null : (bool) $l['formado'], 'duplicatas' => (int) $l['duplicatas'],
            'cargo_da_planilha' => (bool) $l['cargo_da_planilha'], 'espera_cargo' => (bool) $l['espera_cargo'],
            'nome_mudou' => (bool) $l['nome_mudou'], 'apontamentos' => (int) $l['apontamentos'], 'a_conferir' => (int) $l['a_conferir'],
            'relacao' => $l['relacao_id'] === null ? null : [
                'relacao_id' => (int) $l['relacao_id'], 'tem_vinculo' => RelacoesEquipe::escolha($l['relacao_tem_vinculo']), 'texto' => $l['relacao_texto'], 'aguarda' => (bool) $l['relacao_aguarda'], 'resultado' => $l['relacao_resultado'],
            ],
        ], $linhas);
    }

    /** The row, once this user may do this with it. The same words when it does not exist. */
    private function cadastro(int $cadastroId, User $usuario, Permission $permissao): array
    {
        $c = $this->banco->linha("SELECT * FROM voluntario_cadastro WHERE cadastro_id = ? AND estado <> 'rascunho'", [$cadastroId]);
        if ($c === null || !$this->acesso->pode($usuario, $permissao, (int) $c['pessoa_id'], $this->programas->familia($c['programa_id']))) {
            throw self::semAcesso();
        }
        if ($permissao === Permission::VOLUNTARIO_APPROVE && (int) $this->registroCadastro->vale($c['programa_id'], (int) $c['pessoa_id'])['cadastro_id'] !== $cadastroId) {
            throw new Recusado(Recusado::ESTADO, 'Este cadastro foi unido a outro da mesma pessoa, e vale o outro. Recarregue a lista.');
        }
        return $c;
    }

    private function exigir(User $usuario, Permission $permissao, ?string $programaId): void
    {
        if ((string) $programaId === '' || !Authorization::can($usuario, $permissao, ScopeNode::programa($programaId))) {
            throw self::semAcesso();
        }
    }

    private static function semAcesso(): Recusado
    {
        return new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a estes cadastros, ou eles não existem.');
    }

    private function conferirCargo(int $cargoId, string $programaId): void
    {
        $cargo = $this->banco->linha('SELECT programa_id, ativo FROM cargo WHERE cargo_id = ?', [$cargoId]);
        if ($cargo === null || !$cargo['ativo'] || !in_array($cargo['programa_id'], $this->cadastros->programaEAcima($programaId), true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Este cargo não é deste programa.');
        }
    }

    private function cargo(int $cargoId): array
    {
        return $this->banco->linha('SELECT cargo_id, codigo, nome FROM cargo WHERE cargo_id = ?', [$cargoId]);
    }

    private static function texto(string $texto, int $maximo, string $oQue): string
    {
        $texto = trim($texto);
        if ($texto === '' || mb_strlen($texto) > $maximo) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Escreva $oQue, com até $maximo caracteres.");
        }
        return $texto;
    }

    private static function filtroInvalido(): Recusado
    {
        return new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
    }
}
