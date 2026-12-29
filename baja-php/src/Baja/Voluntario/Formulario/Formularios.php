<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\Textos;

/**
 * Forms and their versions (BAJAAPP-119).
 *
 * A version is a draft until it is published. A published one NEVER changes:
 * an answer points at the question it was given to, and that question must
 * still say what the person read. Saving different questions after that makes
 * a new version. Saving the same ones makes nothing.
 */
final class Formularios
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Textos $textos, private Registro $registro)
    {
    }

    /**
     * @param mixed $secoes see Definicao
     * @return int the version that has these questions, new or not
     */
    public function salvar(string $programaId, string $codigo, string $nome, mixed $secoes, ?int $autorId): int
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $codigo) !== 1 || trim($nome) === '' || mb_strlen($nome) > 120) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O formulário precisa de código (letras minúsculas, números, "-" e "_") e nome.');
        }
        $secoes = Definicao::conferir($secoes);
        foreach ($secoes as &$secao) {
            foreach ($secao['perguntas'] as &$p) {
                $p['texto_id'] = $p['texto'] === null ? null : $this->textos->id($programaId, $p['texto']);
                unset($p['texto']);
            }
            unset($p);
        }
        unset($secao);
        $marca = hash('sha256', json_encode($secoes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $this->banco->transacao(function () use ($programaId, $codigo, $nome, $secoes, $marca, $autorId): int {
            $id = $this->banco->valor('SELECT formulario_id FROM voluntario_formulario WHERE programa_id = ? AND codigo = ? FOR UPDATE', [$programaId, $codigo]);
            $versaoId = 0;
            $this->registro->mudanca(Assunto::FORMULARIO, $id, Quem::usuario($autorId), function () use ($id, $programaId, $codigo, $nome, $secoes, $marca, $autorId, &$versaoId): int {
                $formularioId = (int) ($id ?? $this->banco->inserir('voluntario_formulario', ['programa_id' => $programaId, 'codigo' => $codigo, 'nome' => $nome, 'criado_em' => $this->agora()]));
                $versaoId = $this->versao($formularioId, $nome, $secoes, $marca, $autorId);
                return $formularioId;
            });
            return $versaoId;
        });
    }

    /** @return int the version that has these questions, new or not */
    private function versao(int $formularioId, string $nome, array $secoes, string $marca, ?int $autorId): int
    {
        $this->banco->executar('UPDATE voluntario_formulario SET nome = ? WHERE formulario_id = ?', [$nome, $formularioId]);
        $ultima = $this->banco->linha('SELECT * FROM voluntario_formulario_versao WHERE formulario_id = ? ORDER BY numero DESC LIMIT 1', [$formularioId]);
        if ($ultima !== null && $ultima['conteudo_sha256'] === $marca) {
            return (int) $ultima['versao_id'];
        }
        if ($ultima !== null && $ultima['publicada_em'] === null) {
            $this->banco->executar('DELETE FROM voluntario_formulario_versao WHERE versao_id = ?', [$ultima['versao_id']]); // A draft: nobody has answered it.
            $numero = (int) $ultima['numero'];
        } else {
            $numero = (int) ($ultima['numero'] ?? 0) + 1;
        }
        $versaoId = $this->banco->inserir('voluntario_formulario_versao', [
            'formulario_id' => $formularioId, 'numero' => $numero, 'conteudo_sha256' => $marca, 'autor_id' => $autorId, 'criado_em' => $this->agora(),
        ]);
        $this->gravarPerguntas($versaoId, $secoes);
        return $versaoId;
    }

    /**
     * A version as somebody would write it in a file: what salvar() takes.
     * Each text is named with its version, so that saving this again never
     * brings a newer one along.
     *
     * @return list<array<string, mixed>> see Definicao
     */
    public function definicao(int $versaoId): array
    {
        $secoes = $opcoes = [];
        foreach ($this->banco->linhas('SELECT secao_id, titulo, ajuda, so_se FROM voluntario_secao WHERE versao_id = ? ORDER BY ordem', [$versaoId]) as $s) {
            $secoes[(int) $s['secao_id']] = ['titulo' => $s['titulo'], 'ajuda' => $s['ajuda'], 'so_se' => self::json($s['so_se']), 'perguntas' => []];
        }
        foreach ($this->banco->linhas('SELECT o.pergunta_id, o.codigo, o.rotulo FROM voluntario_pergunta_opcao o JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.versao_id = ? ORDER BY o.pergunta_id, o.ordem', [$versaoId]) as $o) {
            $opcoes[(int) $o['pergunta_id']][] = ['codigo' => $o['codigo'], 'rotulo' => $o['rotulo']];
        }
        foreach ($this->banco->linhas("SELECT p.*, CONCAT(t.codigo, '@', t.versao) AS texto FROM voluntario_pergunta p LEFT JOIN voluntario_texto t USING (texto_id) WHERE p.versao_id = ? ORDER BY p.ordem", [$versaoId]) as $p) {
            if (!Fatos::doPerfil($p['fato'])) { // A form from before the profile: see montar().
                $secoes[(int) $p['secao_id']]['perguntas'][] = [
                    'codigo' => $p['codigo'], 'tipo' => $p['tipo'], 'enunciado' => $p['enunciado'], 'ajuda' => $p['ajuda'], 'obrigatoria' => (bool) $p['obrigatoria'], 'so_se' => self::json($p['so_se']), 'limites' => self::json($p['limites']),
                    'opcoes' => $opcoes[(int) $p['pergunta_id']] ?? null, 'opcoes_de' => $p['opcoes_de'], 'rodada' => $p['rodada_codigo'], 'fato' => $p['fato'], 'sensivel' => (bool) $p['sensivel'], 'texto' => $p['texto'],
                ];
            }
        }
        return array_values(array_filter($secoes, static fn(array $s) => $s['perguntas'] !== []));
    }

    /** The same questions as the published version of another form, under a code of its own, and published. */
    public function copiar(int $formularioId, string $programaId, string $codigo, ?int $autorId): void
    {
        $nome = (string) $this->banco->valor('SELECT nome FROM voluntario_formulario WHERE formulario_id = ?', [$formularioId]);
        $this->publicar($this->salvar($programaId, $codigo, $nome, $this->definicao($this->versaoAtual($formularioId)), $autorId), $autorId);
    }

    /**
     * The code of the campaign's own copy of a form, which is made when there
     * is none. "inscricao" is "inscricao-nacional-2028" in nacional-2028. One
     * that is already the campaign's is not copied again.
     *
     * @param array<string, mixed> $campanha its row
     */
    public function paraCampanha(int $formularioId, array $campanha, ?int $autorId): string
    {
        [$programa, $sufixo] = [(string) $campanha['programa_id'], "-{$campanha['codigo']}"];
        $antigo = (string) $this->banco->valor('SELECT codigo FROM voluntario_formulario WHERE formulario_id = ?', [$formularioId]);
        // Which campaign's copy is it? The longest code it ends with. Its part of the name is taken off.
        $de = $this->banco->valor("SELECT codigo FROM voluntario_campanha WHERE programa_id = ? AND ? LIKE CONCAT('%-', codigo) ORDER BY LENGTH(codigo) DESC LIMIT 1", [$programa, $antigo]);
        $base = $de !== null && str_ends_with($antigo, "-$de") ? substr($antigo, 0, -strlen("-$de")) : $antigo;
        $codigo = strlen("$base$sufixo") <= 40 ? "$base$sufixo" : rtrim(substr($base, 0, 12), '-') . '-' . substr(hash('sha256', "$base$sufixo"), 0, 8) . substr($sufixo, 0, 19);
        if ($this->banco->valor('SELECT 1 FROM voluntario_formulario WHERE programa_id = ? AND codigo = ?', [$programa, $codigo]) === null) {
            $this->copiar($formularioId, $programa, $codigo, $autorId);
        }
        return $codigo;
    }

    /**
     * The same questions, with another version of a text to accept. It is a
     * new version of the form: who already answered stays with the one they saw.
     *
     * @param string $texto "codigo@versao"
     * @throws Recusado ESTADO: somebody left a draft of this form, which would be published with it
     */
    public function trocarTexto(int $formularioId, int $deTextoId, string $texto, ?int $autorId): void
    {
        $f = $this->banco->linha('SELECT programa_id, codigo, nome FROM voluntario_formulario WHERE formulario_id = ? FOR UPDATE', [$formularioId]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Formulário não encontrado.');
        if ($this->banco->valor('SELECT 1 FROM voluntario_formulario_versao WHERE formulario_id = ? AND publicada_em IS NULL', [$formularioId]) !== null) {
            throw new Recusado(Recusado::ESTADO, "O formulário \"{$f['nome']}\" tem mudanças que ainda não foram publicadas. Publique-as antes, pelo arquivo do evento.");
        }
        $velho = $this->textos->ler($deTextoId);
        $secoes = $this->definicao($this->versaoAtual($formularioId));
        foreach ($secoes as &$secao) {
            foreach ($secao['perguntas'] as &$p) {
                $p['texto'] = $p['texto'] === "{$velho['codigo']}@{$velho['versao']}" ? $texto : $p['texto'];
            }
            unset($p);
        }
        unset($secao);
        $this->publicar($this->salvar((string) $f['programa_id'], $f['codigo'], $f['nome'], $secoes, $autorId), $autorId);
    }

    /** From now on the version never changes, and the form is shown with it. */
    public function publicar(int $versaoId, ?int $autorId): void
    {
        $formularioId = (int) $this->banco->valor('SELECT formulario_id FROM voluntario_formulario_versao WHERE versao_id = ?', [$versaoId]);
        $this->registro->mudanca(Assunto::FORMULARIO, $formularioId, Quem::usuario($autorId), fn() => $this->banco->executar('UPDATE voluntario_formulario_versao SET publicada_em = ? WHERE versao_id = ? AND publicada_em IS NULL', [$this->agora(), $versaoId]));
    }

    /** In the program, or the nearest one above it. */
    public function id(string $programaId, string $codigo): int
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $id = $this->banco->valor('SELECT formulario_id FROM voluntario_formulario WHERE programa_id = ? AND codigo = ?', [$programa, $codigo]);
            if ($id !== null) {
                return (int) $id;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, "Não existe o formulário \"$codigo\".");
    }

    /** The version shown now: the newest published one. */
    public function versaoAtual(int $formularioId): int
    {
        return (int) ($this->banco->valor('SELECT versao_id FROM voluntario_formulario_versao WHERE formulario_id = ? AND publicada_em IS NOT NULL ORDER BY numero DESC LIMIT 1', [$formularioId])
            ?? throw new Recusado(Recusado::ESTADO, 'O formulário ainda não foi publicado.'));
    }

    /**
     * A version as it is shown in this campaign: options taken from the round
     * are there, by name, and so are the days each question may use. Without
     * a campaign, the form cannot name a round.
     *
     * @return array{versao_id: int, secoes: list<array<string, mixed>>}
     */
    public function montar(int $versaoId, ?int $campanhaId = null): array
    {
        $secoes = [];
        foreach ($this->banco->linhas('SELECT secao_id, titulo, ajuda, so_se FROM voluntario_secao WHERE versao_id = ? ORDER BY ordem', [$versaoId]) as $s) {
            $secoes[(int) $s['secao_id']] = ['titulo' => $s['titulo'], 'ajuda' => $s['ajuda'], 'so_se' => self::json($s['so_se']), 'perguntas' => []];
        }
        $opcoes = [];
        foreach ($this->banco->linhas('SELECT o.pergunta_id, o.codigo, o.rotulo FROM voluntario_pergunta_opcao o JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.versao_id = ? ORDER BY o.pergunta_id, o.ordem', [$versaoId]) as $o) {
            $opcoes[(int) $o['pergunta_id']][] = ['codigo' => $o['codigo'], 'rotulo' => $o['rotulo']];
        }
        foreach ($this->banco->linhas('SELECT * FROM voluntario_pergunta WHERE versao_id = ? ORDER BY ordem', [$versaoId]) as $p) {
            if (Fatos::doPerfil($p['fato'])) {
                continue; // A form from before the profile. Asked here, a CPF would be stored as an ordinary answer, readable.
            }
            $id = (int) $p['pergunta_id'];
            $rodada = $p['rodada_codigo'] === null ? null : $this->rodadaDaCampanha($campanhaId, $p['rodada_codigo']);
            $secoes[(int) $p['secao_id']]['perguntas'][] = [
                'pergunta_id' => $id, 'codigo' => $p['codigo'], 'tipo' => $p['tipo'], 'enunciado' => $p['enunciado'], 'ajuda' => $p['ajuda'],
                'obrigatoria' => (bool) $p['obrigatoria'], 'so_se' => self::json($p['so_se']), 'limites' => self::json($p['limites']),
                'opcoes' => match ($p['opcoes_de']) {
                    null => $opcoes[$id] ?? null,
                    'atividades' => $this->atividades((int) $rodada['rodada_id']),
                    'rodadas' => $this->rodadasAbertas($campanhaId),
                },
                'fato' => $p['fato'], 'sensivel' => (bool) $p['sensivel'],
                'texto' => $p['texto_id'] === null ? null : $this->textos->ler((int) $p['texto_id']),
                'rodada_id' => $rodada === null ? null : (int) $rodada['rodada_id'], 'primeiro_dia' => $rodada['inicio'] ?? null, 'ultimo_dia' => $rodada['fim'] ?? null,
            ];
        }
        return ['versao_id' => $versaoId, 'secoes' => array_values($secoes)];
    }

    /** @return list<array<string, mixed>> the questions, without the sections, each with "condicoes": its section's and its own */
    public static function perguntas(array $formulario): array
    {
        $todas = [];
        foreach ($formulario['secoes'] as $s) {
            foreach ($s['perguntas'] as $p) {
                $todas[] = $p + ['condicoes' => array_values(array_filter([$s['so_se'], $p['so_se']]))];
            }
        }
        return $todas;
    }

    /** What the volunteer may choose, with the names of what is above, as in "Projeto › Suspensão". Each one comes right after what it is under. */
    private function atividades(int $rodadaId): array
    {
        $abaixo = [];
        $linhas = $this->banco->linhas(
            'SELECT a.atividade_id, a.parent_id, k.codigo, COALESCE(a.nome, k.nome) AS nome, a.mostrar_ao_voluntario FROM voluntario_atividade a
             JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? ORDER BY a.ordem, k.ordem, a.atividade_id',
            [$rodadaId]
        );
        foreach ($linhas as $l) {
            $abaixo[(int) $l['parent_id']][] = $l; // 0: at the top.
        }
        $descer = static function (int $id, string $caminho) use (&$descer, $abaixo): array {
            $opcoes = [];
            foreach ($abaixo[$id] ?? [] as $l) {
                $nome = $caminho . $l['nome'];
                if ($l['mostrar_ao_voluntario']) {
                    $opcoes[] = ['codigo' => $l['codigo'], 'rotulo' => mb_substr($nome, 0, 200)];
                }
                $opcoes = [...$opcoes, ...$descer((int) $l['atividade_id'], "$nome › ")];
            }
            return $opcoes;
        };
        return $descer(0, '');
    }

    private function rodadasAbertas(?int $campanhaId): array
    {
        return $this->banco->linhas("SELECT codigo, nome AS rotulo FROM voluntario_rodada WHERE campanha_id = ? AND estado = 'aberta' ORDER BY ordem, rodada_id", [$campanhaId]);
    }

    private function rodadaDaCampanha(?int $campanhaId, string $codigo): array
    {
        if ($campanhaId === null) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Este formulário pergunta sobre a parte \"$codigo\", então só serve para a inscrição em um evento.");
        }
        return $this->banco->linha('SELECT rodada_id, inicio, fim FROM voluntario_rodada WHERE campanha_id = ? AND codigo = ?', [$campanhaId, $codigo])
            ?? throw new Recusado(Recusado::NAO_EXISTE, "O formulário usa a parte \"$codigo\", que o evento não tem.");
    }

    private function gravarPerguntas(int $versaoId, array $secoes): void
    {
        $json = static fn(?array $v) => $v === null ? null : json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $ordem = 0;
        foreach ($secoes as $i => $s) {
            $secaoId = $this->banco->inserir('voluntario_secao', ['versao_id' => $versaoId, 'ordem' => $i + 1, 'titulo' => $s['titulo'], 'ajuda' => $s['ajuda'], 'so_se' => $json($s['so_se'])]);
            foreach ($s['perguntas'] as $p) {
                $perguntaId = $this->banco->inserir('voluntario_pergunta', [
                    'versao_id' => $versaoId, 'secao_id' => $secaoId, 'ordem' => ++$ordem, 'codigo' => $p['codigo'], 'tipo' => $p['tipo'], 'enunciado' => $p['enunciado'], 'ajuda' => $p['ajuda'],
                    'obrigatoria' => $p['obrigatoria'], 'so_se' => $json($p['so_se']), 'limites' => $json($p['limites']), 'opcoes_de' => $p['opcoes_de'], 'fato' => $p['fato'],
                    'rodada_codigo' => $p['rodada'], 'sensivel' => $p['sensivel'], 'texto_id' => $p['texto_id'],
                ]);
                foreach ($p['opcoes'] ?? [] as $j => $o) {
                    $this->banco->inserir('voluntario_pergunta_opcao', ['pergunta_id' => $perguntaId, 'ordem' => $j + 1, 'codigo' => $o['codigo'], 'rotulo' => $o['rotulo']]);
                }
            }
        }
    }

    /** The areas of expertise are one list for everybody: an option must be one of them. */
    private static function json(?string $texto): ?array
    {
        return $texto === null ? null : json_decode($texto, true, 32, JSON_THROW_ON_ERROR);
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
