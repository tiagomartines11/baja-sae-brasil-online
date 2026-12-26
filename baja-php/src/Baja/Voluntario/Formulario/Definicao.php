<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Importacao\Json;

/**
 * What a form may be: checks one written in JSON, before it is saved
 * (BAJAAPP-119). docs/voluntarios.md explains every key, with an example.
 *
 *     texto_curto, texto_longo   a text
 *     escolha, varias            one option, or several
 *     ordem                      options in order, the favourite first
 *     sim_nao, numero, data
 *     dias                       whole days of a round
 *     disponibilidade            periods of a round, with notes
 *     aceite                     "I read and accept" a text
 *
 * SENSITIVE QUESTIONS (diet). The answer is stored encrypted, in a table of
 * its own. Such a question needs a consent text next to it, and cannot fill
 * in a fact. Whatever is shown only because of its answer must be sensitive
 * too, because being shown, or not, tells the answer.
 */
final class Definicao
{
    public const TIPOS = ['texto_curto', 'texto_longo', 'escolha', 'varias', 'ordem', 'sim_nao', 'numero', 'data', 'dias', 'disponibilidade', 'aceite'];
    public const COM_OPCOES = ['escolha', 'varias', 'ordem'];
    private const PODEM_SER_SENSIVEIS = ['texto_curto', 'texto_longo', 'escolha', 'varias', 'sim_nao'];
    /** Longest text, and the longest one a form can ask for. */
    private const TEXTO = ['texto_curto' => [200, 500], 'texto_longo' => [2000, 5000]];
    private const LIMITES = ['texto_curto' => ['max'], 'texto_longo' => ['max'], 'numero' => ['min', 'max', 'inteiro'], 'data' => ['min', 'max'], 'varias' => ['min', 'max'], 'ordem' => ['min', 'max']];

    /**
     * The same form with every key filled in, ready to be stored.
     *
     * @return list<array{titulo: string, ajuda: ?string, so_se: ?array, perguntas: list<array<string, mixed>>}>
     * @throws Recusado VALOR_INVALIDO, naming the question
     */
    public static function conferir(mixed $secoes): array
    {
        if (!is_array($secoes) || !array_is_list($secoes) || $secoes === []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O formulário precisa de uma lista de "secoes".');
        }
        $anteriores = $fatos = $prontas = [];
        foreach ($secoes as $i => $secao) {
            $onde = 'Seção ' . ($i + 1);
            Json::bloco($secao, $onde, ['titulo', 'perguntas'], ['ajuda', 'so_se']);
            $daSecao = isset($secao['so_se']) ? Condicao::conferir($secao['so_se'], $anteriores, $onde) : [];
            $perguntas = [];
            if (!is_array($secao['perguntas'])) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "$onde: \"perguntas\" precisa ser uma lista.");
            }
            foreach ($secao['perguntas'] as $p) {
                $p = self::pergunta($p, $anteriores, $daSecao);
                if ($p['fato'] !== null) {
                    $chave = $p['fato'] . (in_array($p['fato'], Fatos::DE_RODADA, true) ? '/' . $p['rodada'] : '');
                    if (isset($fatos[$chave])) {
                        throw self::erro($p['codigo'], "o fato {$p['fato']} já é preenchido por outra pergunta");
                    }
                    $fatos[$chave] = true;
                }
                $anteriores[$p['codigo']] = $p;
                $perguntas[] = $p;
            }
            $prontas[] = ['titulo' => self::texto($secao['titulo'], 200, $onde), 'ajuda' => self::texto($secao['ajuda'] ?? null, 5000, $onde), 'so_se' => $secao['so_se'] ?? null, 'perguntas' => $perguntas];
        }
        Fatos::conferirGrupos(array_map(static fn(string $c) => explode('/', $c)[0], array_keys($fatos)));
        return $prontas;
    }

    /**
     * @param array<string, array<string, mixed>> $anteriores
     * @param string[] $daSecao the questions the whole section depends on
     */
    private static function pergunta(mixed $p, array $anteriores, array $daSecao): array
    {
        $codigo = is_array($p) && is_string($p['codigo'] ?? null) ? $p['codigo'] : '?';
        Json::bloco($p, "Pergunta $codigo", ['codigo', 'tipo', 'enunciado'], ['ajuda', 'obrigatoria', 'so_se', 'limites', 'opcoes', 'opcoes_de', 'rodada', 'fato', 'sensivel', 'texto']);
        $p += ['ajuda' => null, 'obrigatoria' => false, 'so_se' => null, 'limites' => null, 'opcoes' => null, 'opcoes_de' => null, 'rodada' => null, 'fato' => null, 'sensivel' => false, 'texto' => null];
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,59}$/', $codigo) !== 1 || isset($anteriores[$codigo])) {
            throw self::erro($codigo, 'o código deve ter letras minúsculas sem acento, números, "-" e "_", e não pode se repetir');
        }
        if (!in_array($p['tipo'], self::TIPOS, true) || !is_bool($p['obrigatoria']) || !is_bool($p['sensivel'])) {
            throw self::erro($codigo, 'o tipo deve ser um destes: ' . implode(', ', self::TIPOS) . '; "obrigatoria" e "sensivel" são true ou false');
        }
        $p['enunciado'] = self::texto($p['enunciado'], 500, "Pergunta $codigo");
        $p['ajuda'] = self::texto($p['ajuda'], 5000, "Pergunta $codigo");
        $dependeDe = [...$daSecao, ...($p['so_se'] === null ? [] : Condicao::conferir($p['so_se'], $anteriores, "Pergunta $codigo"))];
        self::conferirOpcoes($p);
        $p['limites'] = self::limites($p);

        $precisaRodada = in_array($p['tipo'], ['dias', 'disponibilidade'], true) || $p['opcoes_de'] === 'atividades';
        if ($precisaRodada !== ($p['rodada'] !== null)) {
            throw self::erro($codigo, $precisaRodada ? 'falta "rodada", o código da rodada' : 'não usa "rodada"');
        }
        if (($p['texto'] !== null) !== ($p['tipo'] === 'aceite' || $p['sensivel'])) {
            throw self::erro($codigo, '"texto" é obrigatório para um aceite e para uma pergunta sensível (o consentimento), e só para elas');
        }
        if ($p['sensivel'] && (!in_array($p['tipo'], self::PODEM_SER_SENSIVEIS, true) || $p['opcoes_de'] !== null || $p['fato'] !== null)) {
            throw self::erro($codigo, 'uma pergunta sensível não preenche fatos e só pode ser: ' . implode(', ', self::PODEM_SER_SENSIVEIS));
        }
        foreach ($dependeDe as $outra) {
            if ($anteriores[$outra]['sensivel'] && !$p['sensivel']) {
                throw self::erro($codigo, "depende de \"$outra\", que é sensível, então precisa ser sensível também");
            }
        }
        if ($p['fato'] !== null) {
            Fatos::conferir($p);
        }
        return $p;
    }

    private static function conferirOpcoes(array $p): void
    {
        $comOpcoes = in_array($p['tipo'], self::COM_OPCOES, true);
        if (!$comOpcoes) {
            if ($p['opcoes'] !== null || $p['opcoes_de'] !== null) {
                throw self::erro($p['codigo'], "o tipo {$p['tipo']} não tem opções");
            }
            return;
        }
        if (($p['opcoes'] === null) === ($p['opcoes_de'] === null) || !in_array($p['opcoes_de'], [null, 'atividades', 'rodadas'], true)) {
            throw self::erro($p['codigo'], 'use "opcoes" (uma lista) ou "opcoes_de" (atividades ou rodadas), e só um dos dois');
        }
        $vistas = [];
        foreach ($p['opcoes'] ?? [] as $o) {
            Json::bloco($o, "Opções de {$p['codigo']}", ['codigo', 'rotulo']);
            if (!is_string($o['codigo']) || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,59}$/', $o['codigo']) !== 1 || isset($vistas[$o['codigo']])) {
                throw self::erro($p['codigo'], 'cada opção precisa de um código próprio, sem espaços nem acentos');
            }
            self::texto($o['rotulo'], 200, "Opções de {$p['codigo']}");
            $vistas[$o['codigo']] = true;
        }
        if ($p['opcoes'] === []) {
            throw self::erro($p['codigo'], 'a lista de opções está vazia');
        }
    }

    private static function limites(array $p): ?array
    {
        $limites = $p['limites'] ?? [];
        $possiveis = self::LIMITES[$p['tipo']] ?? [];
        if (!is_array($limites) || array_diff(array_keys($limites), $possiveis) !== []) {
            throw self::erro($p['codigo'], $possiveis === [] ? "o tipo {$p['tipo']} não tem limites" : 'os limites possíveis são ' . implode(', ', $possiveis));
        }
        foreach ($limites as $nome => $valor) {
            $serve = match (true) {
                $nome === 'inteiro' => is_bool($valor),
                $p['tipo'] === 'data' => is_string($valor) && Datas::valida($valor),
                $p['tipo'] === 'numero' => is_int($valor) || is_float($valor),
                default => is_int($valor) && $valor >= 1,
            };
            if (!$serve) {
                throw self::erro($p['codigo'], "o limite \"$nome\" não serve");
            }
        }
        if (isset($limites['min'], $limites['max']) && $limites['min'] > $limites['max']) {
            throw self::erro($p['codigo'], 'o limite "min" é maior que o "max"');
        }
        if (isset(self::TEXTO[$p['tipo']])) {
            [$normal, $maior] = self::TEXTO[$p['tipo']];
            $limites['max'] = min($limites['max'] ?? $normal, $maior);
        }
        return $limites === [] ? null : $limites;
    }

    private static function texto(mixed $texto, int $maximo, string $onde): ?string
    {
        if ($texto === null) {
            return null;
        }
        if (!is_string($texto) || trim($texto) === '' || mb_strlen($texto) > $maximo) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "$onde: há um texto vazio ou com mais de $maximo caracteres.");
        }
        return $texto;
    }

    public static function erro(string $codigo, string $mensagem): Recusado
    {
        return new Recusado(Recusado::VALOR_INVALIDO, "Pergunta $codigo: $mensagem.");
    }
}
