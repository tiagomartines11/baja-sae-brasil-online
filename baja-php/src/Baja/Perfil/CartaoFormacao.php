<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Validacao\Ano;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * Education (BAJAAPP-135): a list, saved whole. Level, school, finished or not,
 * and the year are required; the course is not.
 *
 * A course or a school of the lists (ListasFormacao) is kept as the list
 * writes it, with its code. Any other text is kept as the person wrote it.
 *
 * "Ensino médio" is no longer a level to choose (BAJAAPP-141). Whoever has it on
 * file keeps it, and needs no school for it.
 *
 * Saving the same list again is "Continua igual". It is asked when only an
 * import said it, and once a year when the course should be over by now.
 */
final class CartaoFormacao implements Cartao
{
    private const MAXIMO = 10;
    /** Levels nobody can choose any more. */
    private const ANTIGOS = ['medio' => 0];
    private const SEM_ESCOLA = 'Escreva a escola ou a universidade.';
    private const TAMANHO = ['curso' => 120, 'escola' => 200];

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private ListasFormacao $listas)
    {
    }

    public function codigo(): string
    {
        return 'formacao';
    }

    public function campos(): array
    {
        return ['formacoes' => ['formacoes', 'confirmada']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $formacoes = [];
        $confirmada = true;
        foreach ($this->banco->linhas('SELECT nivel, curso, escola, concluida, ano_conclusao, confirmada_em FROM pessoa_formacao WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY formacao_id', $registros) as $f) {
            $uma = [
                'nivel' => $f['nivel'], 'curso' => $f['curso'], 'escola' => $f['escola'],
                'concluida' => $f['concluida'] === null ? null : (bool) $f['concluida'], 'ano' => $f['ano_conclusao'] === null ? null : (int) $f['ano_conclusao'],
            ];
            $passou = $uma['concluida'] === false && $uma['ano'] !== null && $uma['ano'] < $this->esteAno();
            $confirmada = $confirmada && $f['confirmada_em'] !== null && (!$passou || (int) substr($f['confirmada_em'], 0, 4) === $this->esteAno());
            if (!in_array($uma, $formacoes, true)) { // The same one on two joined records.
                $formacoes[] = $uma;
            }
        }
        return ['formacoes' => $formacoes, 'confirmada' => $formacoes !== [] && $confirmada];
    }

    public function opcoes(string $programaId): array
    {
        $lista = static fn(array $niveis) => array_map(static fn(string $c, string $r) => ['codigo' => $c, 'rotulo' => $r], array_keys($niveis), $niveis);
        return ['niveis' => $lista(array_diff_key(FichaPessoa::NIVEIS, self::ANTIGOS)), 'niveis_antigos' => $lista(array_intersect_key(FichaPessoa::NIVEIS, self::ANTIGOS))];
    }

    public function vazio(array $dados): bool
    {
        return $dados['formacoes'] === [];
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        if ($dados['formacoes'] === []) {
            return ['formacoes' => ['motivo' => self::FALTA, 'mensagem' => 'Escreva a sua formação.']];
        }
        $problemas = [];
        foreach ($dados['formacoes'] as $i => $f) {
            if ($f['escola'] === null && !isset(self::ANTIGOS[$f['nivel']])) {
                $problemas["formacoes.$i.escola"] = ['motivo' => self::FALTA, 'mensagem' => self::SEM_ESCOLA];
            }
            if ($f['concluida'] === null) {
                $problemas["formacoes.$i.concluida"] = ['motivo' => self::FALTA, 'mensagem' => 'Diga se você já concluiu.'];
            }
            $erro = $f['concluida'] === null && $f['ano'] !== null ? null : $this->erroNoAno((string) $f['ano'], $f['concluida'] ?? false, jaEstava: true);
            if ($erro !== null) {
                $problemas["formacoes.$i.ano"] = ['motivo' => $f['ano'] === null ? self::FALTA : self::CORRIGIR, 'mensagem' => $erro];
            }
        }
        return $problemas !== [] || $dados['confirmada'] ? $problemas : ['formacoes' => ['motivo' => self::CONFIRMAR, 'mensagem' => 'Confira se a sua formação continua igual.']];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        if (!array_key_exists('formacoes', $dados)) {
            return [];
        }
        $atuais = $this->ler($pessoaId, $programaId)['formacoes'];
        $novas = $erros = [];
        foreach (Entrada::lista($dados['formacoes'], 'formacoes', self::MAXIMO) as $i => $f) {
            try {
                $nova = $this->comNomesDasListas($programaId, $this->uma(is_array($f) ? $f : [], "formacoes.$i", $atuais));
                if (in_array($nova, $novas, true)) {
                    throw Entrada::erro("formacoes.$i.nivel", 'Esta formação está duas vezes na lista.');
                }
                $novas[] = $nova;
            } catch (RespostasInvalidas $e) {
                $erros += $e->erros;
            }
        }
        if ($erros !== []) {
            throw new RespostasInvalidas($erros);
        }
        $registros = $this->pessoas->registros($pessoaId);
        $this->banco->executar('DELETE FROM pessoa_formacao WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
        foreach ($novas as $f) {
            $this->banco->inserir('pessoa_formacao', [
                'pessoa_id' => $registros[0], 'nivel' => $f['nivel'], 'curso' => $f['curso'], 'curso_codigo' => $this->listas->curso($programaId, $f['curso'])['codigo'] ?? null,
                'escola' => $f['escola'], 'escola_codigo' => $this->listas->escola($f['escola'])['codigo'] ?? null, 'ano_conclusao' => $f['ano'], 'concluida' => (int) $f['concluida'],
                'confirmada_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
            ]);
        }
        return [];
    }

    /** "engenharia mecanica" becomes "Engenharia Mecânica", when that is in the list. */
    private function comNomesDasListas(string $programaId, #[\SensitiveParameter] array $f): array
    {
        return array_replace($f, ['curso' => $this->listas->curso($programaId, $f['curso'])['nome'] ?? $f['curso'], 'escola' => $this->listas->escola($f['escola'])['nome'] ?? $f['escola']]);
    }

    /** @return array{nivel: string, curso: ?string, escola: ?string, concluida: bool, ano: int} */
    private function uma(#[\SensitiveParameter] array $f, string $onde, array $atuais): array
    {
        $nivel = $f['nivel'] ?? null;
        $concluida = $f['concluida'] ?? null;
        $antigo = is_string($nivel) && isset(self::ANTIGOS[$nivel]) && in_array($nivel, array_column($atuais, 'nivel'), true);
        $podeSer = $antigo || (is_string($nivel) && isset(array_diff_key(FichaPessoa::NIVEIS, self::ANTIGOS)[$nivel]));
        $v = Entrada::todas([
            'nivel' => static fn() => $podeSer ? $nivel : throw Entrada::erro("$onde.nivel", 'Escolha o nível.'),
            'curso' => static fn() => Entrada::linha($f['curso'] ?? null, "$onde.curso", self::TAMANHO['curso']),
            'escola' => static fn() => Entrada::linha($f['escola'] ?? null, "$onde.escola", self::TAMANHO['escola']) ?? ($antigo ? null : throw Entrada::erro("$onde.escola", self::SEM_ESCOLA)),
            'concluida' => static fn() => is_bool($concluida) ? $concluida : throw Entrada::erro("$onde.concluida", 'Diga se você já concluiu.'),
            'ano' => static fn() => Entrada::texto($f['ano'] ?? null, "$onde.ano"),
        ]);
        $igual = in_array(['ano' => ctype_digit($v['ano']) ? (int) $v['ano'] : null] + $v, array_map(static fn(array $a) => ['ano' => $a['ano']] + $a, $atuais));
        $erro = $this->erroNoAno($v['ano'], $v['concluida'], $igual);
        return $erro === null ? ['ano' => (int) $v['ano']] + $v : throw Entrada::erro("$onde.ano", $erro);
    }

    /** @param bool $jaEstava "I finish in 2026", still true in 2027: for one that was already there, only the person can say */
    private function erroNoAno(string $ano, bool $concluida, bool $jaEstava): ?string
    {
        return $jaEstava && !$concluida && ctype_digit($ano) && (int) $ano < $this->esteAno()
            ? Ano::deFormacao($ano, true, $this->esteAno())->erro // Only too far back is wrong.
            : Ano::deFormacao($ano, $concluida, $this->esteAno())->erro;
    }

    private function esteAno(): int
    {
        return (int) $this->relogio->now()->format('Y');
    }
}
