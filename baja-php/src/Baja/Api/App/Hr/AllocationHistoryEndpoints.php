<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;

/**
 * After the event: what each person was allocated to goes into their history,
 * once somebody says so (BAJAAPP-152). Under
 * /api/app/manage/volunteers/round/history:
 *
 *     GET  ?round=12    how many facts it would write, and what is in the way
 *     POST /write       writes them. "seen" is how many the page said it would
 *
 * Doing it twice writes nothing twice (HistoricoAlocacao).
 */
final class AllocationHistoryEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/history';

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', self::PATH, Access::permission(Permission::VOLUNTARIO_MANAGE), HrArea::handler(self::preview(...)), Place::programa(), RoundArea::QUERY),
            new Endpoint('POST', self::PATH . '/write', Access::permission(Permission::VOLUNTARIO_APPROVE), HrArea::handler(self::write(...)), Place::programa()),
        ];
    }

    private static function preview(HrArea $area, Request $request): array
    {
        return self::page($area, $request, RoundArea::read($area, $request));
    }

    private static function write(HrArea $area, Request $request): array
    {
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request): array {
            $user = HrArea::user($request);
            RoundArea::sameAs($request, $area->services->historicoAlocacao->previa((int) $round['rodada_id'], $user)['novos']);
            $written = $area->services->historicoAlocacao->gravar((int) $round['rodada_id'], $user)['novos'];
            return ['written' => $written] + self::page($area, $request, $round);
        }, Permission::VOLUNTARIO_APPROVE);
    }

    private static function page(HrArea $area, Request $request, array $round): array
    {
        $user = HrArea::user($request);
        $preview = $area->services->historicoAlocacao->previa((int) $round['rodada_id'], $user);
        return ['new' => $preview['novos'], 'same' => $preview['iguais'], 'extra' => $preview['sobram'], 'cannot' => $preview['impede'], 'may_write' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE)];
    }
}
