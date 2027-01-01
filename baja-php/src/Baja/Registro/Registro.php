<?php
declare(strict_types=1);

namespace Baja\Registro;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;

/**
 * The record of every change in the volunteer system: who, when and what
 * (table voluntario_registro, BAJAAPP-141).
 *
 * FOR WHAT HAS NO HISTORY OF ITS OWN. Candidacies, registrations, ranks,
 * standings, credentials, committees, ties to teams, the forum account and
 * the history of activities each have a table that says who and when, and are
 * not here. docs/voluntarios.md has the whole list, in "The record of every
 * change".
 *
 * HOW A SERVICE USES IT. It does its work inside one of these, which look at
 * how things were before and after, and write only what is different:
 *
 *     $this->registro->mudanca(Assunto::CAMPANHA, $id, Quem::usuario($autorId), function () { ... });
 *     $this->registro->pessoa($pessoaId, Quem::pessoa(), function () { ... });
 *
 * All in one transaction: a change that is undone leaves no row, and neither
 * does a simulation. Nothing different: no row. One inside another, about the
 * same thing, is one row, by whoever is on the outside.
 *
 * NEVER HERE: a CPF, a food answer, a photo, a token, a secret link. Of a
 * person, only WHICH fields changed (pessoa()); of a setting, the values too,
 * except those in Assunto::semValor().
 *
 * A test fails when a service changes something and says nothing here:
 * RegistroCompletoTest reads the code, ComandoVigiado watches the database.
 */
final class Registro
{
    private const ENTROU = 'entrou';
    private const MUDOU = 'mudou';
    private const SAIU = 'saiu';
    /** In $abertos: somebody is being created, and has no number yet. */
    private const NOVA = 'pessoa:nova';

    private ?string $comando = null;
    /** The row of the file being loaded. */
    private ?int $dentroDe = null;
    /** @var array<string, true> what is being recorded right now */
    private array $abertos = [];

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas)
    {
    }

    /** From now on, changes are made by this command; null: by a page. */
    public function comando(?string $nome): void
    {
        $this->comando = $nome;
    }

    /**
     * A change to a setting, or to something of the staff's about a person.
     *
     * @param int|string|array<int, int|string>|null $id as Assunto::chave() says; null: it is being created, and $trabalho gives back its id
     * @return mixed what $trabalho gives back
     */
    public function mudanca(Assunto $assunto, int|string|array|null $id, Quem $quem, callable $trabalho): mixed
    {
        $aberto = $id === null ? null : $assunto->value . ':' . implode('/', (array) $id);
        if ($aberto !== null && isset($this->abertos[$aberto])) {
            return $trabalho();
        }
        return $this->juntos(function () use ($assunto, $id, $quem, $trabalho, $aberto): mixed {
            $antes = $id === null ? null : $this->ler($assunto, (array) $id);
            $resultado = $this->abrir($aberto, $trabalho);
            $depois = $this->ler($assunto, (array) ($id ?? $resultado));
            if ($antes !== $depois) {
                $sobre = $depois ?? $antes;
                $acao = $antes === null ? 'criar' : ($depois === null ? 'apagar' : 'mudar');
                $this->gravar("$assunto->value.$acao", $quem, $sobre['alvo'], $sobre['programa'], $sobre['pessoa'] === null ? null : (int) $sobre['pessoa'], $antes['campos'] ?? [], $depois['campos'] ?? [], $assunto->semValor());
            }
            return $resultado;
        });
    }

    /**
     * A change to what we have about a person: on their profile, or in what
     * they told us when they registered and signed up. Written: which fields.
     *
     * The person stays locked until the transaction ends.
     *
     * @param int|null $pessoaId null: they are being created, and $trabalho gives back their id
     * @return mixed what $trabalho gives back
     */
    public function pessoa(?int $pessoaId, Quem $quem, callable $trabalho): mixed
    {
        $aberto = $pessoaId === null ? self::NOVA : 'pessoa:' . $this->pessoas->sobrevivente($pessoaId);
        if (isset($this->abertos[$aberto]) || isset($this->abertos[self::NOVA])) {
            return $trabalho();
        }
        // READ COMMITTED: "before" is read after waiting for the lock, and must be what is there then.
        return $this->juntos(function () use ($pessoaId, $quem, $trabalho, $aberto): mixed {
            $antes = $pessoaId === null ? [] : $this->retrato($this->pessoas->travar($pessoaId));
            $resultado = $this->abrir($aberto, $trabalho);
            $registros = $this->pessoas->registros($pessoaId ?? (int) $resultado);
            $depois = $this->retrato($registros);
            if ($antes !== $depois) {
                $this->gravar($pessoaId === null ? 'pessoa.criar' : 'pessoa.mudar', $quem, null, null, $registros[0], $antes, $depois, semValor: null);
            }
            return $resultado;
        }, concorrida: true);
    }

    /**
     * Something that is not "before and after": two records joined, old data
     * deleted.
     *
     * @param callable $linhas gets what $trabalho gave back, and says what to write, a row each: alvo, pessoa and depois, all optional. None: nothing happened
     * @return mixed what $trabalho gives back
     */
    public function feito(string $acao, Quem $quem, callable $trabalho, callable $linhas): mixed
    {
        return $this->juntos(function () use ($acao, $quem, $trabalho, $linhas): mixed {
            $resultado = $trabalho();
            foreach ($linhas($resultado) as $l) {
                $this->gravar($acao, $quem, $l['alvo'] ?? null, null, $l['pessoa'] ?? null, [], $l['depois'] ?? [], []);
            }
            return $resultado;
        });
    }

    /**
     * A file is loaded. It has its row even when it changes nothing, with the
     * file's fingerprint, and what it changes points to that row.
     *
     * @param string $sha256 of the file, byte for byte
     * @return mixed what $trabalho gives back
     */
    public function arquivo(string $programaId, string $sha256, Quem $quem, callable $trabalho): mixed
    {
        return $this->juntos(function () use ($programaId, $sha256, $quem, $trabalho): mixed {
            $this->dentroDe = $this->gravar('arquivo.carregar', $quem, $programaId, $programaId, null, [], ['sha256' => $sha256], []);
            try {
                return $trabalho();
            } finally {
                $this->dentroDe = null;
            }
        });
    }

    /**
     * In one transaction: the one that is open, or a new one. Never one inside
     * another: when that fails nothing can be saved any more, and an import
     * goes on after a line that was refused.
     */
    private function juntos(callable $trabalho, bool $concorrida = false): mixed
    {
        return $this->banco->con->inTransaction() ? $trabalho() : $this->banco->transacao($trabalho, $concorrida);
    }

    private function abrir(?string $aberto, callable $trabalho): mixed
    {
        if ($aberto === null) {
            return $trabalho();
        }
        $this->abertos[$aberto] = true;
        try {
            return $trabalho();
        } finally {
            unset($this->abertos[$aberto]); // Also when it failed: after a deadlock everything starts again.
        }
    }

    /** @return array{alvo: ?string, programa: ?string, pessoa: int|string|null, campos: array<string, mixed>}|null as it is now, and locked; null: there is none */
    private function ler(Assunto $assunto, array $id): ?array
    {
        $sobre = $assunto->sobre();
        $colunas = array_map(static fn(string $sql, string $campo) => "$sql AS `$campo`", $assunto->campos(), array_keys($assunto->campos()));
        $onde = implode(' AND ', array_map(static fn(string $c) => "a.$c = ?", $assunto->chave()));
        $linha = $this->banco->linha(
            'SELECT ' . implode(', ', ["{$sobre['alvo']} AS `_alvo`", "{$sobre['programa']} AS `_programa`", "{$sobre['pessoa']} AS `_pessoa`", ...$colunas]) . " FROM `{$assunto->tabela()}` a WHERE $onde FOR UPDATE OF a",
            array_values($id)
        );
        return $linha === null ? null : ['alvo' => $linha['_alvo'], 'programa' => $linha['_programa'], 'pessoa' => $linha['_pessoa'], 'campos' => array_diff_key($linha, ['_alvo' => 0, '_programa' => 0, '_pessoa' => 0])];
    }

    /**
     * What we have about a person, only to compare it with what it was a
     * moment later: it never leaves this class.
     *
     * @param int[] $registros every record of the person, the surviving one first
     * @return array<string, mixed> field => what it has, null when it has nothing
     */
    private function retrato(array $registros): array
    {
        $em = implode(', ', array_map(intval(...), $registros));
        $retrato = [];
        // As Pessoas::dados(): from the surviving record, or from another one when it is empty there.
        foreach ($this->banco->linhas(
            "SELECT nome, apelido, telefone, empresa, empresa_cidade AS cidade, outras_areas, camiseta, usuario_forum, sae_associado, sem_convites_em AS sem_convites, CONCAT_WS('|', cpf_situacao, cpf_final) AS cpf_dito,
               identidade_meio, identidade_conferida_em, identidade_conferida_por, identidade_indice
             FROM pessoa WHERE pessoa_id IN ($em) ORDER BY pessoa_id = {$registros[0]} DESC, pessoa_id"
        ) as $l) {
            $identidade = $l['identidade_conferida_em'] === null ? null : implode('|', array_intersect_key($l, array_flip(['identidade_meio', 'identidade_conferida_em', 'identidade_conferida_por', 'identidade_indice'])));
            $dele = ['cpf_dito' => $l['cpf_dito'] ?: null, 'identidade' => $identidade] + $l;
            foreach (array_diff_key($dele, ['identidade_meio' => 0, 'identidade_conferida_em' => 0, 'identidade_conferida_por' => 0, 'identidade_indice' => 0]) as $campo => $valor) {
                $retrato[$campo] ??= $valor;
            }
        }
        $varios = array_fill_keys(['cpf', 'emails', 'formacao', 'areas', 'vinculos', 'participacoes', 'foto', 'guardadas', 'inscricoes', 'itens', 'dias', 'preferencias', 'pedido', 'motivacao', 'nunca_participou', 'cargo_sugerido'], []);
        foreach ($this->banco->linhas(
            "SELECT 'cpf' AS campo, JSON_ARRAY(cpf_indice) AS valor FROM pessoa_documento WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'emails', JSON_ARRAY(email, principal, confirmado_em) FROM pessoa_email WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'formacao', JSON_ARRAY(nivel, curso, curso_codigo, escola, escola_codigo, ano_conclusao, concluida, confirmada_em) FROM pessoa_formacao WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'areas', JSON_ARRAY(area_id) FROM pessoa_area WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'vinculos', JSON_ARRAY(tipo_vinculo_id, programa_id, escola, equipe, inicio, fim) FROM pessoa_vinculo WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'participacoes', JSON_ARRAY(programa_id, quantidade, declarado_em) FROM pessoa_participacoes WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'foto', JSON_ARRAY(codigo) FROM pessoa_foto WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'guardadas', JSON_ARRAY(programa_id, pergunta_codigo, valor_cifrado) FROM voluntario_sigilosa_guardada WHERE pessoa_id IN ($em)
             UNION ALL SELECT 'inscricoes', JSON_ARRAY(campanha_id, estado, enviada_em, equipes_confirmada_em) FROM voluntario_inscricao WHERE estado <> 'rascunho' AND pessoa_id IN ($em)
             UNION ALL SELECT 'itens', JSON_ARRAY(e.item_id, e.candidatura_id, e.enviado_em) FROM voluntario_envio e JOIN voluntario_inscricao i USING (inscricao_id) WHERE e.estado <> 'rascunho' AND e.item_id IS NOT NULL AND i.pessoa_id IN ($em)
             UNION ALL SELECT 'dias', JSON_ARRAY(d.candidatura_id, d.inicio, d.fim, d.nota) FROM voluntario_disponibilidade d JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ($em)
             UNION ALL SELECT 'preferencias', JSON_ARRAY(p.candidatura_id, p.ordem, p.atividade_id) FROM voluntario_preferencia p JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) WHERE i.pessoa_id IN ($em)
             UNION ALL SELECT 'pedido', JSON_ARRAY(programa_id, enviado_em) FROM voluntario_cadastro WHERE enviado_em IS NOT NULL AND pessoa_id IN ($em)
             UNION ALL SELECT 'motivacao', JSON_ARRAY(programa_id, motivacao) FROM voluntario_cadastro WHERE motivacao IS NOT NULL AND pessoa_id IN ($em)
             UNION ALL SELECT 'nunca_participou', JSON_ARRAY(programa_id) FROM voluntario_cadastro WHERE nunca_participou_em IS NOT NULL AND pessoa_id IN ($em)
             UNION ALL SELECT 'cargo_sugerido', JSON_ARRAY(programa_id, cargo_sugerido_id) FROM voluntario_cadastro WHERE cargo_sugerido_id IS NOT NULL AND pessoa_id IN ($em)"
        ) as $l) {
            $varios[$l['campo']][] = $l['valor'];
        }
        $varios['cpf'] = [...$varios['cpf'], ...array_filter([$retrato['cpf_dito'] ?? null])];
        unset($retrato['cpf_dito']);
        foreach ($varios as $campo => $valores) {
            sort($valores);
            $retrato[$campo] = $valores === [] ? null : $valores;
        }
        return $retrato;
    }

    /**
     * @param array<string, mixed> $antes
     * @param array<string, mixed> $depois
     * @param string[]|null $semValor the fields whose values are not written; null: none of them is
     */
    private function gravar(string $acao, Quem $quem, ?string $alvo, ?string $programaId, ?int $pessoaId, #[\SensitiveParameter] array $antes, #[\SensitiveParameter] array $depois, ?array $semValor): int
    {
        $campos = $valores = [];
        foreach (array_keys($antes + $depois) as $campo) {
            [$a, $d] = [$antes[$campo] ?? null, $depois[$campo] ?? null];
            if ($a !== $d) {
                $campos[$campo] = $a === null ? self::ENTROU : ($d === null ? self::SAIU : self::MUDOU);
                if ($semValor !== null && !in_array($campo, $semValor, true)) {
                    $valores['antes'][$campo] = $a;
                    $valores['depois'][$campo] = $d;
                }
            }
        }
        $quem = $this->comando === null ? $quem : $quem->noComando();
        $json = static fn(array $v): string => json_encode((object) $v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->banco->inserir('voluntario_registro', [
            'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'), 'dentro_de_id' => $this->dentroDe,
            'quem' => $quem->tipo, 'autor_id' => $quem->usuarioId, 'comando' => $this->comando,
            'acao' => $acao, 'alvo' => $alvo === null ? null : mb_substr($alvo, 0, 200), 'programa_id' => $programaId, 'pessoa_id' => $pessoaId, 'campos' => $json($campos),
            'antes' => $antes === [] || $valores === [] ? null : $json($valores['antes']), 'depois' => $depois === [] || $valores === [] ? null : $json($valores['depois']),
        ]);
    }
}
