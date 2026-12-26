<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Recusado;

/**
 * "Show this only if..." (BAJAAPP-119). Written in JSON:
 *
 *     {"pergunta": "formado", "igual": true}
 *     {"pergunta": "rodadas", "um_de": ["presencial"]}     one choice: it is one of these; many: at least one is
 *     {"pergunta": "equipe", "respondida": true}
 *     {"pergunta": "vezes", "maior_que": 2}                also "menor_que"
 *     {"todas": [ ... ]}   {"qualquer": [ ... ]}
 *
 * A question that is not shown counts as not answered, so what depends on it
 * is not shown either. Not answered is never equal to, bigger than or
 * smaller than anything.
 */
final class Condicao
{
    private const TESTES = ['igual', 'um_de', 'respondida', 'maior_que', 'menor_que'];

    /**
     * @param array<string, array<string, mixed>> $anteriores the questions before this one, by code
     * @return string[] the codes it looks at
     * @throws Recusado VALOR_INVALIDO
     */
    public static function conferir(mixed $c, array $anteriores, string $onde, int $nivel = 0): array
    {
        $erro = static fn(string $m) => new Recusado(Recusado::VALOR_INVALIDO, "$onde: \"so_se\" $m.");
        if (!is_array($c) || $nivel > 5) {
            throw $erro('não está no formato esperado');
        }
        $chaves = array_keys($c);
        if ($chaves === ['todas'] || $chaves === ['qualquer']) {
            $partes = $c[$chaves[0]];
            if (!is_array($partes) || !array_is_list($partes) || $partes === []) {
                throw $erro('precisa de uma lista de condições');
            }
            return array_merge(...array_map(static fn(mixed $p) => self::conferir($p, $anteriores, $onde, $nivel + 1), $partes));
        }
        $testes = array_values(array_diff($chaves, ['pergunta']));
        if (!isset($c['pergunta']) || count($testes) !== 1 || !in_array($testes[0], self::TESTES, true)) {
            throw $erro('precisa de "pergunta" e de um destes: ' . implode(', ', self::TESTES));
        }
        $p = is_string($c['pergunta']) ? $anteriores[$c['pergunta']] ?? null : null;
        if ($p === null) {
            throw $erro('só pode olhar para uma pergunta anterior');
        }
        $valor = $c[$testes[0]];
        $codigos = isset($p['opcoes_de']) ? null : array_column($p['opcoes'] ?? [], 'codigo'); // Options from the round are only known later.
        $serve = match ($testes[0]) {
            'respondida' => is_bool($valor),
            'maior_que', 'menor_que' => $p['tipo'] === 'numero' && (is_int($valor) || is_float($valor)),
            'um_de' => in_array($p['tipo'], ['escolha', 'varias', 'ordem'], true) && is_array($valor) && $valor !== [] && ($codigos === null || array_diff($valor, $codigos) === []),
            'igual' => match ($p['tipo']) {
                'sim_nao', 'aceite' => is_bool($valor),
                'numero' => is_int($valor) || is_float($valor),
                'escolha' => is_string($valor) && ($codigos === null || in_array($valor, $codigos, true)),
                default => false,
            },
        };
        if (!$serve) {
            throw $erro("não pode usar \"{$testes[0]}\" com esse valor na pergunta \"{$c['pergunta']}\"");
        }
        return [$c['pergunta']];
    }

    /** @return string[] the codes it looks at, for a condition already checked */
    public static function perguntas(array $c): array
    {
        return isset($c['pergunta']) ? [$c['pergunta']] : array_merge(...array_map(self::perguntas(...), $c['todas'] ?? $c['qualquer']));
    }

    /** @param array<string, mixed> $respostas code => answer as Respostas leaves it; a missing one was not answered */
    public static function vale(?array $c, array $respostas): bool
    {
        if ($c === null) {
            return true;
        }
        if (isset($c['todas'])) {
            return !in_array(false, array_map(static fn(array $p) => self::vale($p, $respostas), $c['todas']), true);
        }
        if (isset($c['qualquer'])) {
            return in_array(true, array_map(static fn(array $p) => self::vale($p, $respostas), $c['qualquer']), true);
        }
        $r = $respostas[$c['pergunta']] ?? null;
        if (array_key_exists('respondida', $c)) {
            return ($r !== null) === $c['respondida'];
        }
        if ($r === null) {
            return false;
        }
        $codigos = is_array($r) ? array_column(isset($r['codigo']) ? [$r] : $r, 'codigo') : [];
        return match (true) {
            isset($c['um_de']) => array_intersect($codigos, $c['um_de']) !== [],
            isset($c['maior_que']) => $r > $c['maior_que'],
            isset($c['menor_que']) => $r < $c['menor_que'],
            default => is_array($r) ? $codigos === [$c['igual']] : $r == $c['igual'],
        };
    }
}
