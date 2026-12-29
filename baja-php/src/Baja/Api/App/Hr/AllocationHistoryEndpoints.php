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
 * After the event: what each person did goes into their history, once somebody
 * says so (BAJAAPP-152). Under
 * /api/app/manage/volunteers/round/history:
 *
 *     GET  ?round=12    what it would write, how many were not marked, and what is in the way
 *     POST /write       writes them. "seen" is the "mark" of what the page said it would do
 *
 * Doing it twice writes nothing twice, and corrects what a mark now says
 * otherwise (HistoricoAlocacao).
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
            RoundArea::sameAs($request, $area->services->historicoAlocacao->previa((int) $round['rodada_id'], $user)['impressao']);
            $done = $area->services->historicoAlocacao->gravar((int) $round['rodada_id'], $user);
            return ['written' => $done['novos'], 'corrected' => $done['mudam']] + self::page($area, $request, $round);
        }, Permission::VOLUNTARIO_APPROVE);
    }

    private static function page(HrArea $area, Request $request, array $round): array
    {
        $user = HrArea::user($request);
        $preview = $area->services->historicoAlocacao->previa((int) $round['rodada_id'], $user);
        return [
            'new' => $preview['novos'], 'changed' => $preview['mudam'], 'same' => $preview['iguais'], 'extra' => $preview['sobram'],
            'present' => $preview['presentes'], 'absent' => $preview['ausentes'], 'unmarked' => $preview['sem_marca'], 'leaders_until' => $preview['lideres_ate'],
            'mark' => $preview['impressao'], 'cannot' => $preview['impede'], 'may_write' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
        ];
    }
}
