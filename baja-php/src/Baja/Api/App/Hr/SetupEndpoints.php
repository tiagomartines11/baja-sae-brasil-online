<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Preparo\Grupos;

/**
 * HR sets up an event on screen, without a file (BAJAAPP-134). Under
 * /api/app/manage/volunteers/setup/:
 *
 *     GET  events           the events, each with all its sign-ups
 *     GET  copy?event=3     what there is to copy from one, and its dates
 *     POST copy             creates the new one, in draft
 *     GET  event?event=3    what is missing before it opens
 *     POST open, close      a sign-up. Here "event" is the very campaign
 *     POST link             the event of the site, for every part at once
 *     GET  dates?event=3    names, dates and deadlines
 *     POST dates/review     what changing them would do
 *     POST dates            changes them
 *
 * All take ?prog=BAJA. SetupArea says what "event" and "campaign" are here.
 * The activities and items of a round are in SetupRoundEndpoints, and the
 * e-mails and texts in SetupTextEndpoints.
 */
final class SetupEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission $permission = Permission::VOLUNTARIO_MANAGE): Endpoint => new Endpoint(
            $method,
            RegistrationEndpoints::PATH . '/setup' . $path,
            Access::permission($permission),
            HrArea::handler($handler),
            Place::programa(),
            $query
        );
        return [
            $endpoint('GET', '/events', self::events(...)),
            $endpoint('GET', '/copy', self::source(...), SetupArea::QUERY),
            $endpoint('POST', '/copy', self::copy(...)),
            $endpoint('GET', '/event', self::overview(...), SetupArea::QUERY),
            $endpoint('POST', '/open', self::open(...), permission: Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/close', self::close(...), permission: Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/link', self::link(...)),
            $endpoint('GET', '/dates', self::dates(...), SetupArea::QUERY),
            $endpoint('POST', '/dates/review', self::reviewDates(...)),
            $endpoint('POST', '/dates', self::saveDates(...)),
        ];
    }

    /** What the lines of Situacao are about, for the page. */
    private const ABOUT = [
        'datas' => 'dates', 'privacidade' => 'privacy', 'rodadas' => 'rounds', 'formulario' => 'form', 'emails' => 'emails', 'programa' => 'program',
        'confirmacao' => 'confirmation', 'evento' => 'linked_event', 'itens' => 'items', 'textos' => 'texts', 'orientacoes' => 'notes',
    ];

    private static function overview(HrArea $area, Request $request): array
    {
        $first = (int) SetupArea::event($area, $request)['campanhas'][0]['campanha_id'];
        $event = $area->services->situacao->ler($first, HrArea::user($request));
        $note = static fn(array $n): array => ['about' => self::ABOUT[$n['sobre']], 'text' => $n['texto'], 'round' => $n['rodada_id'] ?? null];
        $now = $area->services->relogio->now()->format('Y-m-d H:i:s');
        return [
            'event' => SetupArea::head($event), 'may_decide' => Grupos::decide($event['programa_id'], HrArea::user($request)),
            'status' => array_map(static fn(array $c): array => [
                'campaign' => (int) $c['campanha_id'], 'signed_up' => $c['inscritas'], 'started' => $c['em_rascunho'], 'may_change' => $c['pode_mudar'], 'may_open' => $c['pode_abrir'], 'may_close' => $c['pode_encerrar'],
                'is_waiting' => $c['abre_em'] !== null && $c['abre_em'] > $now, 'missing' => array_map($note, $c['falta']), 'check' => array_map($note, $c['conferir']),
            ], $event['campanhas']),
        ];
    }

    private static function open(HrArea $area, Request $request): array
    {
        $area->services->situacao->abrir(SetupArea::campaign($area, $request), HrArea::user($request));
        return self::overview($area, $request);
    }

    private static function close(HrArea $area, Request $request): array
    {
        $area->services->situacao->encerrar(SetupArea::campaign($area, $request), HrArea::user($request));
        return self::overview($area, $request);
    }

    /** All the parts of the event that may still change. One whose result is published keeps its event. */
    private static function link(HrArea $area, Request $request): array
    {
        $event = SetupArea::event($area, $request);
        $to = HrArea::requiredText($request, 'linked_event', 16, 'Escolha o evento.');
        [$connected, $missing] = [0, []];
        $rounds = array_filter(array_merge(...array_column($event['campanhas'], 'rodadas')), static fn(array $r): bool => $r['resultado_publicado_em'] === null);
        $area->services->banco->transacao(static function () use ($area, $request, $rounds, $to, &$connected, &$missing): void {
            [$connected, $missing] = [0, []];
            foreach ($rounds as $r) {
                $done = $area->services->rodadas->vincularEvento((int) $r['rodada_id'], $to, HrArea::user($request));
                $connected += count($done['ligadas']);
                foreach ($done['sem'] as $a) {
                    $missing[] = ['round' => $r['nome'], 'activity' => $a['atividade'], 'kind' => $a['tipo'], 'name_before' => $a['nome_antes']];
                }
            }
        });
        return ['overview' => self::overview($area, $request), 'connected' => $connected, 'not_found' => $missing];
    }

    private static function dates(HrArea $area, Request $request): array
    {
        $event = SetupArea::event($area, $request);
        $user = HrArea::user($request);
        $may = array_map(static fn(array $c): bool => Grupos::podeMudar($c, $user), $event['campanhas']);
        return ['id' => (int) $event['campanhas'][0]['campanha_id'], 'name' => $event['nome'], 'may_rename' => !in_array(false, $may, true), 'campaigns' => array_map(static fn(array $c, bool $mayChange): array => [
            'id' => (int) $c['campanha_id'], 'name' => $c['nome'], 'state' => $c['estado'], 'may_change' => $mayChange, 'opens_at' => SetupArea::localTime($c['abre_em']), 'closes_at' => SetupArea::localTime($c['fecha_em']),
            'rounds' => array_map(static fn(array $r): array => [
                'id' => (int) $r['rodada_id'], 'name' => $r['nome'], 'kind' => $r['conclusao'], 'from' => $r['inicio'], 'to' => $r['fim'],
                'items' => array_values(array_map(static fn(array $i): array => ['id' => $i['item_id'], 'name' => $i['nome'], 'kind' => $i['tipo'], 'deadline' => SetupArea::localTime($i['prazo'])], array_filter($area->services->itensRodada->ler((int) $r['rodada_id'], $user), static fn(array $i): bool => $i['ativo']))),
            ], $c['rodadas']),
        ], $event['campanhas'], $may)];
    }

    /** What the page asks to change, in the words of DatasEvento. */
    private static function change(Request $request): array
    {
        $sent = $request->body['change'] ?? null;
        if (!is_array($sent) || array_diff_key($sent, ['name' => 0, 'campaigns' => 0, 'rounds' => 0, 'items' => 0]) !== []) {
            throw ApiError::invalidFields(['change' => 'Falta dizer o que muda.']);
        }
        $text = static fn(mixed $value): string => is_string($value) ? $value : throw ApiError::invalidFields(['name' => 'Falta um nome.']);
        return (isset($sent['name']) ? ['nome' => $text($sent['name'])] : []) + [
            'campanhas' => array_map(static fn(array $c): array => ['nome' => $text($c['name'] ?? null), 'abre_em' => SetupArea::storedTime($c['opens_at'] ?? null, 'opens_at'), 'fecha_em' => SetupArea::storedTime($c['closes_at'] ?? null, 'closes_at')], SetupArea::byId($sent['campaigns'] ?? [], 'campaigns')),
            'rodadas' => array_map(static fn(array $r): array => ['nome' => $text($r['name'] ?? null), 'inicio' => SetupArea::day($r['from'] ?? null, 'from'), 'fim' => SetupArea::day($r['to'] ?? null, 'to')], SetupArea::byId($sent['rounds'] ?? [], 'rounds')),
            'prazos' => array_map(static fn(array $i): ?string => SetupArea::storedTime($i['deadline'] ?? null, 'deadline'), SetupArea::byId($sent['items'] ?? [], 'items')),
        ];
    }

    private static function reviewDates(HrArea $area, Request $request): array
    {
        $event = SetupArea::event($area, $request);
        $read = $area->services->datasEvento->previa((int) $event['campanhas'][0]['campanha_id'], self::change($request), HrArea::user($request));
        return ['effects' => array_map(static fn(array $e): array => ['where' => $e['onde'], 'text' => $e['texto'], 'refuses' => $e['impede']], $read['efeitos']), 'is_refused' => $read['impede'], 'mark' => $read['marca']];
    }

    private static function saveDates(HrArea $area, Request $request): array
    {
        $event = SetupArea::event($area, $request);
        $area->services->datasEvento->gravar((int) $event['campanhas'][0]['campanha_id'], self::change($request), HrArea::requiredText($request, 'seen', 64, 'Falta dizer o que estava na tela.'), HrArea::user($request));
        return self::dates($area, $request);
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
