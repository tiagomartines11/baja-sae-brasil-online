<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Certificado\Documento;
use Baja\Certificado\Insercao\Texto;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Disponibilidade;

/**
 * Checks what somebody answered against the form (BAJAAPP-119).
 *
 * The page hides questions, but the server decides again which ones apply:
 * an answer to a question that is not shown is dropped, and a required
 * question that is not shown is not required.
 *
 * WHAT COMES IN, by question code:
 *
 *     texto_*, data          "text"            escolha           "code"
 *     sim_nao, aceite        true / false      varias, ordem     ["code", "code"]
 *     numero                 3 or 2.5          dias              ["2027-03-18", ...]
 *     disponibilidade        {"periodos": [{"inicio", "fim", "nota"}], "exceto": [{"inicio", "fim"}]}
 *     a sensitive question   {"valor": <as above>, "consentimento": true}
 *     a CPF, a sensitive     {"manter": true}: the one saved before, which the
 *     question               page never gets back. Rascunhos puts it in first
 *
 * WHAT COMES OUT is the same, tidied: a choice also has the text the person
 * saw, and days and periods are a Disponibilidade.
 */
final class Respostas
{
    /**
     * @param list<array<string, mixed>> $perguntas Formularios::perguntas()
     * @param array<string, mixed>       $entrada
     * @param string[] $jaSabidas codes whose answer we already have (a CPF): they may stay blank
     * @return array<string, mixed> only the questions shown and answered
     * @throws RespostasInvalidas
     */
    public static function conferir(array $perguntas, #[\SensitiveParameter] array $entrada, array $jaSabidas = []): array
    {
        [$respostas, $erros] = self::avaliar($perguntas, $entrada, false, $jaSabidas);
        return $erros === [] ? $respostas : throw new RespostasInvalidas($erros);
    }

    /**
     * For a draft: nothing is required yet, and one wrong answer does not
     * lose the others.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} what can be saved, and what is wrong with the rest
     */
    public static function doRascunho(array $perguntas, #[\SensitiveParameter] array $entrada): array
    {
        return self::avaliar($perguntas, $entrada, true, []);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} answers and errors, by question code */
    private static function avaliar(array $perguntas, #[\SensitiveParameter] array $entrada, bool $rascunho, array $jaSabidas): array
    {
        $respostas = [];
        $erros = array_fill_keys(array_map('strval', array_keys(array_diff_key($entrada, array_column($perguntas, null, 'codigo')))), 'Esta pergunta não existe neste formulário.');
        foreach ($perguntas as $p) {
            $codigo = $p['codigo'];
            foreach ($p['condicoes'] as $condicao) {
                // What depends on a wrong answer is still kept in a draft: nobody knows yet whether it applies.
                if (!Condicao::vale($condicao, $respostas) && !($rascunho && array_intersect(Condicao::perguntas($condicao), array_keys($erros)) !== [])) {
                    continue 2;
                }
            }
            $dada = $entrada[$codigo] ?? null;
            $consentiu = true;
            if ($p['sensivel']) {
                if ($dada !== null && (!is_array($dada) || array_diff(array_keys($dada), ['valor', 'consentimento']) !== [])) {
                    $erros[$codigo] = 'Resposta em formato inesperado.';
                    continue;
                }
                $consentiu = ($dada['consentimento'] ?? false) === true;
                $dada = $dada['valor'] ?? null;
            }
            try {
                $valor = self::valor($p, $dada);
            } catch (Recusado $e) {
                $erros[$codigo] = $e->getMessage();
                continue;
            }
            if ($valor === null) {
                if ($p['obrigatoria'] && !$rascunho && !in_array($codigo, $jaSabidas, true)) {
                    $erros[$codigo] = $p['tipo'] === 'aceite' ? 'É preciso aceitar para continuar.' : 'Responda esta pergunta.';
                }
                continue;
            }
            if (!$consentiu) {
                $erros[$codigo] = 'Para guardar esta resposta precisamos do seu consentimento. Sem ele, deixe em branco.';
                continue;
            }
            $respostas[$codigo] = $valor;
        }
        return [$respostas, $erros];
    }

    /** @throws Recusado with the message for the person */
    private static function valor(array $p, #[\SensitiveParameter] mixed $v): mixed
    {
        if ($v === null || $v === '' || $v === []) {
            return null;
        }
        $limites = $p['limites'] ?? [];
        switch ($p['tipo']) {
            case 'texto_curto':
            case 'texto_longo':
                self::exigir(is_string($v) && mb_check_encoding($v, 'UTF-8'), 'Resposta em formato inesperado.');
                $v = Texto::limpar($p['tipo'] === 'texto_curto' ? Texto::normalizarEspacos($v) : str_replace("\r\n", "\n", $v));
                self::exigir(mb_strlen($v) <= $limites['max'], "Use até {$limites['max']} caracteres.");
                self::exigir($p['fato'] !== 'pessoa.cpf' || $v === '' || Documento::isValidCpf($v), 'CPF inválido: confira os números.');
                return $v === '' ? null : $v;
            case 'escolha':
                self::exigir(is_string($v), 'Resposta em formato inesperado.');
                return self::opcoes($p, [$v])[0];
            case 'varias':
            case 'ordem':
                self::exigir(is_array($v) && array_is_list($v) && array_filter($v, 'is_string') === $v, 'Resposta em formato inesperado.');
                self::exigir(count(array_unique($v)) === count($v), 'Há uma opção repetida.');
                $escolhidas = self::opcoes($p, $v);
                self::exigir(count($v) >= ($limites['min'] ?? 1), 'Escolha pelo menos ' . ($limites['min'] ?? 1) . '.');
                self::exigir(count($v) <= ($limites['max'] ?? PHP_INT_MAX), 'Escolha no máximo ' . ($limites['max'] ?? '') . '.');
                return $escolhidas;
            case 'sim_nao':
                self::exigir(is_bool($v), 'Responda sim ou não.');
                return $v;
            case 'aceite':
                self::exigir(is_bool($v), 'Resposta em formato inesperado.');
                return $v ?: null;
            case 'numero':
                self::exigir((is_int($v) || is_float($v)) && abs($v) < 1e9, 'Escreva um número.');
                self::exigir(!($limites['inteiro'] ?? true) || (float) (int) $v === (float) $v, 'Escreva um número inteiro.');
                self::exigir(round($v, 3) === (float) $v, 'Use até três casas decimais.');
                self::exigir($v >= ($limites['min'] ?? -INF) && $v <= ($limites['max'] ?? INF), 'Número fora do intervalo esperado.');
                return $v;
            case 'data':
                self::exigir(is_string($v) && Datas::valida($v), 'Data inválida.');
                self::exigir($v >= ($limites['min'] ?? '0000') && $v <= ($limites['max'] ?? '9999'), 'Data fora do intervalo esperado.');
                return $v;
            case 'dias':
            case 'disponibilidade':
                self::exigir(is_array($v), 'Resposta em formato inesperado.');
                $d = $p['tipo'] === 'dias' ? Disponibilidade::dosDias($v) : Disponibilidade::de($v['periodos'] ?? null, $v['exceto'] ?? []);
                self::exigir(!$d->saiDe($p['primeiro_dia'], $p['ultimo_dia']), 'Use só os dias de ' . self::dia($p['primeiro_dia']) . ' a ' . self::dia($p['ultimo_dia']) . '.');
                return $d->vazia() ? null : $d;
        }
        throw new Recusado(Recusado::VALOR_INVALIDO, 'Resposta em formato inesperado.');
    }

    /** @return list<array{codigo: string, rotulo: string}> */
    private static function opcoes(array $p, array $codigos): array
    {
        $rotulos = array_column($p['opcoes'], 'rotulo', 'codigo');
        return array_map(static function (string $c) use ($rotulos): array {
            self::exigir(isset($rotulos[$c]), 'Escolha uma das opções da lista.');
            return ['codigo' => $c, 'rotulo' => $rotulos[$c]];
        }, $codigos);
    }

    private static function exigir(bool $certo, string $mensagem): void
    {
        if (!$certo) {
            throw new Recusado(Recusado::VALOR_INVALIDO, $mensagem);
        }
    }

    private static function dia(string $dia): string
    {
        return implode('/', array_reverse(explode('-', $dia)));
    }
}
