<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;

/**
 * HR sets up an event on screen, without a file (BAJAAPP-134). Under
 * /api/app/manage/volunteers/setup/:
 *
 *     GET  events           the events, each with all its sign-ups
 *     GET  copy?event=3     what there is to copy from one, and its dates
 *     POST copy             creates the new one, in draft
 *
 * All take ?prog=BAJA. SetupArea says what "event" and "campaign" are here.
 */
final class SetupEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint(
            $method,
            RegistrationEndpoints::PATH . '/setup' . $path,
            Access::permission(Permission::VOLUNTARIO_MANAGE),
            HrArea::handler($handler),
            Place::programa(),
            $query
        );
        return [
            $endpoint('GET', '/events', self::events(...)),
            $endpoint('GET', '/copy', self::source(...), SetupArea::QUERY),
            $endpoint('POST', '/copy', self::copy(...)),
        ];
    }

    private static function events(HrArea $area, Request $request): array
    {
        return ['events' => array_map(SetupArea::head(...), $area->services->grupos->todos(HrArea::program($request), HrArea::user($request)))];
    }

    /** What the page shows before copying. */
    private static function source(HrArea $area, Request $request): array
    {
        $event = SetupArea::event($area, $request);
        $source = $area->services->copiaEvento->previa((int) $event['campanhas'][0]['campanha_id'], HrArea::user($request));
        return ['name' => $source['nome'], 'campaigns' => array_map(static fn(array $c): array => [
            'id' => $c['campanha_id'], 'name' => $c['nome'], 'audience' => $c['publico'], 'opens_at' => SetupArea::localTime($c['abre_em']), 'closes_at' => SetupArea::localTime($c['fecha_em']), 'emails' => $c['emails'],
            'rounds' => array_map(static fn(array $r): array => [
                'id' => $r['rodada_id'], 'name' => $r['nome'], 'kind' => $r['conclusao'], 'from' => $r['inicio'], 'to' => $r['fim'], 'activities' => $r['atividades'], 'has_rules' => $r['regras'],
                'items' => array_map(static fn(array $i): array => ['id' => $i['item_id'], 'name' => $i['nome'], 'kind' => $i['tipo'], 'deadline' => SetupArea::localTime($i['prazo'])], $r['itens']),
                'demand' => array_map(static fn(array $d): array => ['day' => $d['dia'], 'lines' => $d['linhas'], 'places' => $d['lugares']], $r['demanda']),
            ], $c['rodadas']),
        ], $source['campanhas'])];
    }

    private static function copy(HrArea $area, Request $request): array
    {
        SetupArea::event($area, $request);
        $campaigns = [];
        foreach (SetupArea::byId($request->body['campaigns'] ?? null, 'campaigns') as $id => $c) {
            $campaigns[] = [
                'campanha_id' => $id, 'nome' => is_string($c['name'] ?? null) ? $c['name'] : throw ApiError::invalidFields(['campaigns' => 'Falta um nome.']),
                'abre_em' => SetupArea::storedTime($c['opens_at'] ?? null, 'opens_at'), 'fecha_em' => SetupArea::storedTime($c['closes_at'] ?? null, 'closes_at'),
                'rodadas' => array_map(static fn(array $r): array => ['inicio' => SetupArea::day($r['from'] ?? null, 'from'), 'fim' => SetupArea::day($r['to'] ?? null, 'to')], SetupArea::byId($c['rounds'] ?? null, 'rounds')),
                'prazos' => array_map(static fn(array $i): ?string => SetupArea::storedTime($i['deadline'] ?? null, 'deadline'), SetupArea::byId($c['items'] ?? null, 'items')),
            ];
        }
        $done = $area->services->copiaEvento->criar(HrArea::requiredText($request, 'name', 120, 'Escreva o nome do evento.'), $campaigns, SetupArea::bool($request, 'with_demand'), HrArea::user($request));
        return ['event' => $done['campanhas'][0], 'warnings' => $done['avisos']];
    }
}
