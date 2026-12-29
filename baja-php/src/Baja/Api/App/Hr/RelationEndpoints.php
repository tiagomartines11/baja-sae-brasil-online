<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\ResultadoRelacao;

/**
 * HR reads what people answered about their relations with teams, and decides
 * about each answer (Baja\Voluntario\RelacoesEquipe). Under
 * /api/app/manage/volunteers/, all with ?prog= and voluntario.approve:
 *
 *     GET  relations/activities             what a restriction may name
 *     POST relations/clear                  "Sem impedimento", for several at once
 *     POST registration/evaluate-relation   any of the three results, for one
 *
 * The answers themselves come with the registrations: the filter "relation" of
 * the list, and the person's record.
 *
 * NOTHING IS GUESSED from the text, not even from a "Não". And a decision is
 * about the text HR READ: each one comes with the number of the answer that
 * was on the screen, and a newer answer is not decided about.
 */
final class RelationEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $decide = static fn(string $method, string $path, \Closure $handler): Endpoint
            => new Endpoint($method, RegistrationEndpoints::PATH . $path, Access::permission(Permission::VOLUNTARIO_APPROVE), HrArea::handler($handler), Place::programa());
        return [
            $decide('GET', '/relations/activities', self::activities(...)),
            $decide('POST', '/relations/clear', self::clear(...)),
            $decide('POST', '/registration/evaluate-relation', self::evaluate(...)),
        ];
    }

    private static function activities(HrArea $area, Request $request): array
    {
        return ['activities' => array_map(
            static fn(array $a): array => ['id' => (int) $a['atividade_catalogo_id'], 'name' => $a['nome'], 'level' => $a['nivel']],
            $area->services->relacoes->atividades(HrArea::program($request), HrArea::user($request))
        )];
    }

    /** As many as one page of the list. */
    private const AT_ONCE = 50;

    /**
     * Whoever was skipped comes back with the reason: they answered something
     * else meanwhile, or a colleague gave another result.
     */
    private static function clear(HrArea $area, Request $request): array
    {
        $items = $request->body['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::AT_ONCE) {
            throw ApiError::invalidFields(['items' => 'Escolha de 1 a ' . self::AT_ONCE . ' respostas.']);
        }
        // All of them first: one of another program refuses the whole request.
        $registrations = array_map(static fn(mixed $item): array => $area->registration(
            new Request($request->caller, $request->place, $request->query, is_array($item) ? $item : []),
            Permission::VOLUNTARIO_APPROVE
        ), $items);
        // By line: the answer has to be that person's, since only what was on their line was read.
        $read = [];
        foreach ($registrations as $index => $registration) {
            $relation = self::current($area, $registration['person'], $request);
            if ($relation !== null && $relation['relacao_id'] === ($items[$index]['relation'] ?? null)) {
                $read[$index] = $relation['relacao_id'];
            }
        }
        $marked = $area->services->relacoes->semImpedimento(HrArea::program($request), array_values($read), HrArea::user($request))['marcadas'];
        $results = [];
        foreach ($registrations as $index => $registration) {
            $isMarked = isset($read[$index]) && in_array($read[$index], $marked, true);
            $results[] = ['id' => $registration['id'], 'marked' => $isMarked, 'problem' => $isMarked ? null : self::whySkipped($area, $registration['person'], $items[$index]['relation'] ?? null, $request)];
        }
        return ['results' => $results];
    }

    private static function whySkipped(HrArea $area, int $person, mixed $read, Request $request): string
    {
        $now = self::current($area, $person, $request);
        return $now !== null && $now['relacao_id'] === $read && $now['avaliacao'] !== null
            ? "já foi avaliada: {$now['avaliacao']['rotulo']}"
            : 'mudou a resposta';
    }

    private static function evaluate(HrArea $area, Request $request): array
    {
        $registration = $area->registration($request, Permission::VOLUNTARIO_APPROVE);
        $result = ResultadoRelacao::tryFrom(HrArea::text($request, 'result')) ?? throw ApiError::invalidFields(['result' => 'Escolha um dos resultados.']);
        if (!array_key_exists('seen', $request->body)) {
            throw ApiError::invalidFields(['seen' => 'Falta dizer o que estava na tela.']);
        }
        $seen = $request->body['seen'];
        // Lifting a restriction needs a reason. Of an answer nobody had decided about, "no impediment" does not.
        $reason = $result === ResultadoRelacao::SEM_IMPEDIMENTO && ($seen === null || $seen === $result->value)
            ? HrArea::text($request, 'reason')
            : HrArea::requiredText($request, 'reason', 1000, 'Escreva o motivo.');
        [$teams, $activities] = [self::listOf($request, 'teams', is_string(...)), self::listOf($request, 'activities', is_int(...))];
        if ($result === ResultadoRelacao::RESTRITO && $teams === [] && $activities === []) {
            throw ApiError::invalidFields(['teams' => 'Diga de quais equipes ou atividades a pessoa fica fora.']);
        }
        return $area->services->banco->transacao(static function () use ($area, $request, $registration, $result, $seen, $reason, $teams, $activities): array {
            $area->services->pessoas->travar($registration['person']);
            $now = self::current($area, $registration['person'], $request);
            if ($now === null || $now['relacao_id'] !== ($request->body['relation'] ?? null)) {
                throw new ApiError(409, ApiError::OUT_OF_DATE, 'A pessoa mudou a resposta enquanto a página estava aberta. Nada foi feito. Leia a nova.');
            }
            if (($now['avaliacao']['resultado'] ?? null) !== $seen) {
                $label = $now['avaliacao']['rotulo'] ?? 'Por avaliar';
                throw new ApiError(409, ApiError::OUT_OF_DATE, "Alguém avaliou esta resposta enquanto a página estava aberta: “{$label}”. Nada foi feito agora.");
            }
            [$relations, $user] = [$area->services->relacoes, HrArea::user($request)];
            match ($result) {
                ResultadoRelacao::SEM_IMPEDIMENTO => $relations->semImpedimento(HrArea::program($request), [$now['relacao_id']], $user, $reason),
                ResultadoRelacao::RESTRITO => $relations->restringir($now['relacao_id'], $reason, $user, $teams, $activities),
                ResultadoRelacao::NAO_ELEGIVEL => $relations->naoElegivel($now['relacao_id'], $reason, $user),
            };
            return ['result' => $result->value];
        });
    }

    /** The answer that counts now, as RelacoesEquipe::ler() gives it. @return array<string, mixed>|null */
    private static function current(HrArea $area, int $person, Request $request): ?array
    {
        return $area->services->relacoes->ler($person, HrArea::program($request));
    }

    /** @return list<mixed> up to 50 values, each of the right kind */
    private static function listOf(Request $request, string $field, \Closure $isRight): array
    {
        $values = $request->body[$field] ?? [];
        return is_array($values) && array_is_list($values) && count($values) <= 50 && count(array_filter($values, $isRight)) === count($values)
            ? $values
            : throw ApiError::invalidFields([$field => 'Escolha até 50.']);
    }
}
