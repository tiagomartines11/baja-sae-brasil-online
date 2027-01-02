<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;

/**
 * Who works where, on each day (BAJAAPP-131, part 5). Under
 * /api/app/manage/volunteers/:
 *
 *     GET  round/allocation?round=12                    every day, every place and everybody, in one answer
 *     GET  round/allocation/person?round=12&person=34   the places somebody had, and what they were told
 *     POST round/allocation/who                         who could go to one place, whoever fits first
 *     POST round/allocation/change                      rehearses a change, or makes it
 *     POST round/allocation/was-saved                   the answer was lost on the way: did it work?
 *     GET  round/allocation/left?round=12&day=2027-03-12   who has nothing to do that day
 *     GET  round/allocation/suggestions?round=12        people for the empty places
 *     POST round/allocation/accept                      puts there the ones HR ticked
 *
 * Telling people is in AllocationMessageEndpoints. "person" is the number of
 * their candidacy in this round.
 *
 * ONE ANSWER HAS EVERYTHING, because HR uses it standing, on a phone, with a bad
 * signal: changing the day or looking for somebody asks for nothing more.
 *
 * A CHANGE IS SENT TWICE. First with "rehearsal": nothing is saved, and the
 * answer says what would happen to each person. Then again with the "mark" of
 * that answer: if anything changed in between, it is refused as out_of_date.
 *
 * "reason" IS FOR HR ONLY. No endpoint of the volunteer's gives it. What HR
 * writes TO somebody is in "messages", one for each person.
 */
final class AllocationEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/allocation';
    /** People in one request: more than any event has. */
    private const MOST_PEOPLE = 1000;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission $permission = Permission::VOLUNTARIO_MANAGE): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '', self::board(...), RoundArea::QUERY, Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/person', self::person(...), RoundArea::QUERY + ['person' => ['/^\d{1,9}$/', true]]),
            $endpoint('POST', '/who', self::who(...)),
            // Telling people in the same step needs voluntario.approve too: the service asks for it.
            $endpoint('POST', '/change', self::change(...)),
            $endpoint('POST', '/was-saved', self::wasSaved(...)),
            $endpoint('GET', '/left', self::left(...), RoundArea::QUERY + ['day' => ['/^\d{4}-\d{2}-\d{2}$/', true]]),
            $endpoint('GET', '/suggestions', self::suggestions(...), RoundArea::QUERY),
            $endpoint('POST', '/accept', self::accept(...)),
        ];
    }

    // ---- Reading -----------------------------------------------------------

    private static function board(HrArea $area, Request $request): array
    {
        return AllocationView::board($area, $request, RoundArea::read($area, $request, Permission::VOLUNTARIO_READ));
    }

    private static function person(HrArea $area, Request $request): array
    {
        $id = RoundArea::personOf($area, RoundArea::read($area, $request), (int) $request->query['person'])['id'];
        $user = HrArea::user($request);
        return [
            'places' => array_map(static fn(array $p): array => [
                'day' => $p['dia'], 'kind' => AllocationView::KIND[$p['tipo']], 'activities' => $p['atividades'],
                'from_selection' => $p['origem'] === 'selecao', 'by' => $p['quem'], 'at' => VolunteerArea::moment($p['quando']), 'reason' => $p['motivo'],
                'worked' => $p['trabalhou_ate'] === null ? null : ['from' => AllocationView::hour($p['trabalhou_de']), 'to' => AllocationView::hour($p['trabalhou_ate'])],
                'left' => $p['tirada_em'] === null ? null : ['by' => $p['tirada_por'], 'at' => VolunteerArea::moment($p['tirada_em']), 'reason' => $p['tirada_motivo']],
            ], $area->services->alocacoes->mudancas($id, $user)),
            'told' => array_map(static fn(array $v): array => [
                'number' => $v['numero'], 'at' => VolunteerArea::moment($v['enviada_em']), 'by' => $v['por'], 'message' => $v['mensagem'], 'days' => array_map(AllocationView::day(...), $v['dias']),
                'answers' => array_map(AllocationView::answer(...), $v['respostas']),
            ], $area->services->enviosAlocacao->versoes($id, $user)),
        ];
    }

    private static function who(HrArea $area, Request $request): array
    {
        $line = self::lineOf($area, RoundArea::read($area, $request), $request->body['line'] ?? null);
        return ['people' => array_map(static fn(array $p): array => [
            'person' => $p['candidatura_id'], 'experience' => $p['experiencia'], 'preference' => $p['preferencia'], 'days' => $p['lugares'], 'warnings' => $p['avisos'],
        ], AllocationView::everyPage(static fn(int $page) => $area->services->alocacoes->quemPode($line, HrArea::user($request), $page)))];
    }

    // ---- Changing ----------------------------------------------------------

    private static function change(HrArea $area, Request $request): array
    {
        $rehearsal = $request->body['rehearsal'] ?? null;
        if (!is_bool($rehearsal)) {
            throw ApiError::invalidFields(['rehearsal' => 'Falta dizer se é para salvar.']);
        }
        $how = self::how($request, $rehearsal);
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $how, $rehearsal): array {
            try {
                $done = self::make($area, $round, $request->body['change'] ?? null, $how);
            } catch (Recusado $refused) {
                // Only when the page did not send back what the rehearsal asked HR to confirm.
                throw $refused->motivo === Recusado::CONFIRMAR ? new ApiError(409, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()) : $refused;
            }
            return AllocationView::change($done, $area->services->relogio->now()->format('Y-m-d H:i:s'))
                + ['board' => $rehearsal || !$done['salvou'] ? null : AllocationView::board($area, $request, $round)];
        });
    }

    /** How HR makes the change: with which reason, and whether people are told now. */
    private static function how(Request $request, bool $rehearsal): Mudanca
    {
        $body = $request->body;
        foreach (['confirmed' => 'Confirme de novo.', 'tell' => 'Escolha se a pessoa é avisada.'] as $field => $message) {
            if (!is_bool($body[$field] ?? false)) {
                throw ApiError::invalidFields([$field => $message]);
            }
        }
        $messages = $body['messages'] ?? [];
        if (!is_array($messages) || array_filter($messages, static fn(mixed $text): bool => !is_string($text)) !== []) {
            throw ApiError::invalidFields(['messages' => 'Confira a mensagem.']);
        }
        return new Mudanca(
            HrArea::user($request), HrArea::text($request, 'reason'), $body['confirmed'] ?? false, $body['tell'] ?? false,
            self::numbers($body['without_telling'] ?? [], 'without_telling'), self::worked($request), $rehearsal, $rehearsal ? null : self::mark($request), $messages
        );
    }

    /** Until when each person worked in a place that has started. @return array<int, string|false> */
    public static function worked(Request $request): array
    {
        $worked = $request->body['worked_until'] ?? [];
        return is_array($worked) && array_filter($worked, static fn(mixed $until): bool => !is_string($until) && $until !== false) === [] ? $worked : throw ApiError::invalidFields(['worked_until' => 'Escreva a hora assim: 12:30.']);
    }

    /** What the rehearsal on the screen answered. Required to save. */
    public static function mark(Request $request): string
    {
        $mark = $request->body['mark'] ?? null;
        return is_string($mark) ? $mark : throw ApiError::invalidFields(['mark' => 'Falta dizer o que estava na tela.']);
    }

    /** @param mixed $change see AllocationChange in docs/app-api.yaml @return array<string, mixed> Alocacoes' "Feito" */
    private static function make(HrArea $area, array $round, mixed $change, Mudanca $how): array
    {
        $change = is_array($change) ? $change : [];
        $person = static fn(string $field): int => RoundArea::personOf($area, $round, $change[$field] ?? null)['id'];
        $line = static fn(string $field): int => self::lineOf($area, $round, $change[$field] ?? null);
        $to = static fn(): Lugar => self::target($area, $round, $change['to'] ?? null);
        $s = $area->services->alocacoes;
        return match ($change['kind'] ?? null) {
            'place' => $s->colocar($person('person'), $to(), $how),
            'move' => $s->mover($person('person'), $line('line'), $to(), $how),
            'remove' => $s->tirar($person('person'), $line('line'), $to(), $how),
            'swap' => $s->trocar($person('person'), $line('line'), $person('other'), $line('other_line'), $how),
            'replace' => $s->substituir($person('person'), $line('line'), $person('enters'), $to(), $how),
            'left' => $s->colocarQuemSobrou((int) $round['rodada_id'], self::text($change['day'] ?? null, 'change'), array_map(
                static fn(int $id): int => RoundArea::personOf($area, $round, $id)['id'], self::numbers($change['people'] ?? null, 'change', 1)
            ), $how),
            default => throw self::notUnderstood(),
        };
    }

    /** @param mixed $to see AllocationTarget in docs/app-api.yaml */
    public static function target(HrArea $area, array $round, mixed $to): Lugar
    {
        $to = is_array($to) ? $to : [];
        $hours = $to['hours'] ?? null;
        if ($hours !== null && (!is_array($hours) || !is_string($hours['from'] ?? null) || !is_string($hours['to'] ?? null))) {
            throw ApiError::invalidFields(['hours' => 'Informe as duas horas, ou nenhuma.']);
        }
        return match ($to['kind'] ?? null) {
            'line' => Lugar::linha(self::lineOf($area, $round, $to['line'] ?? null)),
            'activity' => is_int($to['activity'] ?? null)
                ? Lugar::atividade($to['activity'], isset($to['day']) ? self::text($to['day'], 'change') : null, $hours['from'] ?? null, $hours['to'] ?? null)
                : throw ApiError::invalidFields(['activity' => 'Escolha a atividade.']),
            'default' => Lugar::padrao(self::text($to['day'] ?? null, 'change')),
            'nowhere' => Lugar::nenhum(),
            default => throw self::notUnderstood(),
        };
    }

    /**
     * The page sent a change and no answer came: the signal went away in the
     * middle. Waits for the round's lock, so a change still being saved is counted.
     *
     * Saved means: since the rehearsal, this same user put one of these people
     * somewhere, or took them off.
     */
    private static function wasSaved(HrArea $area, Request $request): array
    {
        $since = self::text($request->body['since'] ?? null, 'since');
        $people = self::numbers($request->body['people'] ?? null, 'people', 1);
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $since, $people): array {
            $user = HrArea::user($request);
            $mine = static fn(?string $who, ?string $when): bool => $who === $user->getUsername() && $when !== null && VolunteerArea::moment($when) >= $since;
            [$saved, $told] = [false, []];
            foreach ($people as $person) {
                $id = RoundArea::personOf($area, $round, $person)['id'];
                foreach ($area->services->alocacoes->mudancas($id, $user) as $p) {
                    $saved = $saved || $mine($p['quem'], $p['quando']) || $mine($p['tirada_por'], $p['tirada_em']);
                }
                $last = $area->services->enviosAlocacao->versoes($id, $user)[0] ?? null;
                if ($last !== null && $mine($last['por'], $last['enviada_em'])) {
                    $told[] = $id;
                }
            }
            return ['saved' => $saved, 'told_people' => $told, 'board' => AllocationView::board($area, $request, $round)];
        });
    }

    // ---- Several people at once --------------------------------------------

    private static function left(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $left = $area->services->alocacoes->quemSobrou((int) $round['rodada_id'], $request->query['day'], HrArea::user($request));
        $who = static fn(array $p): array => ['person' => $p['candidatura_id'], 'name' => $p['nome'], 'nickname' => $p['apelido'], 'role' => $p['papel']['nome'] ?? null, 'photo' => $p['foto'], 'reasons' => $p['motivos'] ?? []];
        return ['activity' => $left['atividade'], 'limit' => $left['maximo'], 'room' => $left['vagas'], 'fit' => array_map($who, $left['cabem']), 'do_not_fit' => array_map($who, $left['nao']), 'cannot_come' => $left['outros_dias']];
    }

    private static function suggestions(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        return ['suggestions' => array_map(static fn(array $s): array => [
            'person' => $s['candidatura_id'], 'line' => $s['demanda_id'], 'name' => $s['nome'], 'day' => $s['dia'], 'activities' => $s['atividades'], 'experience' => $s['experiencia'], 'preference' => $s['preferencia'],
        ], $area->services->alocacoes->sugerir((int) $round['rodada_id'], HrArea::user($request)))];
    }

    private static function accept(HrArea $area, Request $request): array
    {
        $chosen = $request->body['chosen'] ?? null;
        if (!is_array($chosen) || !array_is_list($chosen) || $chosen === [] || count($chosen) > self::MOST_PEOPLE) {
            throw ApiError::invalidFields(['chosen' => 'Marque quem vai para o lugar.']);
        }
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $chosen): array {
            $done = $area->services->alocacoes->aceitar((int) $round['rodada_id'], array_map(static fn(mixed $c): array => [
                'candidatura_id' => RoundArea::personOf($area, $round, $c['person'] ?? null)['id'], 'demanda_id' => self::lineOf($area, $round, $c['line'] ?? null),
            ], $chosen), HrArea::user($request));
            return [
                'placed' => $done['colocadas'],
                'refused' => array_map(static fn(array $r): array => ['person' => $r['candidatura_id'], 'line' => $r['demanda_id'], 'why' => $r['motivo']], $done['recusadas']),
            ] + AllocationView::told($area, $request, $round);
        });
    }

    // ---- Shared ------------------------------------------------------------

    /** A place of this round, asked for or not. One of another round is "does not exist". */
    private static function lineOf(HrArea $area, array $round, mixed $id): int
    {
        $exists = is_int($id) && $area->services->banco->valor('SELECT 1 FROM voluntario_demanda WHERE demanda_id = ? AND rodada_id = ?', [$id, $round['rodada_id']]) !== null;
        return $exists ? $id : throw ApiError::forbidden();
    }

    /** @return int[] */
    public static function numbers(mixed $list, string $field, int $least = 0): array
    {
        if (!is_array($list) || !array_is_list($list) || count($list) < $least || count($list) > self::MOST_PEOPLE || array_filter($list, static fn(mixed $id): bool => !is_int($id)) !== []) {
            throw ApiError::invalidFields([$field => 'Escolha as pessoas.']);
        }
        return $list;
    }

    private static function text(mixed $value, string $field): string
    {
        return is_string($value) ? $value : throw ApiError::invalidFields([$field => 'Não entendemos este pedido. Recarregue a página.']);
    }

    public static function notUnderstood(): ApiError
    {
        return ApiError::invalidFields(['change' => 'Não entendemos este pedido. Recarregue a página.']);
    }
}
