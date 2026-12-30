<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Recusado;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Voluntario\Importacao\Json;

/**
 * Loads a program's lists, texts, forms, e-mails, campaigns and rounds from a
 * JSON file, until the screens exist (BAJAAPP-119). Examples are in
 * scripts/voluntarios-exemplos/: cadastro-base.json and inscricao.json.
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

    /**
     * @param string|null $sha256 the file's own fingerprint, for the record of every change; null: it did not come from a file, and this is the one of $dados
     * @return array<string, int> what the file has => how many
     */
    public function carregar(array $dados, ?int $autorId, ?string $sha256 = null): array
    {
        Json::bloco($dados, 'cadastro', ['programa'], ['cargos', 'credenciais', 'tipos_vinculo', 'funcoes_comite', 'comites', 'areas', 'cursos', 'atividades', 'textos', 'formularios', 'emails', 'remetente', 'retencao', 'cadastro', 'campanhas']);
        $programa = (string) $dados['programa'];
        if ($this->s->banco->valor('SELECT 1 FROM programa WHERE programa_id = ?', [$programa]) === null) {
            throw new Recusado(Recusado::NAO_EXISTE, "Não existe o programa $programa.");
        }
        return $this->s->registro->arquivo($programa, $sha256 ?? hash('sha256', json_encode($dados, JSON_THROW_ON_ERROR)), Quem::usuario($autorId), function () use ($dados, $programa, $autorId): array {
            $contagem = [
                'cargos' => $this->lista('cargo', $programa, $dados['cargos'] ?? [], $autorId, ['ordem', 'inicial_para', 'ativo']),
                'credenciais' => $this->lista('tipo_credencial', $programa, $dados['credenciais'] ?? [], $autorId, ['ativo']),
                'tipos_vinculo' => $this->lista('tipo_vinculo', null, $dados['tipos_vinculo'] ?? [], $autorId, ['ativo']),
                'funcoes_comite' => $this->lista('comite_funcao', null, $dados['funcoes_comite'] ?? [], $autorId, ['ordem', 'ativo']),
                'comites' => $this->lista('comite', $programa, $dados['comites'] ?? [], $autorId, ['abrangencia', 'ativo'], ['abrangencia']),
                'areas' => 0,
                'cursos' => $this->lista('curso', $programa, array_map(self::comSiglas(...), $dados['cursos'] ?? []), $autorId, ['siglas', 'ordem', 'ativo']),
                'atividades' => $this->lista('atividade_catalogo', $programa, $dados['atividades'] ?? [], $autorId, ['pede_qual', 'ordem', 'ativo']),
                'textos' => 0, 'formularios' => 0, 'emails' => 0, 'retencao' => 0, 'campanhas' => 0, 'rodadas' => 0, 'itens' => 0,
            ];
            foreach ($dados['areas'] ?? [] as $nome) {
                if ($this->s->banco->valor('SELECT 1 FROM area_atuacao WHERE nome = ?', [$nome]) === null) {
                    $this->s->registro->mudanca(Assunto::AREA, null, Quem::usuario($autorId), fn(): int => $this->s->banco->inserir('area_atuacao', ['nome' => $nome]));
                }
                $contagem['areas']++;
            }
            foreach ($dados['textos'] ?? [] as $t) {
                Json::bloco($t, 'textos', ['codigo', 'versao', 'titulo'], ['endereco', 'corpo']);
                $this->s->textos->salvar($programa, $t['codigo'], $t['versao'], ['corpo' => self::corpo($t['corpo'] ?? null)] + $t, $autorId);
                $contagem['textos']++;
            }
            foreach ($dados['formularios'] ?? [] as $f) {
                Json::bloco($f, 'formularios', ['codigo', 'nome', 'secoes'], ['publicar']);
                $versaoId = $this->s->formularios->salvar($programa, $f['codigo'], $f['nome'], $f['secoes'], $autorId);
                if ($f['publicar'] ?? false) {
                    $this->s->formularios->publicar($versaoId, $autorId);
                }
                $contagem['formularios']++;
            }
            foreach ($dados['emails'] ?? [] as $e) {
                Json::bloco($e, 'emails', ['codigo', 'assunto', 'corpo']);
                $this->s->modelos->salvar($programa, $e['codigo'], $e['assunto'], (string) self::corpo($e['corpo']), $autorId);
                $contagem['emails']++;
            }
            if (isset($dados['remetente'])) {
                Json::bloco($dados['remetente'], 'remetente', ['nome', 'responder_a']);
                $this->s->modelos->salvarRemetente($programa, $dados['remetente']['nome'], $dados['remetente']['responder_a'], $autorId);
            }
            foreach ($dados['retencao'] ?? [] as $tipo => $dias) {
                $this->s->retencao->definir((string) $tipo, is_int($dias) ? $dias : 0, $autorId);
                $contagem['retencao']++;
            }
            if (isset($dados['cadastro'])) {
                Json::bloco($dados['cadastro'], 'cadastro', ['privacidade'], ['contas_confirmadas_desde', 'regras', 'foto']);
                $this->s->programas->configurar($programa, $dados['cadastro']['privacidade'], $dados['cadastro']['contas_confirmadas_desde'] ?? null, $autorId, $dados['cadastro']['regras'] ?? null, $dados['cadastro']['foto'] ?? null);
            }
            foreach ($dados['campanhas'] ?? [] as $c) {
                Json::bloco($c, 'campanhas', ['codigo', 'nome', 'rodadas'], ['evento_nome', 'abre_em', 'fecha_em', 'formulario', 'privacidade', 'estado', 'publico', 'emails']);
                $campanhaId = $this->s->rodadas->salvarCampanha($programa, $c['codigo'], $c['nome'], $c['abre_em'] ?? null, $c['fecha_em'] ?? null, $autorId);
                $contagem['campanhas']++;
                foreach ($c['rodadas'] as $r) {
                    $contagem['itens'] += $this->rodada($programa, $campanhaId, $r, $autorId);
                    $contagem['rodadas']++;
                }
                foreach ($c['emails'] ?? [] as $e) {
                    Json::bloco($e, 'emails da campanha', ['codigo', 'assunto', 'corpo']);
                    $this->s->modelos->salvar($programa, $e['codigo'], $e['assunto'], (string) self::corpo($e['corpo']), $autorId, $campanhaId);
                    $contagem['emails']++;
                }
                $this->campanha($campanhaId, $c, $autorId);
            }
            return $contagem;
        });
    }

    /** One list, and what is under each item ("filhos"), at any depth. */
    private function lista(string $lista, ?string $programa, array $itens, ?int $autorId, array $opcionais, array $obrigatorias = [], ?string $acima = null): int
    {
        $emArvore = in_array($lista, ['atividade_catalogo', 'comite'], true);
        $quantos = 0;
        foreach ($itens as $item) {
            if ($lista === 'cargo') {
                $item += ['inicial_para' => null]; // Taking the key out of the file takes the setting away.
            }
            if ($lista === 'atividade_catalogo') {
                $item += ['pede_qual' => false]; // The same.
                if (!is_bool($item['pede_qual'])) {
                    throw new Recusado(Recusado::VALOR_INVALIDO, 'O "pede_qual" de uma atividade é true ou false, sem aspas.');
                }
            }
            Json::bloco($item, $lista, ['codigo', 'nome', ...$obrigatorias], [...$opcionais, ...($emArvore ? ['filhos'] : [])]);
            $this->s->cadastros->salvar($lista, $programa, $item['codigo'], array_diff_key($item, ['codigo' => 0, 'filhos' => 0]), $autorId, $acima);
            $quantos += 1 + $this->lista($lista, $programa, $item['filhos'] ?? [], $autorId, $opcionais, $obrigatorias, $item['codigo']);
        }
        return $quantos;
    }

    /** ["ADS", "TADS"] in the file, "ADS,TADS" in the table. Taking the key out of the file takes them away. */
    private static function comSiglas(mixed $curso): mixed
    {
        if (!is_array($curso)) {
            return $curso;
        }
        $siglas = $curso['siglas'] ?? [];
        if (!is_array($siglas) || array_filter($siglas, static fn(mixed $s) => !is_string($s) || str_contains($s, ',')) !== [] || mb_strlen(implode(',', $siglas)) > 200) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'As "siglas" de um curso são uma lista, como ["ADS"], com até 200 letras ao todo.');
        }
        return ['siglas' => $siglas === [] ? null : implode(',', $siglas)] + $curso;
    }

    /** The event's name, the form, the notice, the audience and the state. What is not in the file stays as it was. */
    private function campanha(int $campanhaId, array $c, ?int $autorId): void
    {
        if (isset($c['formulario']) || isset($c['privacidade'])) {
            $this->s->campanhas->configurar($campanhaId, $c['formulario'] ?? null, $c['privacidade'] ?? null, $autorId);
        }
        if (isset($c['evento_nome'])) {
            $this->s->campanhas->gravarNomeDoEvento($campanhaId, (string) $c['evento_nome'], $autorId);
        }
        if (isset($c['publico'])) {
            $this->s->campanhas->gravarPublico($campanhaId, Publico::tryFrom((string) $c['publico']) ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'O "publico" de uma campanha é ' . implode(', ', array_column(Publico::cases(), 'value')) . '.'), $autorId);
        }
        $estado = $c['estado'] ?? $this->s->campanhas->ler($campanhaId)['estado'];
        $this->s->campanhas->mudarEstado($campanhaId, $estado, $autorId); // An open one is checked again: this file may have broken it.
    }

    /** A long text may be written as a list of lines, which is easier to read in JSON. */
    private static function corpo(mixed $corpo): ?string
    {
        return is_array($corpo) ? implode("\n", array_map('strval', $corpo)) : ($corpo === null ? null : (string) $corpo);
    }

    /** @return int how many items it has */
    private function rodada(string $programa, int $campanhaId, array $r, ?int $autorId): int
    {
        Json::bloco($r, 'rodadas', ['codigo', 'nome', 'conclusao', 'inicio', 'fim'], ['ordem', 'limite_pessoas', 'aprovacoes_necessarias', 'evento', 'clonar_de', 'atividades', 'estado', 'itens']);
        $rodadaId = $this->s->rodadas->salvarRodada($campanhaId, $r['codigo'], $r, $autorId);
        if (isset($r['evento'])) {
            $this->s->rodadas->gravarEvento($rodadaId, $r['evento'], $autorId);
        }
        if (isset($r['clonar_de'])) {
            [$campanha, $rodada] = explode('/', $r['clonar_de'], 2) + [1 => ''];
            $this->s->rodadas->clonarAtividades($this->s->rodadas->idDaRodada($campanha, $rodada), $rodadaId, $autorId);
        }
        foreach ($r['atividades'] ?? [] as $a) {
            $a = is_string($a) ? ['codigo' => $a] : $a;
            Json::bloco($a, 'atividades da rodada', ['codigo'], ['nome', 'ordem', 'mostrar_ao_voluntario', 'avalia_equipes', 'prova_id', 'fila_id']);
            $this->s->rodadas->salvarAtividade($rodadaId, $this->s->cadastros->idDoCodigo('atividade_catalogo', $programa, $a['codigo']), $a, $autorId);
        }
        if (isset($r['estado'])) {
            $this->s->campanhas->mudarEstadoDaRodada($rodadaId, $r['estado'], $autorId);
        }
        foreach ($r['itens'] ?? [] as $i) {
            Json::bloco($i, 'itens', ['codigo', 'nome', 'tipo'], ['ajuda', 'ordem', 'prazo', 'lembretes', 'ativo', 'formulario', 'texto', 'dias_para_chamados']);
            $this->s->itens->salvar($rodadaId, $i['codigo'], $i, $autorId);
        }
        return count($r['itens'] ?? []);
    }
}
