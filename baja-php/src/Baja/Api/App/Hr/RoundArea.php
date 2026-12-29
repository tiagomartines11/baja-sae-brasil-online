<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\ApiError;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Selecao\Selecoes;

/**
 * What every endpoint about one round needs: which round it is, whether this
 * user may touch it, and that nothing changed since the page was opened.
 *
 * TO CHANGE SOMETHING, change(). It locks the round before anything else, as
 * the services do, so two people of HR take turns. Inside, sameAs() compares
 * what the page had on the screen with what is there now. The lock is what makes
 * the comparison worth anything: nobody can change it in between.
 */
final class RoundArea
{
    /** The parameter of the address, for Endpoint::$query. */
    public const QUERY = ['round' => ['/^\d{1,9}$/', true]];

    /**
     * @param Permission $permission an endpoint that SAE's staff may call says VOLUNTARIO_READ. The default is the stricter one, for whoever forgets
     * @return array<string, mixed> the round's row, with programa_id, campanha, campanha_nome and campanha_estado
     */
    public static function read(HrArea $area, Request $request, Permission $permission = Permission::VOLUNTARIO_MANAGE): array
    {
        return self::find($area, $request, $permission, false);
    }

    /**
     * Everything inside happens, or nothing does.
     *
     * @template T
     * @param \Closure(array<string, mixed>): T $work gets the round's row, locked
     * @return T
     */
    public static function change(HrArea $area, Request $request, \Closure $work, Permission $permission = Permission::VOLUNTARIO_MANAGE): mixed
    {
        return $area->services->banco->transacao(static fn(): mixed => $work(self::find($area, $request, $permission, true)));
    }

    /** @throws ApiError when somebody changed it while the page was open */
    public static function sameAs(Request $request, mixed $now): void
    {
        if (!array_key_exists('seen', $request->body)) {
            throw ApiError::invalidFields(['seen' => 'Falta dizer o que estava na tela.']);
        }
        if ($request->body['seen'] !== $now) {
            throw new ApiError(409, ApiError::OUT_OF_DATE, 'Alguém mudou isto antes. Nada foi salvo. Recarregue a página para ver.');
        }
    }

    /** @return array{id: int, state: string} somebody of this round; of another one is "does not exist" */
    public static function personOf(HrArea $area, array $round, mixed $id): array
    {
        $state = is_int($id) ? $area->services->banco->valor('SELECT estado FROM voluntario_candidatura WHERE candidatura_id = ? AND rodada_id = ?', [$id, $round['rodada_id']]) : null;
        return $state === null ? throw ApiError::forbidden() : ['id' => $id, 'state' => (string) $state];
    }

    /** The round on every one of its pages. */
    public static function head(array $round): array
    {
        return [
            'id' => (int) $round['rodada_id'], 'name' => $round['nome'], 'event' => (int) $round['campanha_id'], 'event_name' => $round['campanha_nome'],
            'is_draft' => $round['campanha_estado'] === 'rascunho', 'kind' => $round['conclusao'], 'from' => $round['inicio'], 'to' => $round['fim'],
            'linked_event' => $round['evento_id'], 'published_at' => VolunteerArea::moment($round['resultado_publicado_em']),
        ];
    }

    /**
     * What is missing before a selection can run, in words. "about" is "event"
     * for the one HR solves right there, by choosing the event from a list.
     *
     * @param array<string, mixed> $round
     * @return list<array{text: string, about: ?string}>
     */
    public static function missing(HrArea $area, Request $request, array $round): array
    {
        return $round['resultado_publicado_em'] !== null ? [] : array_map(
            static fn(string $text): array => ['text' => $text, 'about' => $text === Selecoes::FALTA_EVENTO ? 'event' : null],
            $area->services->selecoes->falta((int) $round['rodada_id'], HrArea::user($request))
        );
    }

    /** Is there an approval of the selection that a change would undo? */
    public static function hasApproval(HrArea $area, Request $request, array $round): bool
    {
        $last = $round['resultado_publicado_em'] === null ? $area->services->selecoes->daRodada((int) $round['rodada_id'], HrArea::user($request))[0] ?? null : null;
        return $last !== null && ($last['estado'] === 'aprovada' || in_array(true, array_column($area->services->selecoes->ler($last['selecao_id'], HrArea::user($request))['aprovacoes'], 'vale'), true));
    }

    /** One of the program in the address, or of a program under it. One of another program answers like one that does not exist. */
    private static function find(HrArea $area, Request $request, Permission $permission, bool $lock): array
    {
        return self::ofProgram($area, $request, AcessoRodada::exigir($area->services->banco, self::id($request), HrArea::user($request), $permission, $lock));
    }

    /** Which round the address or the body names; 0 when it is not a number, and no round is 0. */
    public static function id(Request $request): int
    {
        $id = $request->body['round'] ?? $request->query['round'] ?? null;
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
    }

    /** @param array<string, mixed>|null $round */
    public static function ofProgram(HrArea $area, Request $request, ?array $round): array
    {
        $program = HrArea::program($request);
        if ($round === null || !in_array($round['programa_id'], [$program, ...$area->services->cadastros->programasAbaixo($program)], true)) {
            throw ApiError::forbidden();
        }
        return $round;
    }
}
