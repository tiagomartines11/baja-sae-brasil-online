<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * Texts people are shown, accept or sign (table voluntario_texto,
 * BAJAAPP-119): the privacy notice, a consent, the volunteer agreement.
 *
 * A version never changes, because "Ana accepted version 2" must mean the
 * same words for ever. Another wording is another version.
 *
 * A text is kept here ("corpo"), or published elsewhere ("endereco"), or both:
 * the rules for volunteers have a summary here and a link to the whole.
 * The privacy notice is SAE's own, at a fixed address; its version is the
 * date written on it.
 */
final class Textos
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros)
    {
    }

    /** @param array{titulo: string, corpo?: ?string, endereco?: ?string} $dados */
    public function salvar(string $programaId, string $codigo, string $versao, array $dados, ?int $autorId): int
    {
        $dados += ['corpo' => null, 'endereco' => null];
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $codigo) !== 1 || trim($versao) === '' || mb_strlen($versao) > 20 || trim($dados['titulo']) === '' || mb_strlen($dados['titulo']) > 200) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Um texto precisa de código, versão (até 20 caracteres) e título.');
        }
        if (($dados['corpo'] === null && $dados['endereco'] === null) || strlen((string) $dados['corpo']) > 60000) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Texto $codigo: escreva \"corpo\", \"endereco\" ou os dois.");
        }
        if ($dados['endereco'] !== null && !Itens::enderecoWeb($dados['endereco'])) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Texto $codigo: o endereço precisa começar com https://.");
        }
        $valores = ['titulo' => $dados['titulo'], 'endereco' => $dados['endereco'], 'corpo' => $dados['corpo']];
        $atual = $this->banco->linha('SELECT texto_id, titulo, endereco, corpo FROM voluntario_texto WHERE programa_id = ? AND codigo = ? AND versao = ?', [$programaId, $codigo, $versao]);
        if ($atual === null) {
            return $this->banco->inserir('voluntario_texto', ['programa_id' => $programaId, 'codigo' => $codigo, 'versao' => $versao] + $valores + ['autor_id' => $autorId, 'criado_em' => $this->agora()]);
        }
        if (array_diff_key($atual, ['texto_id' => 0]) !== $valores) {
            throw new Recusado(Recusado::EM_USO, "O texto $codigo já tem uma versão \"$versao\" com outro conteúdo. Uma versão nunca muda: use outra.");
        }
        return (int) $atual['texto_id'];
    }

    /** The newest version, or the one asked for ("codigo" or "codigo@versao"), in the program or the nearest one above it. */
    public function id(string $programaId, string $codigo): int
    {
        [$nome, $versao] = explode('@', $codigo, 2) + [1 => null];
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $id = $this->banco->valor(
                'SELECT texto_id FROM voluntario_texto WHERE programa_id = ? AND codigo = ?' . ($versao === null ? '' : ' AND versao = ?') . ' ORDER BY texto_id DESC LIMIT 1',
                [$programa, $nome, ...($versao === null ? [] : [$versao])]
            );
            if ($id !== null) {
                return (int) $id;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, "Não existe o texto \"$codigo\".");
    }

    /** @return array<string, mixed> texto_id, codigo, versao, titulo, endereco, corpo */
    public function ler(int $textoId): array
    {
        return $this->banco->linha('SELECT texto_id, codigo, versao, titulo, endereco, corpo FROM voluntario_texto WHERE texto_id = ?', [$textoId])
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'Texto não encontrado.');
    }

    /** @param string $tipo ciencia (was shown it), aceite or consentimento */
    public function registrar(int $pessoaId, int $textoId, string $tipo, ?int $inscricaoId): void
    {
        $jaTem = $this->banco->valor(
            'SELECT 1 FROM voluntario_aceite WHERE pessoa_id = ? AND texto_id = ? AND tipo = ? AND inscricao_id <=> ? AND retirado_em IS NULL LIMIT 1',
            [$pessoaId, $textoId, $tipo, $inscricaoId]
        );
        if ($jaTem === null) {
            $this->banco->inserir('voluntario_aceite', ['pessoa_id' => $pessoaId, 'texto_id' => $textoId, 'inscricao_id' => $inscricaoId, 'tipo' => $tipo, 'criado_em' => $this->agora()]);
        }
    }

    /**
     * Did this person accept this very version? And, if not, an earlier one?
     *
     * @param int[] $registros of the person (Pessoas::registros())
     * @return array{aceita: bool, mudaram: bool}
     */
    public function aceitas(array $registros, int $textoId): array
    {
        $versoes = $this->banco->coluna(
            "SELECT DISTINCT a.texto_id FROM voluntario_aceite a JOIN voluntario_texto t USING (texto_id) JOIN voluntario_texto este ON este.programa_id = t.programa_id AND este.codigo = t.codigo
             WHERE este.texto_id = ? AND a.tipo = 'aceite' AND a.retirado_em IS NULL AND a.pessoa_id IN (" . Banco::marcas($registros) . ')',
            [$textoId, ...$registros]
        );
        $aceita = in_array($textoId, array_map(intval(...), $versoes), true);
        return ['aceita' => $aceita, 'mudaram' => !$aceita && $versoes !== []];
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
