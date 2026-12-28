<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Request;

/**
 * What somebody with a place still has to answer for one part of an event:
 * the diet, the shirt, the hotel. ?event=, ?part= and ?item= are the codes HR
 * gave them.
 *
 *     GET  signup/item   the questions, with what we already know
 *     POST signup/item   "Enviar", the first time or to change it
 *
 * THE DIET COMES BACK HERE, and nowhere else: these are the person's own
 * answers, on their own page. The consent never does. They give it each time.
 *
 * Without a place, before the result is out, or with an item that does not
 * exist, the answer is the same: trying it tells nobody the result.
 */
final class ItemEndpoints
{
    private const PATH = '/api/app/volunteer/signup/item';
    private const CODE = ['/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/', true];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, \Closure $do): Endpoint
            => new Endpoint($method, self::PATH, Access::forumAccount(), VolunteerArea::handler($do), query: ['event' => self::CODE, 'part' => self::CODE, 'item' => self::CODE]);
        return [$endpoint('GET', self::open(...)), $endpoint('POST', self::answer(...))];
    }

    /**
     * The items of one part, for the person's page. The confirmation has its
     * own buttons, and what only staff tick is not for the person to do.
     *
     * @param list<array<string, mixed>> $items see Itens::da()
     * @return list<array<string, mixed>>
     */
    public static function toDo(VolunteerArea $area, array $items): array
    {
        $theirs = array_filter($items, static fn(array $i): bool => in_array($i['tipo'], ['perguntas', 'documento'], true));
        return array_map(static fn(array $i): array => [
            'code' => $i['codigo'], 'name' => $i['nome'], 'help' => $i['ajuda'], 'kind' => $i['tipo'] === 'perguntas' ? 'questions' : 'document',
            'deadline' => VolunteerArea::moment($i['prazo']), 'is_done' => $i['feito'], 'is_late' => $i['atrasado'],
            'document' => $i['tipo'] === 'perguntas' ? null : [
                'state' => $i['feito'] ? 'assinado' : $i['estado'], 'address' => $i['endereco'], 'received_on' => $i['recebido_em'],
                'text' => $i['texto_id'] === null ? null : FormView::text($area->services->textos->ler($i['texto_id'])),
            ],
        ], array_values($theirs));
    }

    private static function open(VolunteerArea $area, Request $request): array
    {
        [$campaign, $personId, $part, $item] = self::theirs($area, $request);
        $known = $area->services->itens->preenchimento($item['item_id'], $part['candidatura_id']);
        return [
            'event' => ['code' => $campaign['codigo'], 'name' => $campaign['nome']],
            'part' => ['code' => $part['codigo'], 'name' => $part['nome']],
            'item' => ['code' => $item['codigo'], 'name' => $item['nome'], 'help' => $item['ajuda'], 'deadline' => VolunteerArea::moment($item['prazo']), 'is_done' => $item['feito'], 'is_late' => $item['atrasado']],
            'form' => FormView::form($area->services->itens->formulario($item['item_id'], $part['candidatura_id'])),
            'answers' => (object) ($known['valores'] + $known['sigilosas']),
            // Not said here yet: the page tells where they come from, and asks to check.
            'filled_from' => ['guardadas' => 'last_time', 'inscricao' => 'signup'][$known['sigilosas_de'] ?? ''] ?? null,
            'may_keep' => $known['pode_guardar'],
            'has_kept' => $area->services->guardadas->tem($personId),
        ];
    }

    private static function answer(VolunteerArea $area, Request $request): array
    {
        [$campaign, $personId, $part, $item] = self::theirs($area, $request);
        $keep = $request->body['keep'] ?? null;
        if (!is_bool($keep)) {
            throw ApiError::invalidFields(['keep' => 'Diga se quer guardar para o próximo evento.']);
        }
        $area->services->itens->responder($item['item_id'], $part['candidatura_id'], Drafts::number($request, 'version_id'), Drafts::answers($request), $keep);
        return ['signup' => SignupEndpoints::status($area, (int) $campaign['campanha_id'], $personId)];
    }

    /** @return array{0: array<string, mixed>, 1: int, 2: array<string, mixed>, 3: array<string, mixed>} the event, the person, their part of it and the item */
    private static function theirs(VolunteerArea $area, Request $request): array
    {
        $campaign = $area->campaign($request->query['event']);
        $personId = $area->person($request);
        // Looked up among the person's own, so nobody can name another's.
        $part = array_column($area->services->inscricoes->ler((int) $campaign['campanha_id'], $personId)['candidaturas'] ?? [], null, 'codigo')[$request->query['part']] ?? null;
        $items = $part === null ? [] : $area->services->itens->da($part['candidatura_id']);
        $item = array_values(array_filter($items, static fn(array $i): bool => $i['codigo'] === $request->query['item'] && $i['tipo'] === 'perguntas'))[0] ?? null;
        return $item === null ? throw ApiError::notFound('Não há nada para responder aqui.') : [$campaign, $personId, $part, $item];
    }
}
