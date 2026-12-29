<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\ApiError;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;

/**
 * What the endpoints of setting up an event share (BAJAAPP-134).
 *
 * WORDS. Here an "event" is what HR calls one, "Nacional 2028", with all its
 * sign-ups together. Each sign-up is a "campaign": one for graduates, another
 * for students. To name an event, the page gives the number of any of its
 * campaigns.
 *
 * TIMES come and go without a time zone ("2027-01-07T09:00"), as the browser's
 * own field for a date and time has them.
 */
final class SetupArea
{
    /** The parameter of the address, for Endpoint::$query. */
    public const QUERY = ['event' => ['/^\d{1,9}$/', true]];

    /**
     * The event the request is about. One that is not of the program in the
     * address, or of one under it, answers like one that does not exist.
     *
     * @return array{nome: string, programa_id: string, evento_id: ?string, campanhas: list<array<string, mixed>>}
     */
    public static function event(HrArea $area, Request $request): array
    {
        $id = $request->body['event'] ?? $request->query['event'] ?? null;
        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
        foreach ($area->services->grupos->todos(HrArea::program($request), HrArea::user($request)) as $event) {
            if (in_array($id, array_map('intval', array_column($event['campanhas'], 'campanha_id')), true)) {
                return $event;
            }
        }
        throw ApiError::forbidden();
    }

    /** One sign-up of an event: here "event" is its own number, and not that of another campaign. */
    public static function campaign(HrArea $area, Request $request): int
    {
        self::event($area, $request);
        return (int) $request->body['event'];
    }

    /** What was on the screen, in one short text, to know later whether it changed. */
    public static function mark(mixed $shown): string
    {
        return hash('sha256', json_encode($shown, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** A text of the body that may be blank, and is null then. */
    public static function optionalText(Request $request, string $field): ?string
    {
        $value = HrArea::text($request, $field);
        return $value === '' ? null : $value;
    }

    /** An event in a list, or at the top of a page. */
    public static function head(array $event): array
    {
        return [
            'id' => (int) $event['campanhas'][0]['campanha_id'], 'name' => $event['nome'], 'program' => $event['programa_id'], 'linked_event' => $event['evento_id'],
            'campaigns' => array_map(static fn(array $c): array => [
                'id' => (int) $c['campanha_id'], 'name' => $c['nome'], 'state' => $c['estado'], 'audience' => $c['publico'], 'opens_at' => VolunteerArea::moment($c['abre_em']), 'closes_at' => VolunteerArea::moment($c['fecha_em']),
                'rounds' => array_map(static fn(array $r): array => [
                    'id' => (int) $r['rodada_id'], 'name' => $r['nome'], 'kind' => $r['conclusao'], 'from' => $r['inicio'], 'to' => $r['fim'], 'published_at' => VolunteerArea::moment($r['resultado_publicado_em']),
                ], $c['rodadas']),
            ], $event['campanhas']),
        ];
    }

    /** "2027-01-19 23:59:59", as stored, to "2027-01-19T23:59". */
    public static function localTime(?string $stored): ?string
    {
        return $stored === null ? null : str_replace(' ', 'T', substr($stored, 0, 16));
    }

    /** The other way around. 23:59 is the end of the day, up to its last second. Null when there is none. */
    public static function storedTime(mixed $sent, string $field): ?string
    {
        if ($sent === null || $sent === '') {
            return null;
        }
        if (!is_string($sent) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $sent) !== 1) {
            throw ApiError::invalidFields([$field => 'Confira a data e a hora.']);
        }
        return str_replace('T', ' ', $sent) . (str_ends_with($sent, 'T23:59') ? ':59' : ':00');
    }

    public static function day(mixed $sent, string $field): string
    {
        return is_string($sent) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $sent) === 1 ? $sent : throw ApiError::invalidFields([$field => 'Escolha um dia.']);
    }

    /**
     * A list of objects, each with an "id", by that id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function byId(mixed $sent, string $field): array
    {
        $list = [];
        foreach (is_array($sent) ? $sent : throw ApiError::invalidFields([$field => 'Falta esta parte.']) as $item) {
            if (!is_array($item) || !is_int($item['id'] ?? null)) {
                throw ApiError::invalidFields([$field => 'Falta dizer de qual se trata.']);
            }
            $list[$item['id']] = $item;
        }
        return $list;
    }

    /** A yes or no. */
    public static function bool(Request $request, string $field): bool
    {
        return is_bool($request->body[$field] ?? null) ? $request->body[$field] : throw ApiError::invalidFields([$field => 'Escolha sim ou não.']);
    }
}
