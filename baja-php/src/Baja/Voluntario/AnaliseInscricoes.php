<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Email\EstadoServico;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * HR and the sign-ups of a campaign (BAJAAPP-119): who signed up, how many
 * people there are for each day, and how the invitations are going. Only to
 * read. The person's side is Inscricoes.
 *
 * Every function needs voluntario.read on the campaign's program, and
 * contatos() voluntario.manage: a file leaves the system. The
 * states of the rounds here are the INTERNAL ones: never for the person's page.
 *
 * Joined records are one person, and count once. A sign-up nobody sent yet
 * is only counted, in resumo(): it is not HR's to read.
 */
final class AnaliseInscricoes
{
    /** What listar() can be sorted by: see Ordem. The words are columns of "filtrada". Who has nothing there is at the end both ways. */
    public const ORDENS = [
        'nome' => 'nome {sentido}', 'enviada' => 'enviada_em IS NULL, enviada_em {sentido}',
        // As in totais(): the ranks, then Comitê.
        'papel' => 'comite = 0 AND cargo_codigo IS NULL, comite {sentido}, IF(comite, 0, cargo_ordem) {sentido}',
        'cadastro' => "cadastro IS NULL, FIELD(cadastro, 'em_analise', 'falta_informacao', 'aprovado', 'recusado') {sentido}",
    ];

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private AcessoPessoa $acesso, private Cadastros $cadastros, private Programas $programas, private Fila $fila, private EstadoServico $estadoEmails, private SigilosasPorLugar $sigilosas)
    {
    }

    /**
     * Every campaign of the program and of those under it, the newest first.
     *
     * @return list<array{campanha_id: int, programa_id: string, codigo: string, nome: string, estado: string, abre_em: ?string, fecha_em: ?string, publico: string, publico_rotulo: string}> publico: see Publico
     */
    public function campanhas(string $programaId, User $leitor): array
    {
        $this->exigir($leitor, $programaId);
        $programas = array_values(array_unique([$programaId, ...$this->cadastros->programasAbaixo($programaId)]));
        return array_map(static fn(array $c) => ['campanha_id' => (int) $c['campanha_id']] + $c + ['publico_rotulo' => Publico::from($c['publico'])->rotulo()], $this->banco->linhas(
            'SELECT campanha_id, programa_id, codigo, nome, estado, abre_em, fecha_em, publico FROM voluntario_campanha WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY campanha_id DESC',
            $programas
        ));
    }

    /**
     * By name, or as they chose.
     *
     * @param array{estado?: string, texto?: string, papel?: string, cargo?: string, cadastro?: string, rodada?: string, candidatura?: string, dia?: string, fora_do_publico?: string} $filtros
     *        estado: "enviada" or "cancelada"; texto: part of a name, nickname or e-mail; cadastro: see EstadoCadastro, or "sem";
     *        papel: what they are at the event (Papel): "comite", the code of a rank, or "sem"; cargo: their rank, also of who is Comitê: code, or "sem";
     *        fora_do_publico: "sim";
     *        rodada: code; candidatura: see EstadoCandidatura; dia: AAAA-MM-DD, people who can work at some time of that day.
     *        The last three are about the same round. Without "candidatura", who left the round does not count for them
     * @param string $ordem one of ORDENS, with "-" before it for the other way round. Two that are equal go by name
     * @return Pagina each item: inscricao_id, pessoa_id, nome, apelido, estado, origem, enviada_em (null: only an import put them here), cadastro (state, or null),
     *         fora_do_publico (bool: they signed up, and by their education today the campaign is not for them. HR did not let them in either. They stay until HR decides),
     *         papel (codigo and nome, or null: what they are at the event, see Papel. Comitê if they are in one of their rounds; with the filter "rodada", in that one),
     *         cargo (codigo and nome, or null: their rank today), rodadas (candidatura_id, codigo, nome, estado, falta_publicar: the person cannot read this state yet, papel: in that round; disponibilidade: inicio, fim, nota; preferencias: names, the favourite first)
     */
    public function listar(int $campanhaId, array $filtros, User $leitor, int $pagina = 1, string $ordem = ''): Pagina
    {
        $porOrdem = Ordem::sql(self::ORDENS, $ordem, 'nome');
        [$lista, $valores] = $this->filtrar($this->campanha($campanhaId, $leitor), $filtros);
        $pagina = max(1, $pagina);
        $total = (int) $this->banco->valor("$lista SELECT COUNT(*) FROM filtrada", $valores);
        $linhas = $this->banco->linhas("$lista SELECT * FROM filtrada ORDER BY $porOrdem, nome, inscricao_id LIMIT " . Pagina::POR_PAGINA . ' OFFSET ' . ($pagina - 1) * Pagina::POR_PAGINA, $valores);
        $cargos = array_map(static fn(array $l) => $l['cargo_codigo'] === null ? null : ['codigo' => $l['cargo_codigo'], 'nome' => $l['cargo_nome']], array_column($linhas, null, 'pessoa_id'));
        $rodadas = $this->rodadas($campanhaId, $cargos);
        return new Pagina(array_map(static fn(array $l) => [
            'inscricao_id' => (int) $l['inscricao_id'], 'pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'apelido' => $l['apelido'], 'estado' => $l['estado'], 'origem' => $l['origem'], 'enviada_em' => $l['enviada_em'],
            'cadastro' => $l['cadastro'], 'fora_do_publico' => (bool) $l['fora_do_publico'], 'papel' => Papel::de((bool) $l['comite'], $cargos[$l['pessoa_id']]), 'cargo' => $cargos[$l['pessoa_id']],
            'rodadas' => $rodadas[$l['pessoa_id']] ?? [],
        ], $linhas), $total, $pagina);
    }

    /**
     * How to reach everybody in that list, of all its pages, for a
     * spreadsheet. Who read whose contact is written down, one line for each
     * person (AcessoPessoa).
     *
     * @param array<string, string> $filtros   as in listar()
     * @param string                $finalidade why, up to 120 characters
     * @return array<int, array{email: ?string, telefone: ?string}> person => the address we write to, and their phone
     */
    public function contatos(int $campanhaId, array $filtros, User $leitor, string $finalidade): array
    {
        [$lista, $valores] = $this->filtrar($this->campanha($campanhaId, $leitor, Permission::VOLUNTARIO_MANAGE), $filtros);
        return $this->banco->transacao(function () use ($lista, $valores, $leitor, $finalidade): array {
            $contatos = [];
            // The same choices as Pessoas::emailPrincipal() and dados(), for many people at once.
            foreach ($this->banco->linhas(
                "$lista, emails AS (
                    SELECT d.raiz, e.email, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY e.principal DESC, e.pessoa_id = d.raiz DESC, e.email_id) AS lugar FROM pessoa_email e JOIN dono d USING (pessoa_id)
                 ), telefones AS (
                    SELECT d.raiz, p.telefone, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY p.pessoa_id = d.raiz DESC, p.pessoa_id) AS lugar FROM pessoa p JOIN dono d USING (pessoa_id) WHERE p.telefone IS NOT NULL
                 ) SELECT f.pessoa_id, e.email, t.telefone FROM filtrada f LEFT JOIN emails e ON e.raiz = f.pessoa_id AND e.lugar = 1 LEFT JOIN telefones t ON t.raiz = f.pessoa_id AND t.lugar = 1 ORDER BY f.nome, f.inscricao_id",
                $valores
            ) as $l) {
                $contatos[(int) $l['pessoa_id']] = ['email' => $l['email'], 'telefone' => $l['telefone']];
            }
            $this->acesso->registrarLeituras(array_keys($contatos), 'contato', $finalidade, $leitor);
            return $contatos;
        });
    }

    /**
     * Where one person signed up, in this program and those under it, the
     * newest campaign first. What they never sent is not here.
     *
     * @return list<array{inscricao_id: int, campanha_id: int, nome: string, estado: string, enviada_em: ?string, tem_sigilosas: bool, rodadas: list<array{candidatura_id: int, codigo: string, nome: string, estado: string, falta_publicar: bool}>}>
     *         nome: of the campaign; tem_sigilosas: it has sensitive answers that may be read, because the person has a place (SigilosasPorLugar). To read them: Envios::lerSigilosasDaInscricao()
     */
    public function daPessoa(int $pessoaId, string $programaId, User $leitor): array
    {
        $this->exigir($leitor, $programaId);
        $registros = $this->pessoas->registros($pessoaId);
        $programas = array_values(array_unique([$programaId, ...$this->cadastros->programasAbaixo($programaId)]));
        $inscricoes = [];
        $linhas = $this->banco->linhas(
            "SELECT i.inscricao_id, i.campanha_id, i.estado, i.enviada_em, c.nome, k.candidatura_id, k.estado AS da_rodada, r.codigo, r.nome AS rodada, r.fim, r.resultado_publicado_em,
                (SELECT GROUP_CONCAT(e.envio_id) FROM voluntario_envio e WHERE e.inscricao_id = i.inscricao_id AND e.estado = 'enviado' AND EXISTS (SELECT 1 FROM voluntario_resposta_sigilosa s WHERE s.envio_id = e.envio_id)) AS com_sigilosas
             FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) LEFT JOIN voluntario_candidatura k USING (inscricao_id) LEFT JOIN voluntario_rodada r ON r.rodada_id = k.rodada_id
             WHERE i.estado <> 'rascunho' AND i.pessoa_id IN (" . Banco::marcas($registros) . ') AND c.programa_id IN (' . Banco::marcas($programas) . ') ORDER BY c.campanha_id DESC, i.inscricao_id, r.ordem, r.rodada_id',
            [...$registros, ...$programas]
        );
        $ids = static fn(array $l): array => $l['com_sigilosas'] === null ? [] : array_map(intval(...), explode(',', $l['com_sigilosas']));
        $visiveis = $this->sigilosas->visiveis(array_values(array_unique(array_merge([], ...array_map($ids, $linhas)))));
        foreach ($linhas as $l) {
            $id = (int) $l['inscricao_id'];
            $inscricoes[$id] ??= [
                'inscricao_id' => $id, 'campanha_id' => (int) $l['campanha_id'], 'nome' => $l['nome'], 'estado' => $l['estado'], 'enviada_em' => $l['enviada_em'], 'tem_sigilosas' => array_intersect_key($visiveis, array_flip($ids($l))) !== [], 'rodadas' => [],
            ];
            if ($l['candidatura_id'] !== null) {
                $inscricoes[$id]['rodadas'][] = ['candidatura_id' => (int) $l['candidatura_id'], 'codigo' => $l['codigo'], 'nome' => $l['rodada'], 'estado' => $l['da_rodada'], 'falta_publicar' => $this->faltaPublicar($l, $l['da_rodada'])];
            }
        }
        return array_values($inscricoes);
    }

    /**
     * The people of a campaign that pass the filters of listar(), one row for
     * each: the start of a query, which ends in the table "filtrada".
     *
     * @return array{0: string, 1: list<mixed>} the start and its values
     */
    private function filtrar(array $c, array $filtros): array
    {
        $campanhaId = (int) $c['campanha_id'];
        [$onde, $valores, $naRodada, $daRodada] = [['1 = 1'], [], [], []];
        foreach ($filtros as $filtro => $valor) {
            if (!is_string($valor)) {
                throw self::filtroInvalido();
            }
            if (trim($valor) === '') {
                continue;
            }
            switch ($filtro) {
                case 'estado':
                    [$onde[], $valores[]] = ['estado = ?', in_array($valor, ['enviada', 'cancelada'], true) ? $valor : throw self::filtroInvalido()];
                    break;
                case 'texto':
                    [$onde[], $partes] = Pessoas::comTexto($valor);
                    $valores = [...$valores, ...$partes];
                    break;
                case 'papel':
                    $onde[] = match ($valor) { Papel::COMITE => 'comite = 1', 'sem' => 'comite = 0 AND cargo_codigo IS NULL', default => 'comite = 0 AND cargo_codigo = ?' };
                    $valores = [...$valores, ...(in_array($valor, [Papel::COMITE, 'sem'], true) ? [] : [$valor])];
                    break;
                case 'cargo':
                    $onde[] = $valor === 'sem' ? 'cargo_codigo IS NULL' : 'cargo_codigo = ?';
                    $valores = [...$valores, ...($valor === 'sem' ? [] : [$valor])];
                    break;
                case 'cadastro':
                    $onde[] = $valor === 'sem' ? 'cadastro IS NULL' : 'cadastro = ?';
                    $valores = [...$valores, ...($valor === 'sem' ? [] : [(EstadoCadastro::tryFrom($valor) ?? throw self::filtroInvalido())->value])];
                    break;
                case 'fora_do_publico':
                    $onde[] = $valor === 'sim' ? 'fora_do_publico = 1' : throw self::filtroInvalido();
                    break;
                case 'rodada':
                    [$naRodada[], $daRodada[]] = ['r.codigo = ?', $valor];
                    break;
                case 'candidatura':
                    [$naRodada[], $daRodada[]] = ['c.estado = ?', (EstadoCandidatura::tryFrom($valor) ?? throw self::filtroInvalido())->value];
                    break;
                case 'dia':
                    $naRodada[] = 'EXISTS (SELECT 1 FROM voluntario_disponibilidade q WHERE q.candidatura_id = c.candidatura_id AND q.inicio < ? + INTERVAL 1 DAY AND q.fim > ?)';
                    $dia = Datas::valida($valor) ? $valor : throw self::filtroInvalido();
                    $daRodada = [...$daRodada, $dia, $dia];
                    break;
                default:
                    throw self::filtroInvalido();
            }
        }
        if ($naRodada !== []) {
            if (!isset($filtros['candidatura']) || trim($filtros['candidatura']) === '') {
                $naRodada[] = "c.estado <> 'desistiu'";
            }
            $onde[] = 'EXISTS (SELECT 1 FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN voluntario_rodada r USING (rodada_id)
                       WHERE i.campanha_id = ? AND d.raiz = lista.pessoa_id AND ' . implode(' AND ', $naRodada) . ')';
            $valores = [...$valores, $campanhaId, ...$daRodada];
        }

        $programas = $this->cadastros->programaEAcima((string) $c['programa_id']);
        $hoje = $this->relogio->now()->format('Y-m-d');
        $soRodada = trim($filtros['rodada'] ?? '') === '' ? [] : [$filtros['rodada']];
        $com = Pessoas::DONO . ", minhas AS (
                SELECT i.*, d.raiz, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY i.estado = 'enviada' DESC, i.enviada_em DESC, i.pessoa_id = d.raiz DESC, i.inscricao_id) AS lugar
                FROM voluntario_inscricao i JOIN dono d USING (pessoa_id) WHERE i.campanha_id = ? AND i.estado <> 'rascunho'
            ), registros AS (
                SELECT d.raiz, k.estado, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY " . RegistroCadastro::ORDEM . ") AS lugar FROM voluntario_cadastro k JOIN dono d USING (pessoa_id) WHERE k.programa_id = ?
            ), cargos AS (
                " . FichaPessoa::cargosSql(Banco::marcas($programas)) . "
            ), comites AS (
                " . Papel::comiteSql('campanha_id') . "
            ), no_comite AS (
                SELECT DISTINCT d.raiz FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN voluntario_rodada r USING (rodada_id)
                JOIN comites x ON x.raiz = d.raiz AND x.rodada_id = r.rodada_id WHERE i.campanha_id = ?" . ($soRodada === [] ? '' : ' AND r.codigo = ?') . "
            ), publicos AS (
                SELECT d.raiz, " . Publicos::sql((int) substr($hoje, 0, 4)) . " AS publico FROM pessoa_formacao f JOIN dono d USING (pessoa_id) GROUP BY d.raiz
            ), lista AS (
                SELECT m.inscricao_id, m.raiz AS pessoa_id, p.nome, p.apelido, m.estado, m.origem, m.enviada_em, g.estado AS cadastro, k.codigo AS cargo_codigo, k.nome AS cargo_nome, k.ordem AS cargo_ordem, o.raiz IS NOT NULL AS comite,
                    m.estado = 'enviada' AND m.enviada_em IS NOT NULL AND COALESCE(u.publico <> ?, 0) AND NOT EXISTS (SELECT 1 FROM voluntario_campanha_excecao x JOIN dono d USING (pessoa_id) WHERE x.campanha_id = m.campanha_id AND d.raiz = m.raiz) AS fora_do_publico
                FROM minhas m JOIN pessoa p ON p.pessoa_id = m.raiz LEFT JOIN registros g ON g.raiz = m.raiz AND g.lugar = 1 LEFT JOIN cargos k ON k.raiz = m.raiz AND k.lugar = 1 LEFT JOIN no_comite o ON o.raiz = m.raiz LEFT JOIN publicos u ON u.raiz = m.raiz AND ? <> 'todos'
                WHERE m.lugar = 1
            ), filtrada AS (SELECT * FROM lista WHERE " . implode(' AND ', $onde) . ')';
        return [$com, [$campanhaId, $this->programas->doCadastro((string) $c['programa_id']), ...$programas, $hoje, $hoje, $campanhaId, $campanhaId, ...$soRodada, $c['publico'], $c['publico'], ...$valores]];
    }

    /**
     * How many people there are for each round, by day, by what they are at the event and by rank. Who left
     * or was refused does not count. A day counts whoever can work at some
     * time of it, even if only in the afternoon.
     *
     * @return list<array{rodada_id: int, codigo: string, nome: string, inicio: string, fim: string, pessoas: int, por_papel: list<array>, por_cargo: list<array>, dias: list<array{dia: string, pessoas: int, por_papel: list<array>, por_cargo: list<array>}>}>
     *         por_papel: codigo and nome (null: no rank yet) and pessoas, the lowest rank first, then Comitê (Papel), then who has no rank. One with nobody is left out. The one to show;
     *         por_cargo: the same by rank only, where who is Comitê counts by the rank they have
     */
    public function totais(int $campanhaId, User $leitor): array
    {
        $c = $this->campanha($campanhaId, $leitor);
        $programas = $this->cadastros->programaEAcima((string) $c['programa_id']);
        $hoje = $this->relogio->now()->format('Y-m-d');
        $linhas = $this->banco->linhas(
            Pessoas::DONO . ', cargos AS (' . FichaPessoa::cargosSql(Banco::marcas($programas)) . '), comites AS (' . Papel::comiteSql('campanha_id') . ")
             SELECT c.rodada_id, d.raiz, k.codigo, k.nome, x.raiz IS NOT NULL AS comite, q.inicio, q.fim FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             LEFT JOIN cargos k ON k.raiz = d.raiz AND k.lugar = 1 LEFT JOIN comites x ON x.raiz = d.raiz AND x.rodada_id = c.rodada_id LEFT JOIN voluntario_disponibilidade q USING (candidatura_id)
             WHERE i.campanha_id = ? AND i.estado = 'enviada' AND c.estado NOT IN ('desistiu', 'recusado') ORDER BY k.codigo IS NULL, k.ordem, k.codigo",
            [...$programas, $hoje, $hoje, $campanhaId, $campanhaId]
        );
        $porRodada = [];
        foreach ($linhas as $l) {
            $porRodada[$l['rodada_id']][] = $l;
        }
        $contar = static function (array $linhas): array {
            $grupos = static function (callable $de) use ($linhas): array {
                $pessoas = $grupos = [];
                foreach ($linhas as $l) { // Somebody with several periods has several lines.
                    $grupo = $de($l) ?? ['codigo' => null, 'nome' => null];
                    $pessoas[$l['raiz']] = (string) $grupo['codigo'];
                    $grupos[(string) $grupo['codigo']] = $grupo;
                }
                $quantas = array_count_values($pessoas);
                uksort($grupos, static fn(string|int $a, string|int $b) => self::ordemDoPapel((string) $a) <=> self::ordemDoPapel((string) $b)); // The ranks keep the order they came in.
                return array_values(array_map(static fn(array $k) => $k + ['pessoas' => $quantas[(string) $k['codigo']]], $grupos));
            };
            $cargo = static fn(array $l) => $l['codigo'] === null ? null : ['codigo' => $l['codigo'], 'nome' => $l['nome']];
            return [
                'pessoas' => count(array_unique(array_column($linhas, 'raiz'))),
                'por_papel' => $grupos(static fn(array $l) => Papel::de((bool) $l['comite'], $cargo($l))), 'por_cargo' => $grupos($cargo),
            ];
        };
        return array_map(static function (array $r) use ($porRodada, $contar): array {
            $daRodada = $porRodada[$r['rodada_id']] ?? [];
            $dias = [];
            for ($dia = new \DateTimeImmutable($r['inicio']); $dia->format('Y-m-d') <= $r['fim']; $dia = $depois) {
                $depois = $dia->modify('+1 day');
                $dias[] = ['dia' => $dia->format('Y-m-d')] + $contar(array_filter($daRodada, static fn(array $l) => $l['inicio'] !== null && $l['inicio'] < $depois->format('Y-m-d H:i:s') && $l['fim'] > $dia->format('Y-m-d H:i:s')));
            }
            return ['rodada_id' => (int) $r['rodada_id']] + $r + $contar($daRodada) + ['dias' => $dias];
        }, $this->banco->linhas('SELECT rodada_id, codigo, nome, inicio, fim FROM voluntario_rodada WHERE campanha_id = ? ORDER BY ordem, rodada_id', [$campanhaId]));
    }

    /**
     * The campaign in numbers, for its first page.
     *
     * @return array{convidadas: int, inscritas: int, canceladas: int, em_rascunho: int, so_importadas: int, fora_do_publico: int, emails: array<string, array<string, int>>, fila: array{pendente: int, servico: array{situacao: string, desde: ?string}}}
     *         people: convidadas (an invitation went, or is waiting to go), inscritas (sent the form), em_rascunho (began, did not send), so_importadas (no form: from an imported report round), fora_do_publico (see listar);
     *         emails: of this campaign, by template code and state (Fila::ESTADOS); fila: of the whole server, and whether they are being sent (EstadoServico)
     */
    public function resumo(int $campanhaId, User $leitor): array
    {
        $this->campanha($campanhaId, $leitor);
        $pessoas = array_column($this->banco->linhas(
            Pessoas::DONO . ", cada AS (
                SELECT d.raiz, MIN(CASE WHEN i.estado = 'enviada' AND i.enviada_em IS NOT NULL THEN 1 WHEN i.estado = 'enviada' THEN 2 WHEN i.estado = 'cancelada' THEN 3 ELSE 4 END) AS caso
                FROM voluntario_inscricao i JOIN dono d USING (pessoa_id) WHERE i.campanha_id = ? GROUP BY d.raiz
             ) SELECT caso, COUNT(*) AS quantas FROM cada GROUP BY caso",
            [$campanhaId]
        ), 'quantas', 'caso');
        $emails = [];
        foreach ($this->banco->linhas('SELECT m.codigo, e.estado, COUNT(*) AS quantos FROM voluntario_email e JOIN voluntario_email_modelo m USING (modelo_id) WHERE e.campanha_id = ? GROUP BY m.codigo, e.estado ORDER BY m.codigo, e.estado', [$campanhaId]) as $l) {
            $emails[$l['codigo']][$l['estado']] = (int) $l['quantos'];
        }
        return [
            'convidadas' => (int) $this->banco->valor(
                Pessoas::DONO . " SELECT COUNT(DISTINCT d.raiz) FROM voluntario_email e JOIN voluntario_email_modelo m USING (modelo_id) JOIN dono d USING (pessoa_id)
                 WHERE e.campanha_id = ? AND m.codigo = ? AND e.estado IN ('pendente', 'enviando', 'enviado', 'incerto')",
                [$campanhaId, Modelos::CONVITE]
            ),
            'inscritas' => (int) ($pessoas[1] ?? 0), 'canceladas' => (int) ($pessoas[3] ?? 0), 'em_rascunho' => (int) ($pessoas[4] ?? 0), 'so_importadas' => (int) ($pessoas[2] ?? 0), 'fora_do_publico' => $this->listar($campanhaId, ['fora_do_publico' => 'sim'], $leitor)->total,
            'emails' => $emails,
            'fila' => ['pendente' => $this->fila->contagem()['pendente'], 'servico' => $this->estadoEmails->ler()],
        ];
    }

    /** The ranks, then Comitê, then who has none. */
    private static function ordemDoPapel(string $codigo): int
    {
        return match ($codigo) { '' => 2, Papel::COMITE => 1, default => 0 };
    }

    /**
     * @param array<int, array{codigo: string, nome: string}|null> $cargos person => their rank
     * @return array<int, list<array<string, mixed>>> person => their rounds, once each: a refusal first, then one they did not leave
     */
    private function rodadas(int $campanhaId, array $cargos): array
    {
        $pessoaIds = array_keys($cargos);
        if ($pessoaIds === []) {
            return [];
        }
        $linhas = $this->banco->linhas(
            Pessoas::DONO . ', comites AS (' . Papel::comiteSql('campanha_id') . ") SELECT d.raiz, c.candidatura_id, c.rodada_id, c.estado, r.codigo, r.nome, r.fim, r.resultado_publicado_em, x.raiz IS NOT NULL AS comite FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             JOIN voluntario_rodada r USING (rodada_id) LEFT JOIN comites x ON x.raiz = d.raiz AND x.rodada_id = r.rodada_id WHERE i.campanha_id = ? AND d.raiz IN (" . Banco::marcas($pessoaIds) . ") ORDER BY r.ordem, r.rodada_id, c.estado = 'desistiu', c.estado <> 'recusado', i.enviada_em DESC, c.candidatura_id",
            [$campanhaId, $campanhaId, ...$pessoaIds]
        );
        if ($linhas === []) {
            return [];
        }
        $ids = array_column($linhas, 'candidatura_id');
        $em = Banco::marcas($ids);
        $quando = $gosta = [];
        foreach ($this->banco->linhas("SELECT candidatura_id, inicio, fim, nota FROM voluntario_disponibilidade WHERE candidatura_id IN ($em) ORDER BY inicio", $ids) as $l) {
            $quando[$l['candidatura_id']][] = array_diff_key($l, ['candidatura_id' => 0]);
        }
        foreach ($this->banco->linhas("SELECT p.candidatura_id, COALESCE(a.nome, k.nome) AS nome FROM voluntario_preferencia p JOIN voluntario_atividade a USING (atividade_id) JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE p.candidatura_id IN ($em) ORDER BY p.ordem", $ids) as $l) {
            $gosta[$l['candidatura_id']][] = $l['nome'];
        }
        $rodadas = [];
        foreach ($linhas as $l) {
            $rodadas[$l['raiz']][$l['rodada_id']] ??= [
                'candidatura_id' => (int) $l['candidatura_id'], 'codigo' => $l['codigo'], 'nome' => $l['nome'], 'estado' => $l['estado'], 'falta_publicar' => $this->faltaPublicar($l, $l['estado']), 'papel' => Papel::de((bool) $l['comite'], $cargos[$l['raiz']]),
                'disponibilidade' => $quando[$l['candidatura_id']] ?? [], 'preferencias' => $gosta[$l['candidatura_id']] ?? [],
            ];
        }
        return array_map('array_values', $rodadas);
    }

    /** @param array<string, mixed> $rodada with fim and resultado_publicado_em */
    private function faltaPublicar(array $rodada, string $estado): bool
    {
        return Publicacao::falta($rodada, EstadoCandidatura::from($estado), $this->relogio->now()->format('Y-m-d'));
    }

    private function campanha(int $campanhaId, User $leitor, Permission $permissao = Permission::VOLUNTARIO_READ): array
    {
        $c = $this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ?', [$campanhaId]);
        $this->exigir($leitor, (string) ($c['programa_id'] ?? ''), $permissao);
        return $c;
    }

    /** The same words when the campaign does not exist. */
    private function exigir(User $leitor, string $programaId, Permission $permissao = Permission::VOLUNTARIO_READ): void
    {
        if ($programaId === '' || !Authorization::can($leitor, $permissao, ScopeNode::programa($programaId))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a esta campanha, ou ela não existe.');
        }
    }

    private static function filtroInvalido(): Recusado
    {
        return new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
    }
}
