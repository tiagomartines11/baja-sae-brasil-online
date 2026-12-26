<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * HR and the sign-ups of a campaign (BAJAAPP-119): who signed up, how many
 * people there are for each day, and how the invitations are going. Only to
 * read. The person's side is Inscricoes.
 *
 * Every function needs voluntario.manage on the campaign's program. The
 * states of the rounds here are the INTERNAL ones: never for the person's page.
 *
 * Joined records are one person, and count once. A sign-up nobody sent yet
 * is only counted, in resumo(): it is not HR's to read.
 */
final class AnaliseInscricoes
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Programas $programas, private Fila $fila)
    {
    }

    /**
     * Every campaign of the program and of those under it, the newest first.
     *
     * @return list<array{campanha_id: int, programa_id: string, codigo: string, nome: string, estado: string, abre_em: ?string, fecha_em: ?string}>
     */
    public function campanhas(string $programaId, User $leitor): array
    {
        $this->exigir($leitor, $programaId);
        $programas = array_values(array_unique([$programaId, ...$this->cadastros->programasAbaixo($programaId)]));
        return array_map(static fn(array $c) => ['campanha_id' => (int) $c['campanha_id']] + $c, $this->banco->linhas(
            'SELECT campanha_id, programa_id, codigo, nome, estado, abre_em, fecha_em FROM voluntario_campanha WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY campanha_id DESC',
            $programas
        ));
    }

    /**
     * By name.
     *
     * @param array{estado?: string, texto?: string, cargo?: string, cadastro?: string, rodada?: string, candidatura?: string, dia?: string} $filtros
     *        estado: "enviada" or "cancelada"; texto: part of a name, nickname or e-mail; cargo: code, or "sem"; cadastro: see EstadoCadastro, or "sem";
     *        rodada: code; candidatura: see EstadoCandidatura; dia: AAAA-MM-DD, people who can work at some time of that day.
     *        The last three are about the same round. Without "candidatura", who left the round does not count for them
     * @return Pagina each item: inscricao_id, pessoa_id, nome, apelido, estado, origem, enviada_em (null: only an import put them here), cadastro (state, or null),
     *         cargo (codigo and nome, or null), rodadas (candidatura_id, codigo, nome, estado, disponibilidade: inicio, fim, nota; preferencias: names, the favourite first)
     */
    public function listar(int $campanhaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        $c = $this->campanha($campanhaId, $leitor);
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
                case 'cargo':
                    $onde[] = $valor === 'sem' ? 'cargo_codigo IS NULL' : 'cargo_codigo = ?';
                    $valores = [...$valores, ...($valor === 'sem' ? [] : [$valor])];
                    break;
                case 'cadastro':
                    $onde[] = $valor === 'sem' ? 'cadastro IS NULL' : 'cadastro = ?';
                    $valores = [...$valores, ...($valor === 'sem' ? [] : [(EstadoCadastro::tryFrom($valor) ?? throw self::filtroInvalido())->value])];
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
        $com = Pessoas::DONO . ", minhas AS (
                SELECT i.*, d.raiz, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY i.estado = 'enviada' DESC, i.enviada_em DESC, i.pessoa_id = d.raiz DESC, i.inscricao_id) AS lugar
                FROM voluntario_inscricao i JOIN dono d USING (pessoa_id) WHERE i.campanha_id = ? AND i.estado <> 'rascunho'
            ), registros AS (
                SELECT d.raiz, k.estado, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY " . RegistroCadastro::ORDEM . ") AS lugar FROM voluntario_cadastro k JOIN dono d USING (pessoa_id) WHERE k.programa_id = ?
            ), cargos AS (
                " . FichaPessoa::cargosSql(Banco::marcas($programas)) . "
            ), lista AS (
                SELECT m.inscricao_id, m.raiz AS pessoa_id, p.nome, p.apelido, m.estado, m.origem, m.enviada_em, g.estado AS cadastro, k.codigo AS cargo_codigo, k.nome AS cargo_nome
                FROM minhas m JOIN pessoa p ON p.pessoa_id = m.raiz LEFT JOIN registros g ON g.raiz = m.raiz AND g.lugar = 1 LEFT JOIN cargos k ON k.raiz = m.raiz AND k.lugar = 1
                WHERE m.lugar = 1
            )";
        $valores = [$campanhaId, $this->programas->doCadastro((string) $c['programa_id']), ...$programas, $hoje, $hoje, ...$valores];
        $onde = implode(' AND ', $onde);
        $pagina = max(1, $pagina);
        $total = (int) $this->banco->valor("$com SELECT COUNT(*) FROM lista WHERE $onde", $valores);
        $linhas = $this->banco->linhas("$com SELECT * FROM lista WHERE $onde ORDER BY nome, inscricao_id LIMIT " . Pagina::POR_PAGINA . ' OFFSET ' . ($pagina - 1) * Pagina::POR_PAGINA, $valores);
        $rodadas = $this->rodadas($campanhaId, array_column($linhas, 'pessoa_id'));
        return new Pagina(array_map(static fn(array $l) => [
            'inscricao_id' => (int) $l['inscricao_id'], 'pessoa_id' => (int) $l['pessoa_id'], 'nome' => $l['nome'], 'apelido' => $l['apelido'], 'estado' => $l['estado'], 'origem' => $l['origem'], 'enviada_em' => $l['enviada_em'],
            'cadastro' => $l['cadastro'], 'cargo' => $l['cargo_codigo'] === null ? null : ['codigo' => $l['cargo_codigo'], 'nome' => $l['cargo_nome']],
            'rodadas' => $rodadas[$l['pessoa_id']] ?? [],
        ], $linhas), $total, $pagina);
    }

    /**
     * How many people there are for each round, by day and by rank. Who left
     * or was refused does not count. A day counts whoever can work at some
     * time of it, even if only in the afternoon.
     *
     * @return list<array{rodada_id: int, codigo: string, nome: string, inicio: string, fim: string, pessoas: int, por_cargo: list<array>, dias: list<array{dia: string, pessoas: int, por_cargo: list<array>}>}>
     *         por_cargo: codigo and nome (null: no rank yet) and pessoas, the lowest rank first; a rank with nobody is left out
     */
    public function totais(int $campanhaId, User $leitor): array
    {
        $c = $this->campanha($campanhaId, $leitor);
        $programas = $this->cadastros->programaEAcima((string) $c['programa_id']);
        $hoje = $this->relogio->now()->format('Y-m-d');
        $linhas = $this->banco->linhas(
            Pessoas::DONO . ', cargos AS (' . FichaPessoa::cargosSql(Banco::marcas($programas)) . ")
             SELECT c.rodada_id, d.raiz, k.codigo, k.nome, q.inicio, q.fim FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             LEFT JOIN cargos k ON k.raiz = d.raiz AND k.lugar = 1 LEFT JOIN voluntario_disponibilidade q USING (candidatura_id)
             WHERE i.campanha_id = ? AND i.estado = 'enviada' AND c.estado NOT IN ('desistiu', 'recusado') ORDER BY k.codigo IS NULL, k.ordem, k.codigo",
            [...$programas, $hoje, $hoje, $campanhaId]
        );
        $porRodada = [];
        foreach ($linhas as $l) {
            $porRodada[$l['rodada_id']][] = $l;
        }
        $contar = static function (array $linhas): array {
            $pessoas = $cargos = [];
            foreach ($linhas as $l) { // Somebody with several periods has several lines.
                $pessoas[$l['raiz']] = (string) $l['codigo'];
                $cargos[(string) $l['codigo']] = ['codigo' => $l['codigo'], 'nome' => $l['nome']];
            }
            $quantas = array_count_values($pessoas);
            return ['pessoas' => count($pessoas), 'por_cargo' => array_values(array_map(static fn(array $k) => $k + ['pessoas' => $quantas[(string) $k['codigo']]], $cargos))];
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
     * @return array{convidadas: int, inscritas: int, canceladas: int, em_rascunho: int, so_importadas: int, emails: array<string, array<string, int>>, fila: array{pendente: int, atrasado_desde: ?string}}
     *         people: convidadas (an invitation went, or is waiting to go), inscritas (sent the form), em_rascunho (began, did not send), so_importadas (no form: from an imported report round);
     *         emails: of this campaign, by template code and state (Fila::ESTADOS); fila: of the whole server, and since when the oldest one is overdue: an old date means that the sending command stopped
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
            'inscritas' => (int) ($pessoas[1] ?? 0), 'canceladas' => (int) ($pessoas[3] ?? 0), 'em_rascunho' => (int) ($pessoas[4] ?? 0), 'so_importadas' => (int) ($pessoas[2] ?? 0),
            'emails' => $emails,
            'fila' => ['pendente' => $this->fila->contagem()['pendente'], 'atrasado_desde' => $this->fila->atrasadoDesde()],
        ];
    }

    /** @return array<int, list<array<string, mixed>>> person => their rounds, once each: a refusal first, then one they did not leave */
    private function rodadas(int $campanhaId, array $pessoaIds): array
    {
        if ($pessoaIds === []) {
            return [];
        }
        $linhas = $this->banco->linhas(
            Pessoas::DONO . " SELECT d.raiz, c.candidatura_id, c.rodada_id, c.estado, r.codigo, r.nome FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             JOIN voluntario_rodada r USING (rodada_id) WHERE i.campanha_id = ? AND d.raiz IN (" . Banco::marcas($pessoaIds) . ") ORDER BY r.ordem, r.rodada_id, c.estado = 'desistiu', c.estado <> 'recusado', i.enviada_em DESC, c.candidatura_id",
            [$campanhaId, ...$pessoaIds]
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
                'candidatura_id' => (int) $l['candidatura_id'], 'codigo' => $l['codigo'], 'nome' => $l['nome'], 'estado' => $l['estado'],
                'disponibilidade' => $quando[$l['candidatura_id']] ?? [], 'preferencias' => $gosta[$l['candidatura_id']] ?? [],
            ];
        }
        return array_map('array_values', $rodadas);
    }

    private function campanha(int $campanhaId, User $leitor): array
    {
        $c = $this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ?', [$campanhaId]);
        $this->exigir($leitor, (string) ($c['programa_id'] ?? ''));
        return $c;
    }

    /** The same words when the campaign does not exist. */
    private function exigir(User $leitor, string $programaId): void
    {
        if ($programaId === '' || !Authorization::can($leitor, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa($programaId))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a esta campanha, ou ela não existe.');
        }
    }

    private static function filtroInvalido(): Recusado
    {
        return new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
    }
}
