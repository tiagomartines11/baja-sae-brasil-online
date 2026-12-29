<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Preparo\Grupos;

/**
 * HR sets up one round (BAJAAPP-134): which activities it has, and what it
 * asks people after the selection. Under /api/app/manage/volunteers/setup/:
 *
 *     GET  round?round=3    both, and what there is to choose from
 *     POST activities       the activities the round has from now on
 *     POST items            one more item
 *     POST item/review      what changing an item would do
 *     POST item             changes it, or switches it off
 *
 * Once sign-up is open the services ask for voluntario.approve (Grupos).
 */
final class SetupRoundEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint(
            $method,
            RegistrationEndpoints::PATH . '/setup' . $path,
            Access::permission(Permission::VOLUNTARIO_MANAGE),
            HrArea::handler($handler),
            Place::programa(),
            $query
        );
        return [
            $endpoint('GET', '/round', self::round(...), RoundArea::QUERY),
            $endpoint('POST', '/activities', self::saveActivities(...)),
            $endpoint('POST', '/items', self::addItem(...)),
            $endpoint('POST', '/item/review', self::reviewItem(...)),
            $endpoint('POST', '/item', self::saveItem(...)),
        ];
    }

    private static function round(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        [$id, $user] = [(int) $round['rodada_id'], HrArea::user($request)];
        $choices = $area->services->itensRodada->opcoes($id, $user);
        $activities = self::activities($area, $request, $id);
        return RoundArea::head($round) + [
            'may_change' => Grupos::podeMudar(['estado' => $round['campanha_estado'], 'programa_id' => $round['programa_id']], $user),
            'mark' => self::activitiesMark($activities), 'activities' => $activities, 'items' => self::items($area, $request, $id),
            'forms' => array_map(static fn(array $f): array => ['id' => $f['formulario_id'], 'name' => $f['nome'], 'used_in' => $f['usado_em']], $choices['formularios']),
            'texts' => array_map(static fn(array $t): array => ['id' => (int) $t['texto_id'], 'title' => $t['titulo'], 'version' => $t['versao']], $choices['textos']),
        ];
    }

    private static function activities(HrArea $area, Request $request, int $round): array
    {
        return array_map(static fn(array $a): array => [
            'id' => $a['atividade_catalogo_id'], 'name' => $a['nome'], 'level' => $a['nivel'], 'is_in_round' => $a['atividade_id'] !== null, 'is_shown' => $a['mostrar_ao_voluntario'], 'judges_teams' => $a['avalia_equipes'], 'held_by' => $a['prende'],
        ], $area->services->atividadesRodada->ler($round, HrArea::user($request)));
    }

    /** Only what HR decides here: somebody signing up meanwhile is no reason to start again. */
    private static function activitiesMark(array $activities): string
    {
        return SetupArea::mark(array_map(static fn(array $a): array => [$a['id'], $a['is_in_round'], $a['is_shown'], $a['judges_teams']], $activities));
    }

    private static function items(HrArea $area, Request $request, int $round): array
    {
        return array_map(static function (array $i): array {
            $item = [
                'id' => $i['item_id'], 'name' => $i['nome'], 'help' => $i['ajuda'], 'kind' => $i['tipo'], 'deadline' => SetupArea::localTime($i['prazo']), 'reminders' => $i['lembretes'],
                'days_for_called' => $i['dias_para_chamados'], 'is_active' => $i['ativo'], 'form' => $i['formulario'], 'text' => $i['texto'],
            ];
            return $item + ['done' => $i['feitos'], 'to_do' => $i['faltam'], 'own_deadline' => $i['com_prazo_proprio'], 'mark' => SetupArea::mark($item)];
        }, $area->services->itensRodada->ler($round, HrArea::user($request)));
    }

    private static function saveActivities(HrArea $area, Request $request): array
    {
        $kept = [];
        foreach (SetupArea::byId($request->body['activities'] ?? null, 'activities') as $id => $a) {
            if (!is_bool($a['is_shown'] ?? null) || !is_bool($a['judges_teams'] ?? null)) {
                throw ApiError::invalidFields(['activities' => 'Escolha sim ou não.']);
            }
            $kept[$id] = ['mostrar_ao_voluntario' => $a['is_shown'], 'avalia_equipes' => $a['judges_teams']];
        }
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $kept): void {
            RoundArea::sameAs($request, self::activitiesMark(self::activities($area, $request, (int) $round['rodada_id'])));
            $area->services->atividadesRodada->mudar((int) $round['rodada_id'], $kept, HrArea::user($request));
        });
        return self::round($area, $request);
    }

    private static function addItem(HrArea $area, Request $request): array
    {
        $kind = HrArea::requiredText($request, 'kind', 20, 'Escolha o tipo.');
        RoundArea::change($area, $request, static fn(array $round): int => $area->services->itensRodada->adicionar((int) $round['rodada_id'], self::fields($request) + [
            'tipo' => $kind, 'formulario_id' => self::number($request, 'form'), 'texto_id' => self::number($request, 'text'),
        ], HrArea::user($request)));
        return self::round($area, $request);
    }

    private static function reviewItem(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        return ['effects' => $area->services->itensRodada->previa(self::item($area, $request, $round)['id'], self::fields($request) + ['ativo' => SetupArea::bool($request, 'is_active')], HrArea::user($request))];
    }

    private static function saveItem(HrArea $area, Request $request): array
    {
        RoundArea::change($area, $request, static function (array $round) use ($area, $request): void {
            $item = self::item($area, $request, $round);
            RoundArea::sameAs($request, $item['mark']);
            $area->services->itensRodada->mudar($item['id'], self::fields($request) + ['ativo' => SetupArea::bool($request, 'is_active')], HrArea::user($request));
        });
        return self::round($area, $request);
    }

    /** The item the request is about. One of another round answers like one that does not exist. */
    private static function item(HrArea $area, Request $request, array $round): array
    {
        return array_column(self::items($area, $request, (int) $round['rodada_id']), null, 'id')[self::number($request, 'item') ?? 0] ?? throw ApiError::forbidden();
    }

    /** What may be written about an item, new or not. */
    private static function fields(Request $request): array
    {
        return [
            'nome' => HrArea::requiredText($request, 'name', 120, 'Escreva o nome.'), 'ajuda' => SetupArea::optionalText($request, 'help'), 'prazo' => SetupArea::storedTime($request->body['deadline'] ?? null, 'deadline'),
            'lembretes' => SetupArea::optionalText($request, 'reminders'), 'dias_para_chamados' => self::number($request, 'days_for_called'),
        ];
    }

    private static function number(Request $request, string $field): ?int
    {
        $value = $request->body[$field] ?? null;
        return $value === null || is_int($value) ? $value : throw ApiError::invalidFields([$field => 'Escreva um número.']);
    }
}
