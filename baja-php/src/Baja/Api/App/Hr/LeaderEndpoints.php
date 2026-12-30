<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\AcessoRodada;

/**
 * Who leads each activity of a round: they write its demand (DemandEndpoints).
 * Under /api/app/manage/volunteers/:
 *
 *     GET  round/leaders?round=12   with their phone and e-mail. SAE's staff read it too (voluntario.read)
 *     POST round/leaders/find       who may be one: an approved volunteer, by a part of the name
 *     POST round/leaders/appoint    only who decides, and so is the next one
 *     POST round/leaders/remove
 *
 * Somebody with no forum account connected may be appointed, and gets the
 * access when they are appointed again after connecting one. "problem" says so.
 */
final class LeaderEndpoints
{
    /** How many people the search shows. More than that, and HR writes more of the name. */
    private const FOUND = 8;

    /** Lideres::daRodada(), motivo => for the page. */
    private const PROBLEMS = ['sem_conta' => 'no_account', 'sem_papel' => 'no_role', 'tirado' => 'taken_away', 'terminou' => 'ended'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, Permission $permission = Permission::VOLUNTARIO_APPROVE, array $query = []): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/round/leaders', self::leaders(...), Permission::VOLUNTARIO_READ, RoundArea::QUERY),
            // A POST, although it saves nothing: a name is never in an address.
            $endpoint('POST', '/round/leaders/find', self::find(...)),
            $endpoint('POST', '/round/leaders/appoint', self::appoint(...)),
            $endpoint('POST', '/round/leaders/remove', self::remove(...)),
        ];
    }

    /** "problem": only HR can do something about it, so nobody else is told. */
    private static function leaders(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $isHr = Shown::to($request)->toHr;
        [$id, $user] = [(int) $round['rodada_id'], HrArea::user($request)];
        $leaders = $area->services->lideres->daRodada($id, $user);
        return RoundArea::head($round) + [
            'may_change' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'activities' => array_map(static fn(array $a): array => [
                'id' => $a['atividade_id'], 'name' => $a['nome'], 'level' => $a['nivel'],
                'leaders' => array_map(static fn(array $l): array => ['person' => $l['pessoa_id'], 'name' => $l['nome'], 'phone' => $l['telefone'] === null ? null : Telefone::mostrar($l['telefone']), 'email' => $l['email'], 'problem' => !$isHr || $l['motivo'] === null ? null : self::PROBLEMS[$l['motivo']]], $leaders[$a['atividade_id']] ?? []),
            ], $area->services->demandas->opcoes($id, $user)['atividades']),
        ];
    }

    private static function find(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $text = HrArea::requiredText($request, 'text', 100, 'Escreva uma parte do nome.');
        [$program, $user] = [HrArea::program($request), HrArea::user($request)];
        // The registrations of a regional are of the program above it, where its HR may have no permission: there, whoever signed up for the event.
        $page = $area->services->programas->doCadastro($program) === $program
            ? $area->services->analiseCadastros->listar($program, ['texto' => $text, 'estado' => 'aprovado'], $user)
            : $area->services->analiseInscricoes->listar((int) $round['campanha_id'], ['texto' => $text, 'cadastro' => 'aprovado', 'estado' => 'enviada'], $user);
        return [
            'people' => array_map(static fn(array $p): array => ['person' => $p['pessoa_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'rank' => $p['cargo']['nome'] ?? null], array_slice($page->itens, 0, self::FOUND)),
            'total' => $page->total,
        ];
    }

    /** The service checks that this user may touch the person. That they were approved is asked here. */
    private static function appoint(HrArea $area, Request $request): array
    {
        $activity = self::activity($area, $request);
        $person = $request->body['person'] ?? null;
        $isApproved = is_int($person) && $area->services->banco->valor(
            Pessoas::DONO . " SELECT 1 FROM dono d JOIN voluntario_cadastro c ON c.pessoa_id = d.pessoa_id WHERE d.raiz = ? AND c.programa_id = ? AND c.estado = 'aprovado' LIMIT 1",
            [$area->services->pessoas->sobrevivente($person), $area->services->programas->doCadastro(HrArea::program($request))]
        ) !== null;
        if (!$isApproved) {
            throw ApiError::forbidden();
        }
        $area->services->lideres->nomear($activity, $person, HrArea::user($request));
        return self::leaders($area, $request);
    }

    private static function remove(HrArea $area, Request $request): array
    {
        $person = $request->body['person'] ?? null;
        $activity = self::activity($area, $request);
        $there = $area->services->lideres->daRodada(RoundArea::id($request), HrArea::user($request))[$activity] ?? [];
        // Somebody else took them out a moment ago: then it is done.
        if (is_int($person) && in_array($person, array_column($there, 'pessoa_id'), true)) {
            $area->services->lideres->tirar($activity, $person, HrArea::user($request));
        }
        return self::leaders($area, $request);
    }

    /** An activity of the round in the body. The round is of the program in the address. */
    private static function activity(HrArea $area, Request $request): int
    {
        $round = RoundArea::read($area, $request);
        $activity = $request->body['activity'] ?? null;
        $all = array_column($area->services->demandas->opcoes((int) $round['rodada_id'], HrArea::user($request))['atividades'], 'atividade_id');
        return in_array($activity, $all, true) ? $activity : throw ApiError::forbidden();
    }
}
