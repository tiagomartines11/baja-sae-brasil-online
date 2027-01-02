<?php
declare(strict_types=1);

namespace Baja\Voluntario\Alocacao;

use Baja\Voluntario\ArvoreAtividades;
use Baja\Voluntario\Selecao\Entrada;
use Closure;

/**
 * What a volunteer reads about their activities, day by day (BAJAAPP-119).
 *
 *     the lines they are on              what they read
 *     ------------------------------------------------------------
 *     Thu 08:00-18:00  Tenda 1           Thu 08:00-18:00  Tenda 1 (Segurança)
 *     Fri 08:00-18:00  Suspensão, Final  Fri 08:00-18:00  Suspensão (Projeto), Final
 *
 * Whatever somebody is allocated to, they read by its own name, with the
 * activity at the top above it when that is another one. "Aparece na inscrição"
 * (mostrar_ao_voluntario) is not looked at here: it only decides what the
 * sign-up form offers.
 *
 * SOMEBODY WHO CHANGED PLACES DURING THE DAY reads both: what they already did
 * ("feito") and what they do from then on. There is still one entry a day:
 *
 *     Thu   Enduro, 12:00-18:00      already done: Segurança, 08:00-12:00
 *
 * After the last place of the day there may be only the part already done.
 *
 * VERSIONS SENT BEFORE v7 had another name for some activities: the
 * one above, or "a combinar com o RH". They go on reading as they were sent.
 * Those also have "onde", with the activities it really was.
 *
 * Nothing here reads the database.
 */
final class Conteudo
{
    /**
     * How the volunteer reads each activity.
     *
     * @param list<array{atividade_id: int, parent_id: ?int, nome: string}> $atividades of the round
     * @return array<int, array{id: int, nome: string, topo_id: int, topo: ?string}> by atividade_id. topo: the name of the one at the top above it, topo_id; null, and its own id, when it is at the top itself
     */
    public static function nomes(array $atividades): array
    {
        $nomes = array_column($atividades, 'nome', 'atividade_id');
        $arvore = new ArvoreAtividades(array_column($atividades, 'parent_id', 'atividade_id'));
        $lidas = [];
        foreach ($nomes as $id => $nome) {
            $acima = $arvore->acimaDe($id);
            $topo = $acima === [] ? $id : $acima[count($acima) - 1];
            $lidas[$id] = ['id' => $id, 'nome' => $nome, 'topo_id' => $topo, 'topo' => $topo === $id ? null : $nomes[$topo]];
        }
        return $lidas;
    }

    /**
     * @param array<array{dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{atividade_id: int}>}> $linhas the ones the person is on
     * @param array<int, array{id: int, nome: string, topo: ?string}> $nomes see nomes()
     * @param array<array{dia: string, inicio: string, fim: string, atividades: list<array{atividade_id: int}>}> $feitas the parts of a day they worked somewhere else, before they were moved
     * @return list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: list<array{id: int, nome: string, topo?: string}>, feito?: list<array{inicio: string, fim: string, atividades: list<array{id: int, nome: string, topo?: string}>}>}>
     *         in order, one a day; this is what is stored. topo: not there when the activity is at the top itself. atividades empty, and no hours: only what is in feito, and nothing more on that day
     */
    public static function de(array $linhas, array $nomes, array $feitas = []): array
    {
        $dias = [];
        foreach ($linhas as $l) {
            $dias[] = ['dia' => $l['dia'], 'inicio' => $l['inicio'], 'fim' => $l['fim'], 'atividades' => self::lidas($l['atividades'], $nomes)];
        }
        usort($feitas, static fn(array $a, array $b) => $a['inicio'] <=> $b['inicio']);
        foreach ($feitas as $f) {
            $i = array_search($f['dia'], array_column($dias, 'dia'), true);
            if ($i === false) {
                $i = count($dias);
                $dias[] = ['dia' => $f['dia'], 'inicio' => null, 'fim' => null, 'atividades' => []];
            }
            $dias[$i]['feito'][] = ['inicio' => $f['inicio'], 'fim' => $f['fim'], 'atividades' => self::lidas($f['atividades'], $nomes)];
        }
        usort($dias, static fn(array $a, array $b) => [$a['dia'], $a['inicio']] <=> [$b['dia'], $b['inicio']]);
        return $dias;
    }

    /** What is still to do: without the days on which there is only something already done. */
    public static function aFazer(array $conteudo): array
    {
        return array_values(array_filter($conteudo, static fn(array $d) => $d['atividades'] !== []));
    }

    /** @return list<array{id: int, nome: string, topo?: string}> */
    private static function lidas(array $daLinha, array $nomes): array
    {
        return array_map(static function (array $a) use ($nomes): array {
            ['id' => $id, 'nome' => $nome, 'topo' => $topo] = $nomes[$a['atividade_id']];
            return ['id' => $id, 'nome' => $nome] + ($topo === null ? [] : ['topo' => $topo]);
        }, $daLinha);
    }

    /** The days, the hours and the activities. Without the names: see igual(). */
    public static function impressao(array $conteudo): string
    {
        return self::marca($conteudo, static fn(array $atividades): array => array_column($atividades, 'id'));
    }

    /**
     * Would they read the same as last time? The same fingerprint, and the same names: an activity that has another
     * name now is something to tell, and nobody confirms again because of it (see compromisso()).
     *
     * An activity with nothing above it in $lida is not different because there is something now: the versions sent before v7 never said it.
     */
    public static function igual(array $lida, array $agora): bool
    {
        if (self::impressao($lida) !== self::impressao($agora)) {
            return false;
        }
        $todas = static fn(array $conteudo): array => array_merge([], ...array_map(static fn(array $d) => array_merge($d['atividades'], ...array_column($d['feito'] ?? [], 'atividades')), $conteudo));
        $novas = $todas($agora);
        foreach ($todas($lida) as $i => $a) {
            if ($a['nome'] !== $novas[$i]['nome'] || (isset($a['topo']) && $a['topo'] !== ($novas[$i]['topo'] ?? null))) {
                return false;
            }
        }
        return true;
    }

    /**
     * What an answer is about: the days, the hours, and the activities at the top. Somebody who goes from Tenda 1
     * to Tenda 2, both of Segurança, reads something new, and what they answered is still true.
     *
     * @param array<int, array{topo_id: int}> $nomes see nomes()
     */
    public static function compromisso(array $conteudo, array $nomes): string
    {
        return self::marca($conteudo, static fn(array $atividades): array => array_values(array_unique(array_map(static fn(array $a): int => $nomes[$a['id']]['topo_id'] ?? $a['id'], $atividades))));
    }

    /** @param Closure(list<array{id: int, nome: string}>): int[] $quais what to compare of the activities of a day */
    private static function marca(array $conteudo, Closure $quais): string
    {
        $horas = static fn(array $d) => [$d['inicio'], $d['fim'], $quais($d['atividades'])];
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
            if (!self::igual($a, $d)) {
                $mudancas[$dia] = ['dia' => $dia === '' ? null : $dia, 'antes' => self::paraLer($a)[0] ?? null, 'agora' => self::paraLer($d)[0] ?? null];
            }
        }
        ksort($mudancas);
        return array_values($mudancas);
    }

    /**
     * For a page.
     *
     * @return list<array{dia: ?string, inicio: ?string, fim: ?string, atividades: string[], topos: list<?string>, feito: list<array{inicio: string, fim: string, atividades: string[], topos: list<?string>}>}>
     *         topos: in the order of atividades, the name of the one at the top above each; null: it is at the top itself
     */
    public static function paraLer(array $conteudo): array
    {
        $nomes = static fn(array $d) => ['atividades' => array_column($d['atividades'], 'nome'), 'topos' => array_map(static fn(array $a): ?string => $a['topo'] ?? null, $d['atividades'])] + $d;
        return array_map(static fn(array $d) => ['feito' => array_map($nomes, $d['feito'] ?? [])] + $nomes($d), $conteudo);
    }
}
