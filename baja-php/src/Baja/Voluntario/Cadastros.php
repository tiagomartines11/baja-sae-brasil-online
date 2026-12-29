<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Programa\ProgramaResolver;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

/**
 * The lists a program sets up once: activity catalogue, ranks, kinds of
 * credential, committees, courses (BAJAAPP-119). Nothing about Baja is in the code.
 *
 * WHO A LIST IS FOR. An item belongs to a program and also serves the
 * programs below it: the ranks of BAJA are the ranks of BAJA_SU. idDoCodigo()
 * looks in the program itself first, then upwards.
 *
 * Items are found by code, which never changes. Saving a code that exists
 * updates it; nothing is deleted, only made inactive.
 */
final class Cadastros
{
    /** The lists that belong to a program, and those that are the same for all. */
    private const DO_PROGRAMA = ['atividade_catalogo', 'cargo', 'tipo_credencial', 'comite', 'curso'];
    private const GERAIS = ['tipo_vinculo', 'comite_funcao'];
    private const EM_ARVORE = ['atividade_catalogo', 'comite'];

    public function __construct(private Banco $banco, private Registro $registro)
    {
    }

    /**
     * Creates the item, or updates it when the code exists.
     *
     * @param array<string, mixed> $dados other columns (nome, ordem...)
     * @param string|null $acima code of the item directly above, for the lists that are trees
     */
    public function salvar(string $lista, ?string $programaId, string $codigo, array $dados, ?int $autorId, ?string $acima = null): int
    {
        self::conferirLista($lista);
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $codigo) !== 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Código inválido em $lista: use de 1 a 40 letras minúsculas sem acento, números, \"-\" e \"_\".");
        }
        if (trim((string) ($dados['nome'] ?? '')) === '') {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Falta o nome de $codigo em $lista.");
        }
        if ($lista === 'cargo' && (Papel::ehComite($codigo) || Papel::ehComite((string) $dados['nome']))) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Comitê não é um cargo: é uma nomeação, com datas. Tire-o dos cargos e use os assentos em comitês.');
        }
        return $this->banco->transacao(function () use ($lista, $programaId, $codigo, $dados, $autorId, $acima): int {
            $doPrograma = in_array($lista, self::DO_PROGRAMA, true);
            // Every row of the list is locked: two edits at once cannot each pass the loop check and together make a loop.
            $linhas = $this->banco->linhas("SELECT * FROM `$lista` FOR UPDATE");
            if (($dados['inicial_para'] ?? null) !== null) {
                // Only one rank is the first one of a graduate: the setting moves here from the rank that had it.
                foreach ($this->banco->coluna('SELECT cargo_id FROM cargo WHERE programa_id = ? AND inicial_para = ? AND codigo <> ?', [$programaId, $dados['inicial_para'], $codigo]) as $outro) {
                    $this->registro->mudanca(Assunto::CARGO, (int) $outro, Quem::usuario($autorId), fn() => $this->banco->executar('UPDATE cargo SET inicial_para = NULL WHERE cargo_id = ?', [$outro]));
                }
            }
            $id = null;
            foreach ($linhas as $linha) {
                if ($linha['codigo'] === $codigo && (!$doPrograma || $linha['programa_id'] === $programaId)) {
                    $id = (int) $linha["{$lista}_id"];
                }
            }
            if (in_array($lista, self::EM_ARVORE, true)) {
                $dados['parent_id'] = $acima === null ? null : $this->idDoCodigo($lista, $programaId, $acima);
                $arvore = new ArvoreAtividades(array_column($linhas, 'parent_id', "{$lista}_id"));
                if ($id !== null && $dados['parent_id'] !== null && $arvore->fariaLaco($id, $dados['parent_id'])) {
                    throw new Recusado(Recusado::LACO, "$codigo não pode ficar abaixo de $acima: $acima é ele mesmo ou já está abaixo dele.");
                }
            }
            $nova = $id === null;
            $id = $this->registro->mudanca(Assunto::from($lista), $id, Quem::usuario($autorId), function () use ($id, $lista, $programaId, $codigo, $dados, $doPrograma): int {
                if ($id === null) {
                    return $this->banco->inserir($lista, ['codigo' => $codigo] + ($doPrograma ? ['programa_id' => $programaId] : []) + $dados);
                }
                $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($dados)));
                $this->banco->executar("UPDATE `$lista` SET $atribuicoes WHERE `{$lista}_id` = ?", [...array_values($dados), $id]);
                return $id;
            });
            if ($lista === 'atividade_catalogo' && !$nova) {
                // Rounds that already use what moved, or anything below it, follow.
                $movidas = [$id, ...$this->arvoreDoCatalogo()->abaixoDe($id)];
                foreach ($this->banco->coluna('SELECT DISTINCT rodada_id FROM voluntario_atividade WHERE atividade_catalogo_id IN (' . Banco::marcas($movidas) . ')', $movidas) as $rodadaId) {
                    $this->arrumarRodada((int) $rodadaId);
                }
            }
            return $id;
        });
    }

    /** @throws Recusado NAO_EXISTE */
    public function idDoCodigo(string $lista, ?string $programaId, string $codigo): int
    {
        self::conferirLista($lista);
        $programas = in_array($lista, self::DO_PROGRAMA, true) ? $this->programaEAcima((string) $programaId) : [null];
        foreach ($programas as $programa) {
            $id = $this->banco->valor(
                "SELECT `{$lista}_id` FROM `$lista` WHERE codigo = ?" . ($programa === null ? '' : ' AND programa_id = ?'),
                $programa === null ? [$codigo] : [$codigo, $programa]
            );
            if ($id !== null) {
                return (int) $id;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, "Não existe o código \"$codigo\" em $lista.");
    }

    /** The whole catalogue as one tree: an activity of BAJA_SU may sit under one of BAJA. */
    public function arvoreDoCatalogo(): ArvoreAtividades
    {
        return new ArvoreAtividades(array_column($this->banco->linhas('SELECT atividade_catalogo_id, parent_id FROM atividade_catalogo'), 'parent_id', 'atividade_catalogo_id'));
    }

    /**
     * The activities in use of the program, of those above it and of those
     * under it, as a tree already in order.
     *
     * @return list<array{atividade_catalogo_id: int, nome: string, nivel: int, pede_qual: bool}> nivel: 0 for one with nothing above it; pede_qual: whoever says they did it also writes what it was
     */
    public function catalogoEmOrdem(string $programaId): array
    {
        $programas = array_values(array_unique([...$this->programaEAcima($programaId), ...$this->programasAbaixo($programaId)]));
        $abaixo = $linhas = [];
        foreach ($this->banco->linhas('SELECT atividade_catalogo_id, parent_id, nome, pede_qual FROM atividade_catalogo WHERE ativo = 1 AND programa_id IN (' . Banco::marcas($programas) . ') ORDER BY ordem, nome, atividade_catalogo_id', $programas) as $a) {
            $linhas[$a['atividade_catalogo_id']] = $a;
        }
        foreach ($linhas as $id => $a) {
            // One whose parent is not in the list (inactive) starts a tree of its own.
            $abaixo[isset($linhas[$a['parent_id'] ?? 0]) ? $a['parent_id'] : 0][] = $id;
        }
        $lista = [];
        $descer = static function (int $acima, int $nivel) use (&$descer, &$lista, $abaixo, $linhas): void {
            foreach ($abaixo[$acima] ?? [] as $id) {
                $lista[] = ['atividade_catalogo_id' => $id, 'nome' => $linhas[$id]['nome'], 'nivel' => $nivel, 'pede_qual' => (bool) $linhas[$id]['pede_qual']];
                $descer($id, $nivel + 1);
            }
        };
        $descer(0, 0);
        return $lista;
    }

    /** Puts every activity of the round under the nearest one above it, in the catalogue, that the round also has. */
    public function arrumarRodada(int $rodadaId): void
    {
        $catalogo = $this->arvoreDoCatalogo();
        $atividades = $this->banco->linhas('SELECT atividade_id, parent_id, atividade_catalogo_id FROM voluntario_atividade WHERE rodada_id = ?', [$rodadaId]);
        $porCatalogo = array_column($atividades, 'atividade_id', 'atividade_catalogo_id');
        foreach ($atividades as $a) {
            $acima = null;
            foreach ($catalogo->acimaDe((int) $a['atividade_catalogo_id']) as $candidato) {
                if (isset($porCatalogo[$candidato])) {
                    $acima = $porCatalogo[$candidato];
                    break;
                }
            }
            if ($a['parent_id'] !== $acima) {
                $this->banco->executar('UPDATE voluntario_atividade SET parent_id = ? WHERE atividade_id = ?', [$acima, $a['atividade_id']]);
            }
        }
    }

    /** @return string[] the program, then every one above it, nearest first */
    public function programaEAcima(string $programaId): array
    {
        return [$programaId, ...(new ProgramaResolver($this->banco->con))->ancestorsOf($programaId)];
    }

    /** @return string[] every program under this one, at any depth */
    public function programasAbaixo(string $programaId): array
    {
        return (new ProgramaResolver($this->banco->con))->descendantsOf($programaId);
    }

    private static function conferirLista(string $lista): void
    {
        if (!in_array($lista, [...self::DO_PROGRAMA, ...self::GERAIS], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Lista desconhecida.');
        }
    }
}
