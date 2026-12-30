<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\AcessoRodada;

/**
 * Who works in an activity and in those below it, once the result is out.
 * Under /api/app/manage/volunteers/:
 *
 *     POST activity/people?prog=BAJA&activity=34
 *
 * For HR, and for who leads the activity.
 *
 * THE TELEPHONE is what Candidatos::daAtividade() gives, and nothing here adds
 * to it: a leader gets the one of whoever confirmed that they are coming, and
 * null for the others.
 */
final class PeopleEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        // A POST, although it saves nothing, like the other lists of people.
        return [new Endpoint('POST', RegistrationEndpoints::PATH . '/activity/people', Access::permission(Permission::VOLUNTARIO_DEMAND), HrArea::handler(self::people(...)), Place::programaOuAtividade())];
    }

    private static function people(HrArea $area, Request $request): array
    {
        $activity = (int) ($request->query['activity'] ?? 0);
        $s = $area->services;
        $round = $s->banco->valor('SELECT rodada_id FROM voluntario_atividade WHERE atividade_id = ?', [$activity]);
        RoundArea::ofProgram($area, $request, $round === null ? null : AcessoRodada::ler($s->banco, (int) $round));
        HrArea::filters($request, []);
        $page = $request->body['page'] ?? 1;
        $page = $s->candidatos->daAtividade($activity, HrArea::user($request), is_int($page) ? $page : throw ApiError::invalidFields(['page' => 'Página desconhecida.']));
        $hour = static fn(?string $moment): ?string => $moment === null ? null : substr($moment, 11, 5);
        return [
            'items' => array_map(static fn(array $p): array => [
                'id' => $p['candidatura_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'role' => $p['papel']['nome'] ?? null, 'state' => $p['estado'],
                'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']),
                'places' => array_map(static fn(array $l): array => ['line' => $l['demanda_id'], 'day' => $l['dia'], 'from' => $hour($l['inicio']), 'to' => $hour($l['fim']), 'activities' => $l['atividades']], $p['lugares']),
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }
}
