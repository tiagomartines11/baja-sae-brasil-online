<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Alocacao\Mudanca;

/**
 * The allocation for who leads an activity (BAJAAPP-174). Under
 * /api/app/manage/volunteers/:
 *
 *     GET  round/led?round=12        who works in their activities, on each day
 *     POST round/led/change          rehearses a change, or makes it
 *     POST round/led/was-saved       the answer was lost on the way: did it work?
 *
 * WHO. The address says which activity they lead: ?prog=BAJA&activity=34. That
 * only opens the door. What they may see and change is asked again by
 * AlocacaoLider and AlcadaLider, for each place, so another number in the
 * address or in the body gives nothing more.
 *
 * TWO CHANGES: "move", to an activity at the same hours, and "swap". The rest of
 * AllocationEndpoints is not here, and its services refuse it to a leader too.
 *
 * A change is sent twice, and answers like the one of HR, with the page as it is
 * now. Without "tell" and "reason": who has to be told is told, and a leader gives
 * no reason.
 */
final class LedAllocationEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/led';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission(Permission::VOLUNTARIO_DEMAND), HrArea::handler($handler), Place::programaOuAtividade(), $query
        );
        return [
            $endpoint('GET', '', self::board(...), RoundArea::QUERY),
            $endpoint('POST', '/change', self::change(...)),
            $endpoint('POST', '/was-saved', self::wasSaved(...)),
        ];
    }

    private static function board(HrArea $area, Request $request): array
    {
        return self::view($area, $request, self::round($area, $request));
    }

    /** See LedAllocation in docs/app-api.yaml. */
    private static function view(HrArea $area, Request $request, array $round): array
    {
        $b = $area->services->alocacaoLider->quadro((int) $round['rodada_id'], HrArea::user($request));
        return [
            'id' => $b['rodada_id'], 'name' => $b['nome'], 'event_name' => $b['campanha'], 'from' => $b['inicio'], 'to' => $b['fim'],
            'today' => $area->services->relogio->now()->format('Y-m-d'), 'why_not' => $b['porque'],
            'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome'], 'level' => $a['nivel'], 'is_led' => $a['lidera']], $b['atividades']),
            'days' => array_map(static fn(array $d): array => ['day' => $d['dia'], 'activities' => array_map(static fn(array $a): array => [
                'id' => $a['atividade_id'], 'count' => $a['conta'], 'by_default' => $a['no_padrao'],
                'people' => array_map(static fn(array $p): array => [
                    'person' => $p['candidatura_id'], 'line' => $p['demanda_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'role' => $p['papel'], 'state' => $p['estado'],
                    'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']), 'place_from' => AllocationView::hour($p['lugar_inicio']), 'from' => AllocationView::hour($p['inicio']), 'to' => AllocationView::hour($p['fim']), 'why_not' => $p['porque'],
                ], $a['pessoas']),
            ], $d['atividades'])], $b['dias']),
        ];
    }

    private static function change(HrArea $area, Request $request): array
    {
        $round = self::round($area, $request);
        $body = $request->body;
        $rehearsal = is_bool($body['rehearsal'] ?? null) ? $body['rehearsal'] : throw ApiError::invalidFields(['rehearsal' => 'Falta dizer se é para salvar.']);
        $how = Mudanca::doLider(HrArea::user($request), ($body['confirmed'] ?? false) === true, AllocationEndpoints::worked($request), $rehearsal, $rehearsal ? null : AllocationEndpoints::mark($request));
        try {
            $done = self::make($area, $round, $body['change'] ?? null, $how);
        } catch (Recusado $refused) {
            // Only when the page did not send back what the rehearsal asked them to confirm.
            throw $refused->motivo === Recusado::CONFIRMAR ? new ApiError(409, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()) : $refused;
        }
        return AllocationView::change($done, $area->services->relogio->now()->format('Y-m-d H:i:s')) + [
            'counts' => array_map(static fn(array $c): array => ['activity' => $c['atividade_id'], 'name' => $c['atividade'], 'before' => $c['antes'], 'now' => $c['depois']], $done['contagens']),
            'board' => $rehearsal || !$done['salvou'] ? null : self::view($area, $request, $round),
        ];
    }

    /** @param mixed $change see LedAllocationChange in docs/app-api.yaml @return array<string, mixed> Alocacoes' "Feito" */
    private static function make(HrArea $area, array $round, mixed $change, Mudanca $how): array
    {
        $change = is_array($change) ? $change : [];
        $number = static fn(mixed $value): int => is_int($value) ? $value : throw AllocationEndpoints::notUnderstood();
        $person = static fn(string $field): int => RoundArea::personOf($area, $round, $change[$field] ?? null)['id'];
        $s = $area->services->alocacaoLider;
        return match ($change['kind'] ?? null) {
            'move' => $s->mover($person('person'), $number($change['line'] ?? null), $number(($change['to']['kind'] ?? null) === 'same_hours' ? $change['to']['activity'] ?? null : null), $how),
            'swap' => $s->trocar($person('person'), $number($change['line'] ?? null), $person('other'), $number($change['other_line'] ?? null), $how),
            default => throw AllocationEndpoints::notUnderstood(),
        };
    }

    /** Saved means: since the rehearsal, this same user put one of these people somewhere. Waits for a change still being saved. */
    private static function wasSaved(HrArea $area, Request $request): array
    {
        $round = self::round($area, $request);
        $since = is_string($request->body['since'] ?? null) ? $request->body['since'] : throw AllocationEndpoints::notUnderstood();
        $isNew = static fn(?string $when): bool => $when !== null && VolunteerArea::moment($when) >= $since;
        $changed = array_filter(
            $area->services->alocacaoLider->ultimas((int) $round['rodada_id'], AllocationEndpoints::numbers($request->body['people'] ?? null, 'people', 1), HrArea::user($request)),
            static fn(array $u): bool => $isNew($u['mudou'])
        );
        return ['saved' => $changed !== [], 'told_people' => array_keys(array_filter($changed, static fn(array $u): bool => $isNew($u['avisou']))), 'board' => $changed === [] ? null : self::view($area, $request, $round)];
    }

    /** The round, once it is certain that this user leads something there, or writes its demand. */
    private static function round(HrArea $area, Request $request): array
    {
        $round = RoundArea::ofProgram($area, $request, AcessoRodada::ler($area->services->banco, RoundArea::id($request)));
        return self::reads($area, $round, HrArea::user($request)) ? $round : throw ApiError::forbidden();
    }

    private static function reads(HrArea $area, array $round, User $user): bool
    {
        return AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_DEMAND) || $area->services->alocacaoLider->lidera($round, $user);
    }
}
