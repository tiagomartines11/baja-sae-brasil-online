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
use Baja\Voluntario\LinhasDemanda;
use Baja\Voluntario\Selecao\RegrasInvalidas;

/**
 * The rules of a round. Under /api/app/manage/volunteers/:
 *
 *     GET  round/rules?round=12     the draft, the version that applies, and what a formula may use
 *     POST round/rules              writes the draft
 *     POST round/rules/publish      from now on it applies, and never changes. Only who decides
 *
 * WHAT WAS ON THE SCREEN is a "mark": it is another one as soon as the version
 * is another, or says something else. It is compared before saving and before
 * publishing, so nobody publishes words of a colleague that they never read.
 */
final class RuleEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission $permission = Permission::VOLUNTARIO_MANAGE): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/round/rules', self::rules(...), RoundArea::QUERY),
            $endpoint('POST', '/round/rules', self::save(...)),
            $endpoint('POST', '/round/rules/publish', self::publish(...), permission: Permission::VOLUNTARIO_APPROVE),
        ];
    }

    private static function rules(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $id = (int) $round['rodada_id'];
        ['rascunho' => $draft, 'publicada' => $published] = $area->services->regras->ler($id, HrArea::user($request));
        $version = static fn(array $v): array => ['id' => $v['versao_id'], 'number' => $v['numero'], 'mark' => self::mark($v), 'rules' => RuleWords::toPage($v['definicao'])];
        return RoundArea::head($round) + [
            'draft' => $draft === null ? null : $version($draft) + ['updated_at' => VolunteerArea::moment($draft['atualizado_em'])],
            'published' => $published === null ? null : $version($published) + ['published_at' => VolunteerArea::moment($published['publicada_em']), 'by' => $published['por']],
            'has_approval' => RoundArea::hasApproval($area, $request, $round),
            'days' => LinhasDemanda::dias($round),
            'facts' => array_map(static fn(array $f): array => ['code' => $f['codigo'], 'name' => $f['nome'], 'type' => $f['tipo'], 'explanation' => $f['explicacao']], $area->services->regras->fatos($id, HrArea::user($request))),
            'other_rounds' => array_values(array_map(
                static fn(array $r): array => ['code' => "{$r['campanha']}/{$r['codigo']}", 'name' => "{$r['campanha_nome']}: {$r['nome']}", 'kind' => $r['conclusao']],
                array_filter(RoundEndpoints::rowsOf($area, $request), static fn(array $r): bool => (int) $r['rodada_id'] !== $id)
            )),
        ];
    }

    private static function save(HrArea $area, Request $request): array
    {
        $rules = $request->body['rules'] ?? null;
        if (!is_array($rules)) {
            throw ApiError::invalidFields(['rules' => 'Faltam as regras.']);
        }
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $rules): void {
            $newest = $area->services->regras->maisNova((int) $round['rodada_id']);
            RoundArea::sameAs($request, $newest === null ? null : self::mark($newest));
            try {
                $area->services->regras->salvar((int) $round['rodada_id'], RuleWords::fromPage($rules), HrArea::user($request));
            } catch (RegrasInvalidas $wrong) {
                throw ApiError::invalidFields(RuleWords::errors($wrong->erros));
            }
        });
        return self::rules($area, $request);
    }

    private static function publish(HrArea $area, Request $request): array
    {
        RoundArea::change($area, $request, static function (array $round) use ($area, $request): void {
            $newest = $area->services->regras->maisNova((int) $round['rodada_id']);
            RoundArea::sameAs($request, $newest === null ? null : self::mark($newest));
            if ($newest === null) {
                throw new ApiError(409, ApiError::NOT_POSSIBLE_NOW, 'Ainda não há regras para publicar.');
            }
            $area->services->regras->publicar($newest['versao_id'], HrArea::user($request));
        }, Permission::VOLUNTARIO_APPROVE);
        return self::rules($area, $request);
    }

    private static function mark(array $version): string
    {
        return substr(hash('sha256', $version['versao_id'] . json_encode($version['definicao'], JSON_THROW_ON_ERROR)), 0, 16);
    }
}
