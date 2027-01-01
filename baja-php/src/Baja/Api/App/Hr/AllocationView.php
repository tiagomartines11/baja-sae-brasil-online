<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\Pagina;

/**
 * The allocation as HR's pages get it (BAJAAPP-131, part 5): from the services'
 * words and shapes to the API's. It decides nothing.
 */
final class AllocationView
{
    /** Asked for by the demand, an extra place made by hand, or the default activity of the day. */
    public const KIND = [LinhasDemanda::PEDIDA => 'asked', LinhasDemanda::MAO => 'extra', LinhasDemanda::PADRAO => 'default'];

    /** Everything about a round's allocation. Whoever calls it has checked that this user may see the round. */
    public static function board(HrArea $area, Request $request, array $round): array
    {
        // The allocation begins with the result. Before it there is nothing to show, and nobody to tell.
        return $round['resultado_publicado_em'] === null
            ? self::head($area, $request, $round) + ['untold' => 0, 'told' => 0, 'activities' => [], 'cells' => [], 'lines' => [], 'people' => []]
            : self::head($area, $request, $round) + self::told($area, $request, $round)
                + self::timetable($area, $request, $round, $area->services->painel->daAlocacao((int) $round['rodada_id'], HrArea::user($request)));
    }

    /**
     * What the selection proposes, in the same shape as the allocation: the map
     * draws both. Nobody has any of these places yet, so nobody was told and
     * nobody confirmed.
     *
     * @param array<string, mixed> $read see Painel::daProposta()
     */
    public static function proposed(HrArea $area, Request $request, array $round, array $read): array
    {
        return self::head($area, $request, $round) + ['untold' => 0, 'told' => 0] + self::timetable($area, $request, $round, $read);
    }

    /** The round, its days and hours, and what this user may do in its allocation. */
    private static function head(HrArea $area, Request $request, array $round): array
    {
        $user = HrArea::user($request);
        $now = $area->services->relogio->now();
        return RoundArea::head($round) + [
            'may_tell' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'including' => match (true) { // Somebody who never signed up.
                $round['resultado_publicado_em'] === null, $round['fim'] < $now->format('Y-m-d'), !Shown::to($request)->toHr => 'not_now',
                default => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_INCLUDE_LATE) ? 'may' : 'may_not',
            },
            'now' => ['day' => $now->format('Y-m-d'), 'time' => $now->format('H:i')],
            'days' => $round['conclusao'] === 'entrega' ? [] : LinhasDemanda::dias($round),
            'hours' => $round['dia_comeca'] === null ? null : ['from' => substr($round['dia_comeca'], 0, 5), 'to' => substr($round['dia_termina'], 0, 5)],
        ];
    }

    /** Every line and everybody. @param array<string, mixed> $read see Painel */
    private static function timetable(HrArea $area, Request $request, array $round, array $read): array
    {
        $isHr = Shown::to($request)->toHr;
        // What each place asks for: "só Juiz", "com CNH". The timetable of the service does not say it.
        ['linhas' => $asks, 'quadro' => $board, 'pessoas' => $people] = $read;
        // Somebody who changed places in the middle of a day is on the new one only from then on.
        $from = [];
        foreach ($people as $p) {
            foreach ($p['lugares'] as $place) {
                $from[$p['candidatura_id']][$place['demanda_id']] = $place['inicio'];
            }
        }
        return [
            'activities' => array_map(
                static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome'], 'level' => $a['nivel']],
                $area->services->demandas->opcoes((int) $round['rodada_id'], HrArea::user($request))['atividades']
            ),
            // One count for every page. See Contagem for what counts.
            'cells' => array_map(static fn(array $c): array => [
                'day' => $c['dia'], 'activity' => $c['atividade_id'], 'people' => $c['pessoas'], 'asked' => $c['pedidas'], 'default' => $c['no_padrao'],
                'missing' => array_map(static fn(array $f): array => ['count' => $f['quantas'], 'what' => $f['o_que']], $c['faltam']), 'text' => $c['texto'],
            ], array_values($read['contagem'])),
            'lines' => array_map(static function (array $l) use ($asks, $from, $isHr): array {
                $asked = $asks[$l['demanda_id']];
                return [
                    'id' => $l['demanda_id'], 'kind' => self::KIND[$l['tipo']], 'day' => $l['dia'], 'from' => self::hour($l['inicio']), 'to' => self::hour($l['fim']),
                    'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome']], $l['atividades']),
                    'committee' => $asked['comite'], 'rank' => $asked['cargo'] === null ? null : ['id' => $asked['cargo']['cargo_id'], 'name' => $asked['cargo']['nome'], 'only' => $asked['cargo']['exato']],
                    'credential' => $asked['credencial'] === null ? null : ['id' => $asked['credencial']['tipo_credencial_id'], 'name' => $asked['credencial']['nome']],
                    'note' => $isHr ? $asked['nota'] : null, 'is_closed' => $asked['estado'] !== 'aberta', 'places' => $l['quantidade'], 'missing' => $l['faltam'],
                    'placed' => array_map(static function (array $p) use ($l, $from): array {
                        $since = $from[$p['candidatura_id']][$l['demanda_id']] ?? null;
                        return ['person' => $p['candidatura_id'], 'since' => $since === $l['inicio'] ? null : self::hour($since), 'warnings' => $p['avisos'], 'must_move' => $p['impede']];
                    }, $l['pessoas']),
                ];
            }, $board['linhas']),
            'people' => array_map(static fn(array $p): array => [
                'id' => $p['candidatura_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'role' => $p['papel']['nome'] ?? null, 'photo' => $p['foto'],
                'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']), 'has_confirmed' => $p['estado'] !== 'selecionado', 'included' => self::included($p['incluida'], $isHr),
                'free' => self::free($p['livre']),
            ], $people),
        ];
    }

    /** The days on which somebody can come and has nothing to do. @param list<array<string, mixed>> $free see Alocacoes::livre() */
    public static function free(array $free): array
    {
        return array_map(static fn(array $d): array => ['day' => $d['dia'], 'periods' => array_map(
            static fn(array $q): array => ['from' => self::hour($q['inicio']), 'to' => self::hour($q['fim']), 'note' => $q['nota']], $d['periodos']
        )], $free);
    }

    /** Somebody HR put in the round without a sign-up, in every list. Null: they signed up. @param array<string, mixed>|null $mark see MarcasInclusao */
    public static function included(?array $mark, bool $isHr): ?array
    {
        return $mark === null ? null : ['by' => $mark['quem'], 'at' => VolunteerArea::moment($mark['quando']), 'reason' => $isHr ? $mark['motivo'] : null, 'must_complete' => $mark['falta_completar']];
    }

    /** How many people have something to be told, and how many were told anything so far. On every page of the allocation. @return array{untold: int, told: int} */
    public static function told(HrArea $area, Request $request, array $round): array
    {
        $count = $area->services->enviosAlocacao->resumo((int) $round['rodada_id'], HrArea::user($request));
        return ['untold' => $count['por_avisar'], 'told' => $count['avisadas']];
    }

    /** @param array<string, mixed> $done Alocacoes' "Feito" @param string $at when, on our clock */
    public static function change(array $done, string $at): array
    {
        return [
            'saved' => $done['salvou'], 'mark' => $done['impressao'], 'at' => VolunteerArea::moment($at), 'time' => $done['agora'], 'confirm' => $done['confirmar'], 'is_extra' => $done['a_mao'],
            'people' => array_map(static fn(array $p): array => [
                'person' => $p['candidatura_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'photo' => $p['foto'], 'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']),
                'changes' => array_map(self::dayChange(...), $p['mudancas']), 'earlier_changes' => array_map(self::dayChange(...), $p['outras_mudancas']),
                'confirm' => $p['confirmar'], 'worked_until' => $p['ate_sugerido'], 'would_be_told' => $p['a_avisar'], 'told' => $p['avisada'], 'cannot_tell' => $p['nao_avisa'],
            ], $done['pessoas']),
        ];
    }

    /** One day of the allocation, in the words the volunteer reads. */
    public static function day(array $d): array
    {
        return [
            'day' => $d['dia'], 'from' => self::hour($d['inicio']), 'to' => self::hour($d['fim']), 'activities' => $d['atividades'],
            'done' => array_map(static fn(array $f): array => ['from' => self::hour($f['inicio']), 'to' => self::hour($f['fim']), 'activities' => $f['atividades']], $d['feito']),
        ];
    }

    public static function dayChange(array $c): array
    {
        return ['day' => $c['dia'], 'before' => $c['antes'] === null ? null : self::day($c['antes']), 'now' => $c['agora'] === null ? null : self::day($c['agora'])];
    }

    /** What somebody answered to what they were told. */
    public static function answer(array $r): array
    {
        return ['answer' => $r['resposta'] === 'confirmada' ? 'confirmed' : 'cannot', 'days' => $r['dias'], 'comment' => $r['comentario'], 'written_by' => $r['origem'] === 'rh' ? ($r['por'] ?? 'RH') : null, 'at' => VolunteerArea::moment($r['quando'])];
    }

    public static function hour(?string $moment): ?string
    {
        return $moment === null ? null : substr($moment, 11, 5);
    }

    /**
     * The services give 50 people at a time. These pages want everybody at once,
     * and an event has 160.
     *
     * @param \Closure(int): Pagina $read
     * @return list<array<string, mixed>>
     */
    public static function everyPage(\Closure $read): array
    {
        $all = [];
        for ($number = 1; ; $number++) {
            $page = $read($number);
            array_push($all, ...$page->itens);
            if ($number >= $page->paginas()) {
                return $all;
            }
        }
    }
}
