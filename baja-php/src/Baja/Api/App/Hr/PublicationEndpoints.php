<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;

/**
 * Publishing the result of a round. It cannot be undone, and it sends e-mails.
 * Under /api/app/manage/volunteers/:
 *
 *     GET  round/publication?round=12   what it would do, and what is in the way
 *     POST round/publish                only who decides
 *
 * TO PUBLISH, HR types the name of the round, and the page sends the counts it
 * showed. When somebody left or signed up meanwhile, nothing is published and
 * HR reads the new counts first.
 */
final class PublicationEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, Permission $permission, array $query = []): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/round/publication', self::publication(...), Permission::VOLUNTARIO_MANAGE, RoundArea::QUERY),
            $endpoint('POST', '/round/publish', self::publish(...), Permission::VOLUNTARIO_APPROVE),
        ];
    }

    private static function publication(HrArea $area, Request $request): array
    {
        [$user, $round] = [HrArea::user($request), RoundArea::read($area, $request)];
        $id = (int) $round['rodada_id'];
        $would = $area->services->publicacao->previa($id, $user);
        return RoundArea::head($round) + [
            'published_by' => $area->services->publicacao->quando($id)['por'] ?? null,
            'may_publish' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'counts' => self::counts($would),
            'blocked' => $round['resultado_publicado_em'] === null ? $would['impede'] : null,
            // The e-mail asks who was selected to confirm on their page. Without such an item the page has no button.
            'asks_to_confirm' => $area->services->banco->valor("SELECT 1 FROM voluntario_item WHERE rodada_id = ? AND tipo = 'confirmacao' AND ativo = 1 LIMIT 1", [$id]) !== null,
        ];
    }

    private static function publish(HrArea $area, Request $request): array
    {
        $typed = HrArea::requiredText($request, 'name', 200, 'Digite o nome da rodada.');
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $typed): void {
            if (mb_strtolower($typed) !== mb_strtolower(trim($round['nome']))) {
                throw ApiError::invalidFields(['name' => 'O nome não é o desta rodada. Nada foi publicado.']);
            }
            $id = (int) $round['rodada_id'];
            RoundArea::sameAs($request, self::counts($area->services->publicacao->previa($id, HrArea::user($request))));
            try {
                $area->services->publicacao->publicar($id, HrArea::user($request));
            } catch (Recusado $refused) {
                // Of a round that exists, it is the text of an e-mail that does not.
                throw $refused->motivo === Recusado::NAO_EXISTE
                    ? new ApiError(409, ApiError::NOT_POSSIBLE_NOW, 'Falta cadastrar o texto de um dos e-mails do resultado. Nada foi publicado.') : $refused;
            }
        }, Permission::VOLUNTARIO_APPROVE);
        return self::publication($area, $request);
    }

    /** @param array<string, mixed> $would see Publicacao::previa() @return array<string, int> */
    private static function counts(array $would): array
    {
        return ['selected' => $would['selecionados'], 'waitlist' => $would['lista_de_espera'], 'not_eligible' => $would['nao_elegiveis'], 'refused' => $would['recusados'], 'no_result' => $would['sem_resultado']];
    }
}
