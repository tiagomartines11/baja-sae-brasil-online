<?php
declare(strict_types=1);

namespace Baja\Api\App\Profile;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\Drafts;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * The card "Histórico no Baja" of the profile, which changes one event at a
 * time (BAJAAPP-135).
 *
 *     GET    profile/history/options   events and activities to choose from
 *     POST   profile/history           adds one event, with everything they did there
 *     PUT    profile/history           corrects one activity they added
 *     DELETE profile/history           removes one activity they added
 *     POST   profile/history/mistake   "this is wrong", about one of ours
 *     PUT    profile/history/never     "Nunca participei"
 *
 * All that change something answer with the whole card. The number of an event
 * comes from the page: the services look for it among what is this person's.
 */
final class HistoryEndpoints
{
    private const PATH = '/api/app/profile/history';
    private const FIELDS = ['evento' => 'event', 'evento_texto' => 'event_text', 'ano' => 'year', 'atividade' => 'activity', 'atividades' => 'activities', 'texto' => 'text'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        return [
            new Endpoint('GET', self::PATH . '/options', Access::forumAccount(), VolunteerArea::handler(self::options(...))),
            self::changing('POST', '', static fn(VolunteerArea $area, int $personId, Request $r) => $area->services->historicoProprio->adicionar($personId, $area->program, self::event($r) + ['atividades' => $r->body['activities'] ?? []])),
            self::changing('PUT', '', static fn(VolunteerArea $area, int $personId, Request $r) => $area->services->historicoProprio->corrigir($personId, $area->program, Drafts::number($r, 'id'), self::event($r) + ['atividade' => $r->body['activity'] ?? null])),
            self::changing('DELETE', '', static fn(VolunteerArea $area, int $personId, Request $r) => $area->services->historicoProprio->remover($personId, Drafts::number($r, 'id'))),
            self::changing('POST', '/mistake', static fn(VolunteerArea $area, int $personId, Request $r) => $area->services->historicoProprio->apontarErro($personId, Drafts::number($r, 'id'), self::text($r))),
            self::changing('PUT', '/never', static fn(VolunteerArea $area, int $personId, Request $r) => $area->services->historicoProprio->nuncaParticipei($personId, $area->program, self::yesOrNo($r, 'never'))),
        ];
    }

    /** @param \Closure(VolunteerArea, int, Request): mixed $change */
    private static function changing(string $method, string $path, \Closure $change): Endpoint
    {
        return new Endpoint($method, self::PATH . $path, Access::forumAccount(), VolunteerArea::handler(static function (VolunteerArea $area, Request $request) use ($change): array {
            $personId = $area->person($request);
            $card = static fn(): array => $area->services->perfil->cartao($personId, $area->program, 'historico');
            $card(); // Refused here, before anything changes, for somebody who does not have this card.
            try {
                $change($area, $personId, $request);
            } catch (RespostasInvalidas $invalid) {
                throw new RespostasInvalidas(array_combine(array_map(static fn(string $f): string => self::FIELDS[$f] ?? self::detail($f), array_keys($invalid->erros)), $invalid->erros));
            }
            return ['card' => CardView::card($card())];
        }));
    }

    private static function options(VolunteerArea $area, Request $request): array
    {
        $area->person($request);
        $options = $area->services->historicoProprio->opcoes($area->program);
        return [
            'events' => array_map(static fn(array $e): array => ['code' => $e['codigo'], 'name' => $e['nome'], 'year' => $e['ano']], $options['eventos']),
            'activities' => array_map(static fn(array $a): array => ['id' => (int) $a['atividade_catalogo_id'], 'name' => $a['nome'], 'level' => (int) $a['nivel'], 'asks_which' => $a['pede_qual']], $options['atividades']),
        ];
    }

    /** @return array<string, mixed> the services check the values */
    private static function event(Request $request): array
    {
        return ['evento' => $request->body['event'] ?? null, 'evento_texto' => $request->body['event_text'] ?? null, 'ano' => $request->body['year'] ?? null, 'quais' => $request->body['details'] ?? null];
    }

    /** "qual_12", what is wrong with the text about activity 12, is "detail_12" for the page. */
    public static function detail(string $field): string
    {
        return (string) preg_replace('/^qual_(?=\d+$)/', 'detail_', $field);
    }

    private static function text(Request $request): string
    {
        $text = $request->body['text'] ?? null;
        return is_string($text) ? $text : throw ApiError::invalidFields(['text' => 'Escreva o que está errado.']);
    }

    private static function yesOrNo(Request $request, string $field): bool
    {
        $answer = $request->body[$field] ?? null;
        return is_bool($answer) ? $answer : throw ApiError::invalidFields([$field => 'Responda sim ou não.']);
    }
}
