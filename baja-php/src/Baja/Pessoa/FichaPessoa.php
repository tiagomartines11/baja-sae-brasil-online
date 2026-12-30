<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\Datas;

/**
 * What hangs from a person, each with its dates (BAJAAPP-119): rank,
 * standing, credentials, committee seats, ties to teams, education, areas.
 *
 * Every write is safe to repeat: the same information twice is one row. The
 * answer is a Gravacao, which says so when what is there is different.
 * Imports depend on it.
 *
 * Reading looks at every record of the person, so a suspension written on a
 * record that was later merged into another still counts.
 *
 * Ranks and standings are never overwritten. The one in force on a day is the
 * newest that had started and not expired, looking at the program and at the
 * ones above it.
 */
final class FichaPessoa
{
    public const SITUACAO_PADRAO = 'regular';
    /** Levels of education, the lowest first, as people read them. */
    public const NIVEIS = ['medio' => 'Ensino médio', 'tecnico' => 'Curso técnico', 'graduacao' => 'Graduação', 'especializacao' => 'Especialização ou MBA', 'mestrado' => 'Mestrado', 'doutorado' => 'Doutorado'];
    public const SITUACOES = ['probatorio', self::SITUACAO_PADRAO, 'observacao', 'suspenso'];

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private AcessoPessoa $acesso, private Pessoas $pessoas)
    {
    }

    /** A person's decision: it becomes the newest row, and so the one that counts, even against another rank that starts on the same day. */
    public function darCargo(int $pessoaId, int $cargoId, string $inicio, string $motivo, ?int $autorId, ?string $expiraEm = null): Gravacao
    {
        self::exigirPeriodo($inicio, $expiraEm);
        $motivo = self::exigirMotivo($motivo, 500);
        $atual = $this->cargoQueComecaEm($pessoaId, $cargoId, $inicio);
        if ($atual !== null && (int) $atual['cargo_id'] === $cargoId && $atual['expira_em'] === $expiraEm) {
            return Gravacao::IGUAL;
        }
        $this->banco->inserir('pessoa_cargo', [
            'pessoa_id' => $pessoaId, 'cargo_id' => $cargoId, 'inicio' => $inicio, 'expira_em' => $expiraEm,
            'motivo' => $motivo, 'autor_id' => $autorId, 'criado_em' => $this->agora(),
        ]);
        return Gravacao::NOVO;
    }

    /** From a spreadsheet: never on top of a rank that starts on the same day, which a person may have corrected since. */
    public function importarCargo(int $pessoaId, int $cargoId, string $inicio, string $motivo, ?int $autorId): Gravacao
    {
        $atual = $this->cargoQueComecaEm($pessoaId, $cargoId, $inicio);
        return match (true) {
            $atual === null => $this->darCargo($pessoaId, $cargoId, $inicio, $motivo, $autorId),
            (int) $atual['cargo_id'] === $cargoId => Gravacao::IGUAL,
            default => Gravacao::DIFERENTE,
        };
    }

    /** The newest rank of the same program that starts on this day. */
    private function cargoQueComecaEm(int $pessoaId, int $cargoId, string $inicio): ?array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT p.cargo_id, p.expira_em FROM pessoa_cargo p JOIN cargo c USING (cargo_id) JOIN cargo novo ON novo.cargo_id = ? AND novo.programa_id = c.programa_id
             WHERE p.inicio = ? AND p.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY p.pessoa_cargo_id DESC LIMIT 1',
            [$cargoId, $inicio, ...$registros]
        );
    }

    /** @return array{cargo_id: int, codigo: string, nome: string, ordem: int}|null */
    public function cargoEm(int $pessoaId, string $programaId, string $dia): ?array
    {
        $programas = $this->cadastros->programaEAcima($programaId);
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT c.cargo_id, c.codigo, c.nome, c.ordem FROM pessoa_cargo p JOIN cargo c USING (cargo_id)
             WHERE p.pessoa_id IN (' . Banco::marcas($registros) . ') AND p.inicio <= ? AND (p.expira_em IS NULL OR p.expira_em >= ?) AND c.programa_id IN (' . Banco::marcas($programas) . ')
             ORDER BY p.inicio DESC, p.pessoa_cargo_id DESC LIMIT 1',
            [...$registros, $dia, $dia, ...$programas]
        );
    }

    /** The rank to suggest to somebody new. HR confirms it: nothing is written here. */
    public function cargoSugerido(string $programaId, bool $formado): ?int
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $id = $this->banco->valor('SELECT cargo_id FROM cargo WHERE programa_id = ? AND inicial_para = ? AND ativo = 1', [$programa, $formado ? 'formado' : 'estudante']);
            if ($id !== null) {
                return (int) $id;
            }
        }
        return null;
    }

    /**
     * For a query over pessoa_formacao f, grouped by person: 1 graduated, 0
     * not yet, NULL when what is on file does not say. Without "concluded",
     * the year decides, and this year's does not count yet.
     */
    public static function formadoSql(int $esteAno): string
    {
        return "MAX(CASE WHEN f.nivel IN ('especializacao', 'mestrado', 'doutorado') THEN 1 WHEN f.nivel IN ('medio', 'tecnico') THEN 0
            WHEN f.concluida IS NOT NULL THEN f.concluida WHEN f.ano_conclusao IS NOT NULL THEN f.ano_conclusao < $esteAno END)";
    }

    /**
     * For a query that starts with Pessoas::DONO: each person's ranks today,
     * the one that counts with lugar = 1. Its values: the programs, and today twice.
     *
     * @param string $marcas one ? for each program
     */
    public static function cargosSql(string $marcas): string
    {
        return "SELECT d.raiz, k.cargo_id, k.codigo, k.nome, k.ordem, k.inicial_para, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY p.inicio DESC, p.pessoa_cargo_id DESC) AS lugar
                FROM pessoa_cargo p JOIN dono d USING (pessoa_id) JOIN cargo k USING (cargo_id) WHERE k.programa_id IN ($marcas) AND p.inicio <= ? AND (p.expira_em IS NULL OR p.expira_em >= ?)";
    }

    public function mudarSituacao(int $pessoaId, string $programaId, string $situacao, string $inicio, string $motivo, ?int $autorId, ?string $expiraEm = null): void
    {
        self::exigirPeriodo($inicio, $expiraEm);
        if (!in_array($situacao, self::SITUACOES, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Situação desconhecida.');
        }
        $this->banco->inserir('pessoa_situacao', [
            'pessoa_id' => $pessoaId, 'programa_id' => $programaId, 'situacao' => $situacao, 'inicio' => $inicio, 'expira_em' => $expiraEm,
            'motivo' => self::exigirMotivo($motivo, 1000), 'autor_id' => $autorId, 'criado_em' => $this->agora(),
        ]);
    }

    /** One of SITUACOES. Somebody nobody ever wrote about is regular. */
    public function situacaoEm(int $pessoaId, string $programaId, string $dia): string
    {
        return $this->situacao($pessoaId, $programaId, $dia)['situacao'] ?? self::SITUACAO_PADRAO;
    }

    /**
     * The row that says so, without the reason, which has its own permission; null when there is none.
     *
     * @return array{situacao_id: int, programa_id: string, situacao: string, inicio: string, expira_em: ?string}|null
     */
    public function situacao(int $pessoaId, string $programaId, string $dia): ?array
    {
        $programas = $this->cadastros->programaEAcima($programaId);
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT situacao_id, programa_id, situacao, inicio, expira_em FROM pessoa_situacao WHERE pessoa_id IN (' . Banco::marcas($registros) . ') AND inicio <= ? AND (expira_em IS NULL OR expira_em >= ?)
             AND programa_id IN (' . Banco::marcas($programas) . ') ORDER BY inicio DESC, situacao_id DESC LIMIT 1',
            [...$registros, $dia, $dia, ...$programas]
        );
    }

    /** Why the standing was changed. Sensitive: needs its own permission, in the program of that standing, and is logged. */
    public function lerMotivoDaSituacao(int $situacaoId, ?User $leitor, string $finalidade): string
    {
        $linha = $this->banco->linha('SELECT pessoa_id, programa_id, motivo FROM pessoa_situacao WHERE situacao_id = ?', [$situacaoId]);
        if ($linha === null || !\Baja\Rbac\Authorization::can($leitor, Permission::VOLUNTARIO_READ_SENSITIVE, \Baja\Rbac\Scope\ScopeNode::programa((string) $linha['programa_id']))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a esses dados.');
        }
        $this->acesso->registrarLeitura((int) $linha['pessoa_id'], 'motivo_situacao', $finalidade, $leitor);
        return (string) $linha['motivo'];
    }

    public function darCredencial(int $pessoaId, int $tipoId, string $inicio, ?string $fim, ?int $autorId): Gravacao
    {
        self::exigirPeriodo($inicio, $fim);
        return $this->gravarUmaVez('pessoa_credencial', $pessoaId, ['tipo_credencial_id' => $tipoId, 'inicio' => $inicio], ['fim' => $fim], ['autor_id' => $autorId, 'criado_em' => $this->agora()]);
    }

    public function temCredencialEm(int $pessoaId, int $tipoId, string $dia): bool
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->valor(
            'SELECT 1 FROM pessoa_credencial WHERE pessoa_id IN (' . Banco::marcas($registros) . ') AND tipo_credencial_id = ? AND inicio <= ? AND (fim IS NULL OR fim >= ?) LIMIT 1',
            [...$registros, $tipoId, $dia, $dia]
        ) !== null;
    }

    public function darAssento(int $pessoaId, int $comiteId, int $funcaoId, string $inicio, ?string $fim, ?int $autorId): Gravacao
    {
        self::exigirPeriodo($inicio, $fim);
        return $this->gravarUmaVez(
            'pessoa_comite',
            $pessoaId,
            ['comite_id' => $comiteId, 'comite_funcao_id' => $funcaoId, 'inicio' => $inicio],
            ['fim' => $fim],
            ['autor_id' => $autorId, 'criado_em' => $this->agora()]
        );
    }

    /**
     * The committees they sit in on this day, of the program, of those above
     * it and of those under it.
     *
     * @return list<array{comite: string, funcao: string, programa_id: string, abrangencia: string, inicio: string, fim: ?string}>
     */
    public function comitesEm(int $pessoaId, string $programaId, string $dia): array
    {
        $programas = array_values(array_unique([...$this->cadastros->programaEAcima($programaId), ...$this->cadastros->programasAbaixo($programaId)]));
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linhas(
            'SELECT DISTINCT c.nome AS comite, f.nome AS funcao, c.programa_id, c.abrangencia, p.inicio, p.fim FROM pessoa_comite p JOIN comite c USING (comite_id) JOIN comite_funcao f USING (comite_funcao_id)
             WHERE p.pessoa_id IN (' . Banco::marcas($registros) . ') AND p.inicio <= ? AND (p.fim IS NULL OR p.fim >= ?) AND c.programa_id IN (' . Banco::marcas($programas) . ')
             ORDER BY c.abrangencia, c.nome, f.nome, p.inicio',
            [...$registros, $dia, $dia, ...$programas]
        );
    }

    /** @param array{escola?: ?string, equipe?: ?string, inicio?: ?string, fim?: ?string} $dados */
    public function registrarVinculo(int $pessoaId, int $tipoId, ?string $programaId, #[\SensitiveParameter] array $dados, string $origem): Gravacao
    {
        $dados += ['escola' => null, 'equipe' => null, 'inicio' => null, 'fim' => null];
        if ($dados['escola'] === null && $dados['equipe'] === null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Um vínculo precisa da escola ou da equipe.');
        }
        return $this->gravarUmaVez(
            'pessoa_vinculo',
            $pessoaId,
            ['tipo_vinculo_id' => $tipoId, 'programa_id' => $programaId, 'escola' => $dados['escola'], 'equipe' => $dados['equipe'], 'inicio' => $dados['inicio']],
            ['fim' => $dados['fim']],
            ['origem' => $origem, 'criado_em' => $this->agora()]
        );
    }

    public function registrarFormacao(int $pessoaId, string $nivel, #[\SensitiveParameter] ?string $curso, #[\SensitiveParameter] ?string $escola, ?int $ano, ?bool $concluida): Gravacao
    {
        if (!isset(self::NIVEIS[$nivel])) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Nível de formação desconhecido.');
        }
        return $this->gravarUmaVez(
            'pessoa_formacao',
            $pessoaId,
            ['nivel' => $nivel, 'curso' => $curso, 'escola' => $escola, 'ano_conclusao' => $ano],
            ['concluida' => $concluida === null ? null : (int) $concluida]
        );
    }

    public function adicionarArea(int $pessoaId, string $area): Gravacao
    {
        $id = $this->banco->valor('SELECT area_id FROM area_atuacao WHERE nome = ?', [$area]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Área de atuação fora da lista.');
        return $this->gravarUmaVez('pessoa_area', $pessoaId, ['area_id' => $id]);
    }

    /** What the person says later replaces what they said before: it is their own count, not a fact of ours. */
    public function declararParticipacoes(int $pessoaId, string $programaId, int $quantidade, string $em): bool
    {
        if ($quantidade < 0 || $quantidade > 200) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Número de participações inválido.');
        }
        $registros = $this->pessoas->registros($pessoaId);
        $onde = 'programa_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')';
        $ultima = $this->banco->valor("SELECT MAX(declarado_em) FROM pessoa_participacoes WHERE $onde", [$programaId, ...$registros]);
        if ($ultima !== null && $em <= $ultima) {
            return false;
        }
        $this->banco->executar("DELETE FROM pessoa_participacoes WHERE $onde", [$programaId, ...$registros]);
        $this->banco->inserir('pessoa_participacoes', ['pessoa_id' => $pessoaId, 'programa_id' => $programaId, 'quantidade' => $quantidade, 'declarado_em' => $em]);
        return true;
    }

    /**
     * Looks at every record of the person: what a duplicate already has is not written again.
     *
     * @param array<string, mixed> $chave   what makes two rows of a person the same one
     * @param array<string, mixed> $valores what may be filled in later, and is never replaced
     * @param array<string, mixed> $resto   only for a new row
     */
    private function gravarUmaVez(string $tabela, int $pessoaId, #[\SensitiveParameter] array $chave, #[\SensitiveParameter] array $valores = [], array $resto = []): Gravacao
    {
        // <=> is "equal, and empty equals empty".
        $iguais = implode(' AND ', array_map(static fn(string $c) => "`$c` <=> ?", array_keys($chave)));
        $registros = $this->pessoas->registros($pessoaId);
        $atuais = $this->banco->linhas("SELECT * FROM `$tabela` WHERE pessoa_id IN (" . Banco::marcas($registros) . ") AND $iguais", [...$registros, ...array_values($chave)]);
        if ($atuais === []) {
            $this->banco->inserir($tabela, ['pessoa_id' => $pessoaId] + $chave + $valores + $resto);
            return Gravacao::NOVO;
        }
        $valores = array_filter($valores, static fn(mixed $v) => $v !== null);
        $vazias = static fn(array $linha): array => array_filter($valores, static fn(string $c) => $linha[$c] === null, ARRAY_FILTER_USE_KEY);
        // The rows that do not contradict what came, the ones with nothing left to fill in first.
        $servem = array_filter($atuais, static fn(array $linha) => array_filter(array_diff_key($valores, $vazias($linha)), static fn(mixed $v, string $c) => (string) $linha[$c] !== (string) $v, ARRAY_FILTER_USE_BOTH) === []);
        usort($servem, static fn(array $a, array $b) => count($vazias($a)) <=> count($vazias($b)));
        if ($servem === []) {
            return Gravacao::DIFERENTE;
        }
        $novos = $vazias($servem[0]);
        if ($novos === []) {
            return Gravacao::IGUAL;
        }
        $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($novos)));
        $this->banco->executar("UPDATE `$tabela` SET $atribuicoes WHERE pessoa_id = ? AND $iguais", [...array_values($novos), $servem[0]['pessoa_id'], ...array_values($chave)]);
        return Gravacao::COMPLETADO;
    }

    private static function exigirPeriodo(string $inicio, ?string $fim): void
    {
        if (!Datas::valida($inicio) || ($fim !== null && (!Datas::valida($fim) || $fim < $inicio))) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Datas inválidas: o fim não pode ser antes do início.');
        }
    }

    private static function exigirMotivo(string $motivo, int $maximo): string
    {
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > $maximo) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Informe o motivo, com até $maximo caracteres.");
        }
        return $motivo;
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
