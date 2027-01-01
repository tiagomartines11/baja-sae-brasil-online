<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Pagina;

/**
 * The list of changes of an allocation (BAJAAPP-174). Under
 * /api/app/manage/volunteers/:
 *
 *     POST round/allocation/changes    for HR: every change, with the reasons
 *     POST round/led/changes           for who leads an activity: what touches
 *                                      theirs, and never a reason
 *
 * POST, as every list that comes a page at a time. They change nothing.
 */
final class AllocationLogEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round';
    /** The columns of the table, which are also what it can be sorted by: MudancasAlocacao::ORDENS. */
    private const SORT = ['when' => 'quando', 'who' => 'quem', 'person' => 'pessoa', 'day' => 'dia', 'from' => 'de', 'to' => 'para'];
    private const MADE_BY = ['rh' => 'hr', 'lider' => 'leader', 'espera' => 'waitlist', 'pessoa' => 'person'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('POST', self::PATH . '/allocation/changes', Access::permission(Permission::VOLUNTARIO_MANAGE), HrArea::handler(self::toHr(...)), Place::programa()),
            new Endpoint('POST', self::PATH . '/led/changes', Access::permission(Permission::VOLUNTARIO_DEMAND), HrArea::handler(self::toLeader(...)), Place::programaOuAtividade()),
        ];
    }

    private static function toHr(HrArea $area, Request $request): array
    {
        $by = HrArea::filters($request, ['made_by' => 'por'])['por'] ?? '';
        $asked = $by === '' ? '' : array_search($by, self::MADE_BY, true);
        if ($asked === false) {
            throw ApiError::invalidFields(['filters' => 'Filtro desconhecido.']);
        }
        $round = (int) RoundArea::read($area, $request)['rodada_id'];
        return self::answer($area->services->mudancasAlocacao->daRodada($round, HrArea::user($request), $asked, HrArea::sort($request, self::SORT), self::page($request)));
    }

    private static function toLeader(HrArea $area, Request $request): array
    {
        $round = RoundArea::ofProgram($area, $request, AcessoRodada::ler($area->services->banco, RoundArea::id($request)));
        HrArea::filters($request, []); // It has none.
        return self::answer($area->services->mudancasAlocacao->deQuemLidera((int) $round['rodada_id'], HrArea::user($request), HrArea::sort($request, self::SORT), self::page($request)));
    }

    private static function answer(Pagina $page): array
    {
        $place = static fn(?array $p): ?array => $p === null ? null : ['name' => $p['nome'], 'from' => AllocationView::hour($p['inicio']), 'to' => AllocationView::hour($p['fim'])];
        return [
            'items' => array_map(static fn(array $c): array => [
                'id' => $c['id'], 'at' => VolunteerArea::moment($c['quando']), 'by' => $c['quem'], 'made_by' => self::MADE_BY[$c['por']], 'person' => $c['candidatura_id'], 'name' => $c['nome'],
                'day' => $c['dia'], 'from' => $place($c['de']), 'to' => $place($c['para']), 'left_event' => $c['saiu'], 'reasons' => $c['motivos'],
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    private static function page(Request $request): int
    {
        $page = $request->body['page'] ?? 1;
        return is_int($page) ? $page : throw ApiError::invalidFields(['page' => 'Página desconhecida.']);
    }
}
