<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;

/** Where they work, and the areas they know (BAJAAPP-135). Nothing here is required. */
final class CartaoTrabalho implements Cartao
{
    public function __construct(private Banco $banco, private Pessoas $pessoas)
    {
    }

    public function codigo(): string
    {
        return 'trabalho';
    }

    public function campos(): array
    {
        return ['empresa' => ['empresa'], 'cidade' => ['cidade'], 'areas' => ['areas'], 'outras_areas' => ['outras_areas']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $d = $this->pessoas->dados($pessoaId);
        $registros = $this->pessoas->registros($pessoaId);
        return [
            'empresa' => $d['empresa'], 'cidade' => $d['empresa_cidade'],
            'areas' => $this->banco->coluna('SELECT DISTINCT nome FROM pessoa_area JOIN area_atuacao USING (area_id) WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY nome', $registros),
            // Not in the list, and in their own words.
            'outras_areas' => $d['outras_areas'],
        ];
    }

    public function opcoes(string $programaId): array
    {
        return ['opcoes_areas' => $this->banco->coluna('SELECT nome FROM area_atuacao WHERE ativo = 1 ORDER BY nome')];
    }

    public function vazio(array $dados): bool
    {
        return $dados['empresa'] === null && $dados['cidade'] === null && $dados['areas'] === [] && $dados['outras_areas'] === null;
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        return [];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        $atual = $this->ler($pessoaId, $programaId);
        $v = Entrada::todas([
            'empresa' => static fn() => Entrada::linha($dados['empresa'] ?? null, 'empresa', Pessoas::CAMPOS['empresa']),
            'cidade' => static fn() => Entrada::linha($dados['cidade'] ?? null, 'cidade', Pessoas::CAMPOS['empresa_cidade']),
            // One they already had may have left the list since.
            'areas' => fn() => self::areas($dados['areas'] ?? [], [...$this->opcoes($programaId)['opcoes_areas'], ...$atual['areas']]),
            'outras_areas' => static fn() => Entrada::linha($dados['outras_areas'] ?? null, 'outras_areas', Pessoas::CAMPOS['outras_areas']),
        ]);
        // Only what was sent.
        $colunas = array_intersect_key(['empresa' => 'empresa', 'cidade' => 'empresa_cidade', 'outras_areas' => 'outras_areas'], $dados);
        $this->pessoas->definir($pessoaId, array_combine($colunas, array_intersect_key($v, $colunas)));
        if (array_key_exists('areas', $dados)) {
            $registros = $this->pessoas->registros($pessoaId);
            $this->banco->executar('DELETE FROM pessoa_area WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
            foreach ($v['areas'] as $area) {
                $this->banco->executar('INSERT INTO pessoa_area (pessoa_id, area_id) SELECT ?, area_id FROM area_atuacao WHERE nome = ?', [$registros[0], $area]);
            }
        }
        return [];
    }

    /** @return string[] */
    private static function areas(mixed $escolhidas, array $lista): array
    {
        $escolhidas = array_values(array_unique(Entrada::lista($escolhidas, 'areas', 100), SORT_REGULAR));
        foreach ($escolhidas as $area) {
            if (!in_array($area, $lista, true)) {
                throw Entrada::erro('areas', 'Escolha as áreas da lista.');
            }
        }
        return $escolhidas;
    }
}
