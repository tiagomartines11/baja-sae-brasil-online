<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Banco;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\LinhasDemanda;

/**
 * Preparing the selection of a round (BAJAAPP-131). Under
 * /api/app/manage/volunteers/:
 *
 *     GET  rounds                   every round of the program, those of the newest event first
 *     GET  round?round=12           each step of one: where it stands, and what is missing
 *     GET  round/settings?round=12  hours of a normal day, limit of people, approvals, who changed what
 *     GET  round/event?round=12     the events it can be linked to, and the one it is
 *     POST round/event
 *     POST round/hours
 *     POST round/limit
 *     POST round/approvals          only who decides
 *     POST round/default-activity   where whoever has nothing specific goes, on one day
 *
 * All take ?prog=BAJA. A change says what the page had on the screen ("seen"):
 * when a colleague changed it meanwhile, nothing is saved (RoundArea).
 */
final class RoundEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission $permission = Permission::VOLUNTARIO_MANAGE): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/rounds', self::rounds(...), permission: Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/round', self::round(...), RoundArea::QUERY, Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/round/settings', self::settings(...), RoundArea::QUERY),
            $endpoint('GET', '/round/event', self::events(...), RoundArea::QUERY),
            $endpoint('POST', '/round/event', self::linkEvent(...)),
            $endpoint('POST', '/round/hours', self::setHours(...)),
            $endpoint('POST', '/round/limit', self::setLimit(...)),
            $endpoint('POST', '/round/default-activity', self::setDefaultActivity(...)),
            $endpoint('POST', '/round/approvals', self::setApprovals(...), permission: Permission::VOLUNTARIO_APPROVE),
        ];
    }

    private static function rounds(HrArea $area, Request $request): array
    {
        return ['rounds' => array_map(RoundArea::head(...), self::rowsOf($area, $request))];
    }

    /** @return list<array<string, mixed>> the rounds' rows, with campanha (its code), campanha_nome and campanha_estado */
    public static function rowsOf(HrArea $area, Request $request): array
    {
        // The service says which events this user may see; the rounds are theirs.
        $events = array_column($area->services->analiseInscricoes->campanhas(HrArea::program($request), HrArea::user($request)), 'campanha_id');
        return $events === [] ? [] : $area->services->banco->linhas(
            'SELECT r.*, c.codigo AS campanha, c.nome AS campanha_nome, c.estado AS campanha_estado FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id)
             WHERE r.campanha_id IN (' . Banco::marcas($events) . ') ORDER BY r.campanha_id DESC, r.ordem, r.rodada_id',
            $events
        );
    }

    private static function round(HrArea $area, Request $request): array
    {
        [$s, $user, $round] = [$area->services, HrArea::user($request), RoundArea::read($area, $request, Permission::VOLUNTARIO_READ)];
        $id = (int) $round['rodada_id'];
        $isHr = Shown::to($request)->toHr;
        $lines = array_filter($s->demandas->listar($id, $user), static fn(array $l): bool => $l['estado'] === 'aberta');
        $perDay = [];
        foreach ($lines as $line) {
            $perDay[(string) $line['dia']] = ($perDay[(string) $line['dia']] ?? 0) + $line['quantidade'];
        }
        $rules = $isHr ? $s->regras->ler($id, $user) : null;
        $last = $s->selecoes->daRodada($id, $user)[0] ?? null;
        return RoundArea::head($round) + [
            'hours' => self::hours($round), 'limit' => $round['limite_pessoas'] === null ? null : (int) $round['limite_pessoas'],
            'demand' => ['lines' => count($lines), 'days' => array_map(static fn(?string $day): array => ['day' => $day, 'people' => $perDay[(string) $day] ?? 0], $round['conclusao'] === 'entrega' ? [null] : LinhasDemanda::dias($round))],
            'requests' => !$isHr ? null : ['count' => count($s->pedidosChefe->listar($id, $user)), 'limit' => RequestEndpoints::limit($area, $id)],
            'rules' => $rules === null ? null : [
                'draft' => $rules['rascunho'] === null ? null : ['number' => $rules['rascunho']['numero'], 'updated_at' => VolunteerArea::moment($rules['rascunho']['atualizado_em'])],
                'published' => $rules['publicada'] === null ? null : ['number' => $rules['publicada']['numero'], 'published_at' => VolunteerArea::moment($rules['publicada']['publicada_em'])],
            ],
            'selection' => $last === null ? null : ['state' => $last['estado'], 'at' => VolunteerArea::moment($last['criado_em']), 'by' => $last['por']],
            'missing' => RoundArea::missing($area, $request, $round),
        ];
    }

    // ---- Settings ----------------------------------------------------------

    /** @return array{from: string, to: string}|null */
    private static function hours(array $round): ?array
    {
        return $round['dia_comeca'] === null ? null : ['from' => substr($round['dia_comeca'], 0, 5), 'to' => substr($round['dia_termina'], 0, 5)];
    }

    private static function settings(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $user = HrArea::user($request);
        $now = $area->services->ajustes->ler((int) $round['rodada_id'], $user);
        $days = $area->services->lugaresPadrao->ler((int) $round['rodada_id'], $user);
        return RoundArea::head($round) + [
            'linked_event_name' => array_column($area->services->rodadas->eventosPossiveis((int) $round['rodada_id'], $user), 'nome', 'evento_id')[(string) $round['evento_id']] ?? null,
            'hours' => self::hours($round), 'limit' => $now['limite_pessoas'], 'approvals' => $now['aprovacoes_necessarias'],
            'lines_with_normal_hours' => $now['linhas_sem_horas'], 'has_approval' => RoundArea::hasApproval($area, $request, $round),
            'may_change' => $now['pode_mudar_horas'], 'may_change_approvals' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'default_days' => array_map(static fn(array $d): array => [
                'day' => $d['dia'], 'current' => self::defaultActivity($d['atual']), 'people' => $d['atual']['pessoas'] ?? 0,
                'earlier' => array_map(static fn(array $a): array => ['name' => $a['atividade'], 'people' => $a['pessoas']], $d['anteriores']),
            ], $days),
            'activities' => $days === [] ? [] : array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome'], 'level' => $a['nivel']], $area->services->demandas->opcoes((int) $round['rodada_id'], $user)['atividades']),
            'changes' => array_map(static fn(array $c): array => ['field' => $c['campo'], 'from' => $c['de'], 'to' => $c['para'], 'by' => $c['quem'], 'at' => VolunteerArea::moment($c['quando'])], $now['mudancas']),
        ];
    }

    /** The one it has now comes first, then those of the same year. */
    private static function events(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $events = $area->services->rodadas->eventosPossiveis((int) $round['rodada_id'], HrArea::user($request));
        return ['events' => array_map(static fn(array $e): array => ['id' => $e['evento_id'], 'name' => $e['nome'], 'year' => $e['ano'], 'is_linked' => $e['atual']], $events)];
    }

    private static function linkEvent(HrArea $area, Request $request): array
    {
        $event = $request->body['event'] ?? null;
        if (!is_string($event) || $event === '') {
            throw ApiError::invalidFields(['event' => 'Escolha o evento.']);
        }
        $done = RoundArea::change($area, $request, static function (array $round) use ($area, $request, $event): array {
            RoundArea::sameAs($request, $round['evento_id']);
            return $area->services->rodadas->vincularEvento((int) $round['rodada_id'], $event, HrArea::user($request));
        });
        return self::events($area, $request) + self::connected($done);
    }

    /** Which activities found their prova or queue in the event, by its code, and which did not. @param array{ligadas: list<array<string, ?string>>, sem: list<array<string, ?string>>} $done */
    public static function connected(array $done): array
    {
        $line = static fn(array $a): array => ['activity' => $a['atividade'], 'kind' => $a['tipo'], 'code' => $a['codigo'], 'name' => $a['nome'] ?? null, 'name_before' => $a['nome_antes']];
        return ['connected' => array_map($line, $done['ligadas']), 'not_found' => array_map($line, $done['sem'])];
    }

    /** "people_out": already counted on a line that uses these hours, and cannot work all of them. */
    private static function setHours(HrArea $area, Request $request): array
    {
        $hours = $request->body['hours'] ?? null;
        if (!is_array($hours) || !is_string($hours['from'] ?? null) || !is_string($hours['to'] ?? null)) {
            throw ApiError::invalidFields(['hours' => 'Informe a hora em que o dia começa e a hora em que termina.']);
        }
        $effect = RoundArea::change($area, $request, static function (array $round) use ($area, $request, $hours): array {
            RoundArea::sameAs($request, self::hours($round));
            return $area->services->ajustes->mudarHoras((int) $round['rodada_id'], $hours['from'], $hours['to'], HrArea::user($request));
        });
        return self::settings($area, $request) + ['people_out' => $effect['pessoas_fora']];
    }

    private static function setLimit(HrArea $area, Request $request): array
    {
        $limit = self::number($request, 'limit');
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $limit): void {
            RoundArea::sameAs($request, $round['limite_pessoas'] === null ? null : (int) $round['limite_pessoas']);
            $area->services->ajustes->mudarLimite((int) $round['rodada_id'], $limit, HrArea::user($request));
        });
        return self::settings($area, $request);
    }

    /** @param array<string, mixed>|null $activity "atual" of LugaresPadrao::ler() @return array{activity: int, name: string, limit: ?int}|null */
    private static function defaultActivity(?array $activity): ?array
    {
        return $activity === null ? null : ['activity' => $activity['atividade_id'], 'name' => $activity['atividade'], 'limit' => $activity['maximo']];
    }

    /** "activity": null takes it away. "limit": null is no limit. */
    private static function setDefaultActivity(HrArea $area, Request $request): array
    {
        [$day, $activity, $limit] = [$request->body['day'] ?? null, $request->body['activity'] ?? null, $request->body['limit'] ?? null];
        if (!is_string($day)) {
            throw ApiError::invalidFields(['day' => 'Escolha um dia da rodada.']);
        }
        if (!array_key_exists('activity', $request->body) || ($activity !== null && !is_int($activity))) {
            throw ApiError::invalidFields(['activity' => 'Escolha uma atividade desta rodada.']);
        }
        if ($limit !== null && !is_int($limit)) {
            throw ApiError::invalidFields(['limit' => 'Escreva um número inteiro, ou deixe vazio.']);
        }
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $day, $activity, $limit): void {
            $days = array_column($area->services->lugaresPadrao->ler((int) $round['rodada_id'], HrArea::user($request)), 'atual', 'dia');
            RoundArea::sameAs($request, self::defaultActivity($days[$day] ?? null));
            $area->services->lugaresPadrao->definir((int) $round['rodada_id'], $day, $activity, $limit, HrArea::user($request));
        });
        return self::settings($area, $request);
    }

    private static function setApprovals(HrArea $area, Request $request): array
    {
        $approvals = self::number($request, 'approvals');
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $approvals): void {
            RoundArea::sameAs($request, (int) $round['aprovacoes_necessarias']);
            $area->services->ajustes->mudarAprovacoes((int) $round['rodada_id'], $approvals, HrArea::user($request));
        }, Permission::VOLUNTARIO_APPROVE);
        return self::settings($area, $request);
    }

    private static function number(Request $request, string $field): int
    {
        $value = $request->body[$field] ?? null;
        return is_int($value) ? $value : throw ApiError::invalidFields([$field => 'Escreva um número inteiro.']);
    }
}
