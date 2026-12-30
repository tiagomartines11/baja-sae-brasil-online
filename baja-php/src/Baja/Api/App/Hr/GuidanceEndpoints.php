<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;

/**
 * The WhatsApp group and the note of each activity (BAJAAPP-131, part 5): what
 * the people who work there need to find each other. Under
 * /api/app/manage/volunteers/:
 *
 *     GET  round/guidance?round=12     the activities this user may write in
 *     POST round/guidance/save         one activity's link and note
 *
 * WHO. HR, and who leads an activity, there and below: they add it to the
 * address, ?prog=BAJA&activity=34, as in DemandEndpoints. The service checks
 * each activity again.
 *
 * WHOEVER HAS THE LINK CAN ENTER THE GROUP. So it is only in the answer of
 * these two and of the volunteer's own page: never in an address, an error or a log.
 */
final class GuidanceEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission(Permission::VOLUNTARIO_DEMAND), HrArea::handler($handler), Place::programaOuAtividade(), $query
        );
        return [
            $endpoint('GET', '/round/guidance', self::guidance(...), RoundArea::QUERY),
            $endpoint('POST', '/round/guidance/save', self::save(...)),
        ];
    }

    private static function guidance(HrArea $area, Request $request): array
    {
        $round = self::round($area, $request);
        return RoundArea::head($round) + ['activities' => self::activities($area, $request, $round)];
    }

    private static function save(HrArea $area, Request $request): array
    {
        [$link, $note] = [HrArea::text($request, 'whatsapp'), HrArea::text($request, 'note')];
        return $area->services->banco->transacao(static function () use ($area, $request, $link, $note): array {
            $round = self::round($area, $request, lock: true);
            // One this user may not write in answers like one that does not exist.
            $now = array_column(self::activities($area, $request, $round), null, 'id')[is_int($request->body['activity'] ?? null) ? $request->body['activity'] : 0] ?? throw ApiError::forbidden();
            RoundArea::sameAs($request, ['whatsapp' => $now['whatsapp'], 'note' => $now['note']]);
            $area->services->orientacoes->salvar($now['id'], $link, $note, HrArea::user($request));
            return RoundArea::head($round) + ['activities' => self::activities($area, $request, $round)];
        });
    }

    /** @return list<array<string, mixed>> */
    private static function activities(HrArea $area, Request $request, array $round): array
    {
        return array_map(static fn(array $a): array => [
            'id' => $a['atividade_id'], 'name' => $a['nome'], 'level' => $a['nivel'], 'whatsapp' => $a['whatsapp'], 'note' => $a['nota'],
            // What the people there read. It may come from an activity above.
            'read' => ['whatsapp' => $a['vale']['whatsapp'], 'note' => $a['vale']['nota'], 'whatsapp_from' => $a['vem_de']['whatsapp'], 'note_from' => $a['vem_de']['nota']],
        ], $area->services->orientacoes->listar((int) $round['rodada_id'], HrArea::user($request)));
    }

    /** The service asks for the permission on each activity: here, only that the round is of the program in the address. */
    private static function round(HrArea $area, Request $request, bool $lock = false): array
    {
        return RoundArea::ofProgram($area, $request, AcessoRodada::ler($area->services->banco, RoundArea::id($request), $lock));
    }
}
