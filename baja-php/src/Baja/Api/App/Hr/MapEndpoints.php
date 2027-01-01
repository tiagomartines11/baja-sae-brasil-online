<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;

/**
 * What HR's pages that DRAW a round read: Mapa, Dia, Pessoas and Seleção
 * (BAJAAPP-176). Under /api/app/manage/volunteers/:
 *
 *     GET round/allocation/map?round=12        everybody and every place, and what each one asked for
 *     GET round/selection/overview?round=12    the newest run of the selection, in numbers
 *     GET round/person?round=12&person=34      one person in a card, when their name is touched
 *
 * ONLY TO READ, so SAE's staff may ask for all of it. Moving people is in
 * AllocationEndpoints, and deciding about a selection in SelectionEndpoints.
 *
 * ONE ANSWER FOR A WHOLE PAGE, as in AllocationEndpoints: changing the day, a
 * filter or the order asks the server for nothing. Mapa, Dia and Pessoas show
 * the same answer in three ways.
 */
final class MapEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint(
            'GET', self::PATH . $path, Access::permission(Permission::VOLUNTARIO_READ), HrArea::handler($handler), Place::programa(), RoundArea::QUERY + $query
        );
        return [
            $endpoint('/allocation/map', self::map(...)),
            $endpoint('/selection/overview', self::overview(...)),
            $endpoint('/person', self::person(...), ['person' => ['/^\d{1,9}$/', true]]),
        ];
    }

    /**
     * After the result is published, who is where. Before it, where the
     * selection would put people: "source" says which of the two it is, and the
     * page says it in words, because nobody has those places yet.
     */
    private static function map(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        [$id, $user, $panel] = [(int) $round['rodada_id'], HrArea::user($request), $area->services->painel];
        $proposal = $round['resultado_publicado_em'] === null ? $panel->daProposta($id, $user) : null;
        $board = $proposal === null ? AllocationView::board($area, $request, $round) : AllocationView::proposed($area, $request, $round, $proposal);
        $asked = array_intersect_key($panel->pediram($id, $user), array_flip(array_column($board['people'], 'id')));
        return [
            'source' => $round['resultado_publicado_em'] !== null ? 'allocation' : ($proposal === null ? 'none' : 'proposal'),
            'proposal' => $proposal === null ? null : [
                'at' => VolunteerArea::moment($proposal['selecao']['criado_em']), 'by' => $proposal['selecao']['por'], 'is_approved' => $proposal['selecao']['aprovada'],
            ],
            'board' => $board,
            'asked' => array_map(static fn(int $person, array $activities): array => ['person' => $person, 'activities' => $activities], array_keys($asked), array_values($asked)),
        ];
    }

    private static function overview(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $run = $area->services->panorama->ler((int) $round['rodada_id'], HrArea::user($request));
        $who = static fn(array $people): array => array_map(static fn(array $p): array => ['person' => $p['candidatura_id'], 'name' => $p['nome']], $people);
        return RoundArea::head($round) + ['run' => $run === null ? null : [
            'id' => $run['selecao_id'], 'at' => VolunteerArea::moment($run['criado_em']), 'by' => $run['por'], 'is_approved' => $run['aprovada'],
            'limit' => $run['limite'], 'counts' => $run['contagem'], 'asked' => $run['pedidas'], 'missing' => $run['faltam'],
            'days' => array_map(static fn(array $d): array => ['day' => $d['dia'], 'could_come' => $d['podem'], 'placed' => $d['colocados'], 'default' => $d['no_padrao'], 'asked' => $d['pedidas'], 'missing' => $d['faltam']], $run['dias']),
            'areas' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome'], 'order' => $a['ordem'], 'asked_for_it' => $a['pediram'], 'first_choice' => $a['primeira'], 'needs' => $a['precisa'], 'day' => $a['dia']], $run['areas']),
            'reasons' => array_map(static fn(array $m): array => ['result' => $m['resultado'], 'reason' => $m['codigo'], 'people' => $m['quantas']], $run['motivos']),
            'before' => $run['antes'] === null ? null : [
                'at' => VolunteerArea::moment($run['antes']['criado_em']), 'by' => $run['antes']['por'], 'missing' => $run['antes']['faltavam'],
                'came_in' => $who($run['antes']['entraram']), 'went_out' => $who($run['antes']['sairam']),
            ],
        ]];
    }

    /**
     * The fields are written down one by one, on purpose: what ResumoPessoa
     * gets one day does not reach the page by itself.
     */
    private static function person(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $p = $area->services->resumoPessoa->ler((int) $round['rodada_id'], (int) $request->query['person'], HrArea::user($request));
        return [
            'id' => $p['candidatura_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'photo' => $p['foto'], 'role' => $p['papel'], 'rank' => $p['cargo'],
            'education' => array_map(static fn(array $f): array => ['level' => $f['nivel'], 'course' => $f['curso'], 'school' => $f['escola'], 'year' => $f['ano_conclusao'], 'finished' => $f['concluida']], $p['formacoes']),
            'works_in' => $p['trabalha_em'],
            'source' => ['alocacao' => 'allocation', 'proposta' => 'proposal', 'nenhuma' => 'none'][$p['fonte']],
            'days' => $p['dias'],
            'places' => array_map(static fn(array $l): array => [
                'day' => $l['dia'], 'from' => AllocationView::hour($l['inicio']), 'to' => AllocationView::hour($l['fim']), 'activities' => $l['atividades'], 'is_default' => $l['padrao'],
            ], $p['lugares']),
            'free' => AllocationView::free($p['livre']),
            'asked' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome']], $p['pediu']),
            'worked' => array_map(static fn(array $e): array => ['event' => $e['evento'], 'year' => $e['ano'], 'activities' => $e['atividades']], $p['trabalhou']),
            // Whoever reads these pages already sees both in the lists. The server decides, so that who may not never receives them.
            'contact' => ['phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']), 'email' => $p['email']],
            // To "Abrir o perfil completo". Null: this user may not open it.
            'registration' => $area->registrationsOf([$p['pessoa_id']], $request)[$p['pessoa_id']] ?? null,
        ];
    }
}
