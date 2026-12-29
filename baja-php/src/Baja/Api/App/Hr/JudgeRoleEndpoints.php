<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;

/**
 * The roles of the judge area that come with an activity (BAJAAPP-152). Under
 * /api/app/manage/volunteers/round/roles:
 *
 *     GET  ?round=12    which role each activity needs, who should get one, and who should lose one
 *     POST /choose      which role an activity needs
 *     POST /give        to the people somebody chose from the list
 *     POST /take        away, the same
 *
 * NO ROLE IS GIVEN OR TAKEN AWAY BY ITSELF. Moving somebody only changes the
 * list. "give" and "take" say exactly who and what, and somebody presses.
 *
 * WHO MAY is not only voluntario.manage. Each role is checked by the rules of
 * the roles (RoleGranting), so HR sees the list and usually cannot give them.
 * That is why one refused person does not stop the others: "refused" says who
 * and why.
 */
final class JudgeRoleEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/roles';
    /** In one request. The page sends a long list in parts. */
    private const MOST = 20;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, Permission $permission, array $query = []): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '', self::roles(...), Permission::VOLUNTARIO_MANAGE, RoundArea::QUERY),
            $endpoint('POST', '/choose', self::choose(...), Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/give', self::give(...), Permission::VOLUNTARIO_MANAGE),
            $endpoint('POST', '/take', self::take(...), Permission::VOLUNTARIO_MANAGE),
        ];
    }

    private static function roles(HrArea $area, Request $request): array
    {
        return self::page($area, $request, RoundArea::read($area, $request));
    }

    /** {"round": 12, "activity": 34, "seen": null, "role": "judge"} */
    private static function choose(HrArea $area, Request $request): array
    {
        $role = $request->body['role'] ?? null;
        if ($role !== null && !is_string($role)) {
            throw ApiError::invalidFields(['role' => 'Escolha um acesso da lista.']);
        }
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $role): array {
            $now = array_column($area->services->papeisAlocacao->daRodada((int) $round['rodada_id'], HrArea::user($request)), null, 'atividade_id')[is_int($request->body['activity'] ?? null) ? $request->body['activity'] : 0] ?? throw ApiError::forbidden();
            RoundArea::sameAs($request, $now['papel']);
            $area->services->papeisAlocacao->definir($now['atividade_id'], $role, HrArea::user($request));
            return self::page($area, $request, $round);
        }, Permission::VOLUNTARIO_APPROVE);
    }

    /** {"round": 12, "people": [{"person": 56, "activity": 34}]} */
    private static function give(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $people = self::chosen($request, 'people');
        // All of them first: nobody gets a role from a request that is wrong.
        foreach ($people as $p) {
            RoundArea::personOf($area, $round, is_array($p) ? ($p['person'] ?? null) : null);
            if (!is_int($p['activity'] ?? null)) {
                throw ApiError::invalidFields(['people' => 'Falta dizer a atividade.']);
            }
        }
        return self::each($area, $request, $round, $people, static fn(array $p) => $area->services->papeisAlocacao->dar($p['person'], $p['activity'], HrArea::user($request)));
    }

    /** {"round": 12, "grants": [78]}. One of another round is like one that ended: "not on the list any more". */
    private static function take(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $grants = self::chosen($request, 'grants');
        $here = array_column($area->services->papeisAlocacao->pendentes((int) $round['rodada_id'], HrArea::user($request))['tirar'], 'grant_id');
        return self::each($area, $request, $round, $grants, static function (mixed $grant) use ($area, $request, $here): void {
            if (!in_array($grant, $here, true)) {
                throw new Recusado(Recusado::ESTADO, 'Este acesso já terminou, ou a pessoa voltou a precisar dele.');
            }
            $area->services->papeisAlocacao->tirar($grant, HrArea::user($request));
        });
    }

    /** @return list<mixed> */
    private static function chosen(Request $request, string $field): array
    {
        $chosen = $request->body[$field] ?? null;
        return is_array($chosen) && array_is_list($chosen) && $chosen !== [] && count($chosen) <= self::MOST ? $chosen
            : throw ApiError::invalidFields([$field => 'Escolha de 1 a ' . self::MOST . ' de cada vez.']);
    }

    /** One by one, each in a transaction of the service's. "refused" has the place in the list that was sent, and why. */
    private static function each(HrArea $area, Request $request, array $round, array $chosen, \Closure $do): array
    {
        $refused = [];
        foreach ($chosen as $index => $one) {
            try {
                $do($one);
            } catch (Recusado $why) {
                if (!in_array($why->motivo, [Recusado::SEM_PERMISSAO, Recusado::ESTADO, Recusado::CONTA_EM_USO], true)) {
                    throw $why;
                }
                $refused[] = ['index' => $index, 'reason' => $why->getMessage()];
            }
        }
        return ['done' => count($chosen) - count($refused), 'refused' => $refused] + self::page($area, $request, $round);
    }

    private static function page(HrArea $area, Request $request, array $round): array
    {
        $user = HrArea::user($request);
        $id = (int) $round['rodada_id'];
        $pending = $area->services->papeisAlocacao->pendentes($id, $user);
        return [
            'published_at' => VolunteerArea::moment($round['resultado_publicado_em']),
            'may_choose' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'activities' => array_map(static fn(array $a): array => [
                'id' => $a['atividade_id'], 'name' => $a['nome'], 'role' => $a['papel'], 'place' => $a['onde'],
                'roles' => array_map(static fn(array $p): array => ['code' => $p['codigo'], 'name' => $p['nome']], $a['papeis']),
            ], $area->services->papeisAlocacao->daRodada($id, $user)),
            'give' => array_map(static fn(array $d): array => [
                'person' => $d['candidatura_id'], 'name' => $d['nome'], 'activity' => $d['atividade_id'], 'activity_name' => $d['atividade'], 'role' => $d['papel'], 'place' => $d['onde'],
                'until' => VolunteerArea::moment($d['ate']), 'is_confirmed' => $d['confirmada'], 'cannot' => $d['impede'],
            ], $pending['dar']),
            'take' => array_map(static fn(array $t): array => [
                'grant' => $t['grant_id'], 'person' => $t['candidatura_id'], 'name' => $t['nome'], 'role' => $t['papel'], 'place' => $t['onde'], 'until' => VolunteerArea::moment($t['ate']), 'may_take' => $t['pode'],
            ], $pending['tirar']),
        ];
    }
}
