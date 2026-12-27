<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Voluntario\Selecao\Entrada;

/**
 * What a volunteer reads about their activities, day by day (BAJAAPP-119).
 *
 *     the lines they are on              what they read
 *     ------------------------------------------------------------
 *     Thu 08:00-18:00  Tenda 1, Tenda 2  Thu 08:00-18:00  Segurança
 *     Fri 08:00-18:00  Suspensão, Final  Fri 08:00-18:00  Suspensão, Final
 *
 * "Tenda 1" and "Tenda 2" are for HR only (mostrar_ao_voluntario off), so the
 * person reads the activity above them, and once.
 *
 * What is stored also has, in "onde", which activities it really was: the
 * people of Tenda 1 may have a WhatsApp group of their own. It is never shown,
 * and does not count as a change.
 *
 * Nothing here reads the database.
 */
final class Conteudo
{
    /**
     * Which activity the volunteer reads instead of each one.
     *
     * @param list<array{atividade_id: int|string, parent_id: int|string|null, nome: string, mostrar_ao_voluntario: int|bool}> $atividades of the round
     * @return array<int, array{id: int, nome: string}> by atividade_id
     */
    public static function mostradas(array $atividades): array
    {
        $por = array_column($atividades, null, 'atividade_id');
        $mostradas = [];
        foreach ($por as $id => $a) {
            for ($vistas = []; $a !== null && !$a['mostrar_ao_voluntario'] && !isset($vistas[$a['atividade_id']]); $a = $por[$a['parent_id'] ?? 0] ?? null) {
                $vistas[$a['atividade_id']] = true;
            }
            // Hidden, with everything above it hidden too: they still have to know that there is something on that day.
            $mostradas[(int) $id] = $a === null || !$a['mostrar_ao_voluntario'] ? ['id' => 0, 'nome' => 'Atividade a combinar com o RH'] : ['id' => (int) $a['atividade_id'], 'nome' => (string) $a['nome']];
        }
        return $mostradas;
    }

    /**
     * @param array<array{dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{atividade_id: int}>}> $linhas the ones the person is on
     * @param array<int, array{id: int, nome: string}> $mostradas see mostradas()
     * @return list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{id: int, nome: string, onde: int[]}>}> in order; this is what is stored. onde: the atividade_id behind what they read
     */
    public static function de(array $linhas, array $mostradas): array
    {
        usort($linhas, static fn(array $a, array $b) => [$a['dia'], $a['inicio']] <=> [$b['dia'], $b['inicio']]);
        return array_map(static function (array $l) use ($mostradas): array {
            $atividades = [];
            foreach ($l['atividades'] as $a) {
                $mostrada = $mostradas[$a['atividade_id']];
                if ($atividades === [] || $atividades[count($atividades) - 1]['id'] !== $mostrada['id']) {
                    $atividades[] = $mostrada + ['onde' => []];
                }
                $atividades[count($atividades) - 1]['onde'][] = $a['atividade_id'];
            }
            return ['dia' => $l['dia'], 'inicio' => $l['inicio'], 'fim' => $l['fim'], 'atividades' => $atividades];
        }, $linhas);
    }

    /** Two contents with the same fingerprint say the same. Without the names: correcting a spelling makes nobody confirm again. */
    public static function impressao(array $conteudo): string
    {
        return Entrada::sha(array_map(static fn(array $d) => [$d['dia'], $d['inicio'], $d['fim'], array_column($d['atividades'], 'id')], $conteudo));
    }

    /**
     * @return list<array{dia: ?string, antes: ?array, agora: ?array}> the days that are not the same, in order; antes and agora as in paraLer(), null: nothing on that day
     */
    public static function mudancas(array $antes, array $agora): array
    {
        $antes = array_column($antes, null, 'dia');
        $agora = array_column($agora, null, 'dia');
        $mudancas = [];
        foreach (array_keys($antes + $agora) as $dia) {
            [$a, $d] = [isset($antes[$dia]) ? [$antes[$dia]] : [], isset($agora[$dia]) ? [$agora[$dia]] : []];
            if (self::impressao($a) !== self::impressao($d)) {
                $mudancas[$dia] = ['dia' => $dia === '' ? null : $dia, 'antes' => self::paraLer($a)[0] ?? null, 'agora' => self::paraLer($d)[0] ?? null];
            }
        }
        ksort($mudancas);
        return array_values($mudancas);
    }

    /** @return list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: string[]}> for a page */
    public static function paraLer(array $conteudo): array
    {
        return array_map(static fn(array $d) => ['atividades' => array_column($d['atividades'], 'nome')] + $d, $conteudo);
    }
}
