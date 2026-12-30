<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Voluntario\Presencas;

/**
 * Who came to work, day by day (BAJAAPP-154). Under
 * /api/app/manage/volunteers/attendance:
 *
 *     GET  ""      the events I may mark now
 *     GET  /day    who works on a day, by activity, and what is marked
 *     POST /mark   some marks. Each one is saved, or not, by itself
 *
 * WHO MAY. HR, SAE's staff only to read (voluntario.read), and who leads an
 * activity, also in the two days after the event when their role has already
 * ended. No permission can say that, so these addresses ask only for a login,
 * and the service (Presencas) decides about each round and each activity.
 * AttendanceTest goes through all of them.
 *
 * FOR A PHONE WITH A BAD SIGNAL. The page may send the same marks twice, and
 * hours late. Presencas says how that is safe. No telephone and no photo is
 * here: a leader has those on another page, until the event ends.
 */
final class AttendanceEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/attendance';

    private const MARKS = ['came' => Presencas::VEIO, 'part' => Presencas::PARTE, 'absent' => Presencas::FALTOU];
    private const RESULTS = [Presencas::SALVA => 'saved', Presencas::OUTRA => 'other', Presencas::RECUSADA => 'refused'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $do, array $query = []): Endpoint
            => new Endpoint($method, self::PATH . $path, Access::forumAccount(), HrArea::handler($do), query: $query);
        return [
            $endpoint('GET', '', self::rounds(...)),
            $endpoint('GET', '/day', self::day(...), RoundArea::QUERY + ['day' => ['/^\d{4}-\d\d-\d\d$/', false], 'mine' => ['/^1$/', false]]),
            $endpoint('POST', '/mark', self::mark(...)),
        ];
    }

    /** Somebody without a row in `user` leads nothing: an empty list, and the page says so. */
    private static function rounds(HrArea $area, Request $request): array
    {
        $user = $request->caller()->user;
        return ['rounds' => array_map(static fn(array $r): array => [
            'id' => $r['rodada_id'], 'name' => $r['nome'], 'event_name' => $r['campanha'], 'from' => $r['inicio'], 'to' => $r['fim'], 'until' => $r['ate'],
        ], $user === null ? [] : $area->services->presencas->rodadas($user))];
    }

    /** Without ?day=, today, or the nearest day of the event. With ?mine=1, only the activities they mark. */
    private static function day(HrArea $area, Request $request): array
    {
        $q = $area->services->presencas->quadro(RoundArea::id($request), $request->query['day'] ?? null, HrArea::user($request), isset($request->query['mine']));
        return [
            'round' => $q['rodada_id'], 'name' => $q['nome'], 'event_name' => $q['campanha'], 'from' => $q['inicio'], 'to' => $q['fim'], 'today' => $q['hoje'], 'until' => $q['ate'], 'day' => $q['dia'],
            'days' => array_map(static fn(array $d): array => [
                'day' => $d['dia'], 'is_future' => $d['futuro'], 'activities' => $d['atividades'], 'checked' => $d['conferidas'], 'places' => $d['lugares'],
                'came' => $d['veio'], 'part' => $d['parte'], 'absent' => $d['faltou'], 'unmarked' => $d['sem_marca'],
            ], $q['dias']),
            'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome'], 'may_mark' => $a['pode_marcar'], 'people' => array_map(self::person(...), $a['pessoas'])], $q['atividades']),
        ];
    }

    private static function person(array $p): array
    {
        $hour = static fn(string $moment): string => substr($moment, 11, 5);
        return [
            'id' => $p['candidatura_id'], 'name' => $p['nome'], 'hours' => array_map(static fn(array $h): array => ['from' => $hour($h['inicio']), 'to' => $hour($h['fim'])], $p['horas']),
            'has_left' => $p['saiu'], 'mark' => self::out($p['marca']), 'by' => $p['por'], 'at' => VolunteerArea::moment($p['em']),
        ];
    }

    /** {"round": 12, "day": "2099-03-18", "marks": [{"person": 34, "activity": 5, "mark": "came", "seen": null}]} */
    private static function mark(HrArea $area, Request $request): array
    {
        [$day, $marks] = [$request->body['day'] ?? null, $request->body['marks'] ?? null];
        if (!is_string($day) || !is_array($marks) || !array_is_list($marks)) {
            throw ApiError::invalidFields(['marks' => 'Falta dizer o dia e as marcas.']);
        }
        $asked = array_map(static function (mixed $m): array {
            if (!is_array($m) || !is_int($m['person'] ?? null) || !is_int($m['activity'] ?? null) || !array_key_exists('mark', $m) || !array_key_exists('seen', $m)) {
                throw ApiError::invalidFields(['marks' => 'Uma das marcas está incompleta.']);
            }
            return ['candidatura_id' => $m['person'], 'atividade_id' => $m['activity'], 'marca' => self::in($m['mark']), 'vista' => self::in($m['seen'])];
        }, $marks);
        return ['results' => array_map(static fn(array $r): array => [
            'person' => $r['candidatura_id'], 'activity' => $r['atividade_id'], 'result' => self::RESULTS[$r['resultado']],
            'mark' => self::out($r['marca']), 'by' => $r['por'], 'is_mine' => $r['minha'], 'at' => VolunteerArea::moment($r['em']), 'reason' => $r['motivo'],
        ], $area->services->presencas->marcar(RoundArea::id($request), $day, $asked, HrArea::user($request)))];
    }

    private static function in(mixed $mark): ?string
    {
        return $mark === null ? null : self::MARKS[is_string($mark) ? $mark : ''] ?? throw ApiError::invalidFields(['marks' => 'Marca desconhecida.']);
    }

    private static function out(?string $marca): ?string
    {
        return $marca === null ? null : (string) array_search($marca, self::MARKS, true);
    }
}
