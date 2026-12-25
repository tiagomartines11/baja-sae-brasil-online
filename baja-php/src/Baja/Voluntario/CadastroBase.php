<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Importacao\Json;

/**
 * Loads a program's lists, campaigns and rounds from a JSON file, until the
 * screens exist (BAJAAPP-119). An example is in
 * scripts/voluntarios-exemplos/cadastro-base.json.
 *
 * Everything is found by its code: loading the same file again changes
 * nothing, and loading it with a new name updates the name. Nothing is ever
 * deleted.
 */
final class CadastroBase
{
    public function __construct(private Servicos $s)
    {
    }

    /** @return array<string, int> what the file has => how many */
    public function carregar(array $dados, ?int $autorId): array
    {
        Json::bloco($dados, 'cadastro', ['programa'], ['cargos', 'credenciais', 'tipos_vinculo', 'funcoes_comite', 'comites', 'areas', 'atividades', 'campanhas']);
        $programa = (string) $dados['programa'];
        if ($this->s->banco->valor('SELECT 1 FROM programa WHERE programa_id = ?', [$programa]) === null) {
            throw new Recusado(Recusado::NAO_EXISTE, "Não existe o programa $programa.");
        }
        return $this->s->banco->transacao(function () use ($dados, $programa, $autorId): array {
            $contagem = [
                'cargos' => $this->lista('cargo', $programa, $dados['cargos'] ?? [], ['ordem', 'inicial_para', 'ativo']),
                'credenciais' => $this->lista('tipo_credencial', $programa, $dados['credenciais'] ?? [], ['ativo']),
                'tipos_vinculo' => $this->lista('tipo_vinculo', null, $dados['tipos_vinculo'] ?? [], ['conflita', 'ativo']),
                'funcoes_comite' => $this->lista('comite_funcao', null, $dados['funcoes_comite'] ?? [], ['ordem', 'ativo']),
                'comites' => $this->lista('comite', $programa, $dados['comites'] ?? [], ['abrangencia', 'ativo'], ['abrangencia']),
                'areas' => 0,
                'atividades' => $this->lista('atividade_catalogo', $programa, $dados['atividades'] ?? [], ['ordem', 'ativo']),
                'campanhas' => 0, 'rodadas' => 0,
            ];
            foreach ($dados['areas'] ?? [] as $nome) {
                if ($this->s->banco->valor('SELECT 1 FROM area_atuacao WHERE nome = ?', [$nome]) === null) {
                    $this->s->banco->inserir('area_atuacao', ['nome' => $nome]);
                }
                $contagem['areas']++;
            }
            foreach ($dados['campanhas'] ?? [] as $c) {
                Json::bloco($c, 'campanhas', ['codigo', 'nome', 'rodadas'], ['abre_em', 'fecha_em']);
                $campanhaId = $this->s->rodadas->salvarCampanha($programa, $c['codigo'], $c['nome'], $c['abre_em'] ?? null, $c['fecha_em'] ?? null, $autorId);
                $contagem['campanhas']++;
                foreach ($c['rodadas'] as $r) {
                    $this->rodada($programa, $campanhaId, $r);
                    $contagem['rodadas']++;
                }
            }
            return $contagem;
        });
    }

    /** One list, and what is under each item ("filhos"), at any depth. */
    private function lista(string $lista, ?string $programa, array $itens, array $opcionais, array $obrigatorias = [], ?string $acima = null): int
    {
        $emArvore = in_array($lista, ['atividade_catalogo', 'comite'], true);
        $quantos = 0;
        foreach ($itens as $item) {
            if ($lista === 'cargo') {
                $item += ['inicial_para' => null]; // Taking the key out of the file takes the setting away.
            }
            Json::bloco($item, $lista, ['codigo', 'nome', ...$obrigatorias], [...$opcionais, ...($emArvore ? ['filhos'] : [])]);
            $this->s->cadastros->salvar($lista, $programa, $item['codigo'], array_diff_key($item, ['codigo' => 0, 'filhos' => 0]), $acima);
            $quantos += 1 + $this->lista($lista, $programa, $item['filhos'] ?? [], $opcionais, $obrigatorias, $item['codigo']);
        }
        return $quantos;
    }

    private function rodada(string $programa, int $campanhaId, array $r): void
    {
        Json::bloco($r, 'rodadas', ['codigo', 'nome', 'conclusao', 'inicio', 'fim'], ['ordem', 'limite_pessoas', 'aprovacoes_necessarias', 'evento', 'clonar_de', 'atividades']);
        $rodadaId = $this->s->rodadas->salvarRodada($campanhaId, $r['codigo'], $r);
        if (isset($r['evento'])) {
            $this->s->rodadas->vincularEvento($rodadaId, $r['evento']);
        }
        if (isset($r['clonar_de'])) {
            [$campanha, $rodada] = explode('/', $r['clonar_de'], 2) + [1 => ''];
            $this->s->rodadas->clonarAtividades($this->s->rodadas->idDaRodada($campanha, $rodada), $rodadaId);
        }
        foreach ($r['atividades'] ?? [] as $a) {
            $a = is_string($a) ? ['codigo' => $a] : $a;
            Json::bloco($a, 'atividades da rodada', ['codigo'], ['nome', 'ordem', 'mostrar_ao_voluntario', 'avalia_equipes', 'prova_id', 'fila_id']);
            $this->s->rodadas->salvarAtividade($rodadaId, $this->s->cadastros->idDoCodigo('atividade_catalogo', $programa, $a['codigo']), $a);
        }
    }
}
