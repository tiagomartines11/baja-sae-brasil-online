<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * The kitchen (BAJAAPP-152): what the caterer cooks, and the page where the
 * free texts get a name. Under /api/app/manage/volunteers/kitchen:
 *
 *     GET  ""        the parts of an event whose list I may read
 *     GET  /list     the caterer's list: how many people cannot eat what, on each day
 *     POST /people   who, by name, with what each one wrote. The reason is written down
 *     POST /name     what the kitchen calls one of the texts. The text itself never changes
 *
 * WHO MAY. The caterer has a role with this one permission, usually on one
 * event, and none of HR's: so these do not ask for ?prog=, and /programs is
 * not theirs. Two permissions open the list, on a program or on an event,
 * which an address cannot say. So the address asks only for a login, and the
 * service (Cozinha) decides about each round. HR without the permission is
 * refused like anybody else. KitchenTest goes through all of them.
 *
 * HEALTH DATA. Every reading is written down by the service. A name of a
 * restriction is never in an address, a log or an error.
 */
final class KitchenEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/kitchen';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $do, array $query = []): Endpoint
            => new Endpoint($method, self::PATH . $path, Access::forumAccount(), HrArea::handler($do), query: $query);
        return [
            $endpoint('GET', '', self::rounds(...)),
            $endpoint('GET', '/list', self::list(...), RoundArea::QUERY),
            // A POST, although it saves nothing: the reason must not be in an address.
            $endpoint('POST', '/people', self::people(...)),
            $endpoint('POST', '/name', self::name(...)),
        ];
    }

    /** Somebody without a row in `user` has no permission, and gets an empty list: the page says that there is none for them. */
    private static function rounds(HrArea $area, Request $request): array
    {
        $user = $request->caller()->user;
        return ['rounds' => array_map(static fn(array $r): array => [
            'id' => $r['rodada_id'], 'name' => $r['nome'], 'event_name' => $r['campanha_nome'], 'from' => $r['inicio'], 'to' => $r['fim'], 'may_name' => $r['pode_nomear'],
        ], $user === null ? [] : $area->services->cozinha->rodadas($user))];
    }

    private static function list(HrArea $area, Request $request): array
    {
        $totals = $area->services->cozinha->totais(self::round($request), HrArea::user($request));
        return [
            'days' => $totals['dias'], 'everybody' => self::count($totals['total']),
            'restrictions' => array_map(static fn(array $l): array => ['name' => $l['nome'], 'count' => self::count($l['conta'])], $totals['linhas']),
            // People the caterer would not know about.
            'unnamed' => self::count($totals['sem_nome']), 'untold' => self::count($totals['sem_texto']), 'silent' => self::count($totals['sem_resposta']),
            'unconfirmed' => $totals['nao_confirmadas'],
        ];
    }

    /** Which round. Whether it exists and is theirs is one answer, the service's. */
    private static function round(Request $request): int
    {
        $id = $request->query['round'] ?? $request->body['round'] ?? null;
        return is_int($id) || is_string($id) ? (int) $id : throw ApiError::invalidFields(['round' => 'Falta dizer qual é a parte do evento.']);
    }

    /** @param array{pessoas: int, dias: array<string, int>, sem_dia: int} $count */
    private static function count(array $count): array
    {
        // "days" in the order of the list's own days: a JSON object could lose it.
        return ['people' => $count['pessoas'], 'days' => array_values($count['dias']), 'no_day' => $count['sem_dia']];
    }

    /** {"round": 12, "purpose": "Lista do bufê", "only_unnamed": true} */
    private static function people(HrArea $area, Request $request): array
    {
        $only = $request->body['only_unnamed'] ?? null;
        if (!is_bool($only)) {
            throw ApiError::invalidFields(['only_unnamed' => 'Escolha sim ou não.']);
        }
        $purpose = HrArea::requiredText($request, 'purpose', 120, 'Escreva para que você precisa ver isto.');
        $list = $area->services->cozinha->lista(self::round($request), HrArea::user($request), $purpose, $only);
        return [
            'names' => $list['nomes'],
            'people' => array_map(static fn(array $p): array => [
                'id' => $p['candidatura_id'], 'name' => $p['nome'], 'days' => $p['dias'], 'is_confirmed' => $p['confirmada'], 'ticked' => $p['opcoes'], 'is_untold' => $p['sem_texto'],
                'texts' => array_map(static fn(array $t): array => ['form' => $t['envio_id'], 'question' => $t['pergunta_id'], 'text' => $t['texto'], 'names' => $t['nomes'], 'suggestion' => $t['sugestao']], $p['textos']),
            ], $list['pessoas']),
        ];
    }

    /** {"round": 12, "form": 34, "question": 5, "names": ["Amendoim"]}. No names: the text waits for one again. */
    private static function name(HrArea $area, Request $request): array
    {
        [$form, $question, $names] = [$request->body['form'] ?? null, $request->body['question'] ?? null, $request->body['names'] ?? null];
        if (!is_int($form) || !is_int($question)) {
            throw ApiError::invalidFields(['form' => 'Falta dizer qual é a resposta.']);
        }
        if (!is_array($names) || !array_is_list($names) || array_filter($names, static fn(mixed $n): bool => !is_string($n)) !== []) {
            throw ApiError::invalidFields(['names' => 'Escreva os nomes.']);
        }
        try {
            return ['names' => $area->services->cozinha->nomear(self::round($request), $form, $question, $names, HrArea::user($request))];
        } catch (RespostasInvalidas $invalid) {
            throw ApiError::invalidFields(['names' => implode(' ', array_unique($invalid->erros))]);
        }
    }
}
