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
 * SOMEBODY WHO CHANGED PLACES DURING THE DAY reads both: what they already did
 * ("feito") and what they do from then on. There is still one entry a day:
 *
 *     Thu   Enduro, 12:00-18:00      already done: Segurança, 08:00-12:00
 *
 * After the last place of the day there may be only the part already done.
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
     * @param array<array{dia: string, inicio: string, fim: string, atividades: list<array{atividade_id: int}>}> $feitas the parts of a day they worked somewhere else, before they were moved
     * @return list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{id: int, nome: string, onde: int[]}>, feito?: list<array{inicio: string, fim: string, atividades: list<array{id: int, nome: string, onde: int[]}>}>}>
     *         in order, one a day; this is what is stored. onde: the atividade_id behind what they read. atividades empty, and no hours: only what is in feito, and nothing more on that day
     */
    public static function de(array $linhas, array $mostradas, array $feitas = []): array
    {
        $dias = [];
        foreach ($linhas as $l) {
            $dias[] = ['dia' => $l['dia'], 'inicio' => $l['inicio'], 'fim' => $l['fim'], 'atividades' => self::lidas($l['atividades'], $mostradas)];
        }
        usort($feitas, static fn(array $a, array $b) => $a['inicio'] <=> $b['inicio']);
        foreach ($feitas as $f) {
            $i = array_search($f['dia'], array_column($dias, 'dia'), true);
            if ($i === false) {
                $i = count($dias);
                $dias[] = ['dia' => $f['dia'], 'inicio' => null, 'fim' => null, 'atividades' => []];
            }
            $dias[$i]['feito'][] = ['inicio' => $f['inicio'], 'fim' => $f['fim'], 'atividades' => self::lidas($f['atividades'], $mostradas)];
        }
        usort($dias, static fn(array $a, array $b) => [$a['dia'], $a['inicio']] <=> [$b['dia'], $b['inicio']]);
        return $dias;
    }

    /** What is still to do: without the days on which there is only something already done. */
    public static function aFazer(array $conteudo): array
    {
        return array_values(array_filter($conteudo, static fn(array $d) => $d['atividades'] !== []));
    }

    /** @return list<array{id: int, nome: string, onde: int[]}> */
    private static function lidas(array $daLinha, array $mostradas): array
    {
        $atividades = [];
        foreach ($daLinha as $a) {
            $mostrada = $mostradas[$a['atividade_id']];
            if ($atividades === [] || $atividades[count($atividades) - 1]['id'] !== $mostrada['id']) {
                $atividades[] = $mostrada + ['onde' => []];
            }
            $atividades[count($atividades) - 1]['onde'][] = $a['atividade_id'];
        }
        return $atividades;
    }

    /** Two contents with the same fingerprint say the same. Without the names: correcting a spelling makes nobody confirm again. */
    public static function impressao(array $conteudo): string
    {
        $horas = static fn(array $d) => [$d['inicio'], $d['fim'], array_column($d['atividades'], 'id')];
        // Without the last part when there is nothing done: the versions sent before it existed keep their fingerprint.
        return Entrada::sha(array_map(static fn(array $d) => [$d['dia'], ...$horas($d), ...(isset($d['feito']) ? [array_map($horas, $d['feito'])] : [])], $conteudo));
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

    /** @return list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: string[], feito: list<array{inicio: string, fim: string, atividades: string[]}>}> for a page */
    public static function paraLer(array $conteudo): array
    {
        $nomes = static fn(array $d) => ['atividades' => array_column($d['atividades'], 'nome')] + $d;
        return array_map(static fn(array $d) => ['feito' => array_map($nomes, $d['feito'] ?? [])] + $nomes($d), $conteudo);
    }
}
