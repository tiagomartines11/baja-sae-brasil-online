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
use Baja\Validacao\Telefone;

/**
 * What those with a place still have to do, or to be given, once the result is
 * out. Under /api/app/manage/volunteers/:
 *
 *     GET  round/items?round=12                    how each item is going
 *     GET  round/items/totals?round=12&item=3      how many gave each answer, with no names
 *     POST round/items/people                      who is missing what
 *     GET  round/items/person?round=12&person=34   everything of one person
 *     POST round/items/mark                        "got the shirt", or ticked by mistake
 *     POST round/items/document                    sent to be signed, signed and back, refused
 *     POST round/items/deadline                    another deadline for one person
 *
 * "person" is the number of their candidacy in this round. What somebody
 * answered is not here: HR sees only whether they did, and totals without names.
 *
 * WHAT WAS ON THE SCREEN. Each item goes out with a "mark", and a change sends
 * it back in "seen". If a colleague changed the item meanwhile, nothing is done.
 */
final class ItemEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/items';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission $permission = Permission::VOLUNTARIO_MANAGE): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '', self::round(...), RoundArea::QUERY, Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/totals', self::totals(...), RoundArea::QUERY + ['item' => ['/^\d{1,9}$/', true]], Permission::VOLUNTARIO_READ),
            // A POST, although it saves nothing: like every list of people.
            $endpoint('POST', '/people', self::people(...), permission: Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/person', self::person(...), RoundArea::QUERY + ['person' => ['/^\d{1,9}$/', true]], Permission::VOLUNTARIO_READ),
            $endpoint('POST', '/mark', self::mark(...)),
            $endpoint('POST', '/document', self::document(...)),
            $endpoint('POST', '/deadline', self::deadline(...)),
        ];
    }

    // ---- Reading -----------------------------------------------------------

    private static function round(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $now = $area->services->itensRh->daRodada((int) $round['rodada_id'], HrArea::user($request));
        return RoundArea::head($round) + [
            'people' => $now['pessoas'],
            'items' => array_map(static fn(array $i): array => [
                'id' => $i['item_id'], 'name' => $i['nome'], 'kind' => $i['tipo'], 'deadline' => VolunteerArea::moment($i['prazo']),
                'done' => $i['feitos'], 'missing' => $i['faltam'], 'late' => $i['atrasados'],
            ], $now['itens']),
        ];
    }

    /** For ordering food and shirts. The service leaves out the names, and puts together the sensitive answers of too few people. */
    private static function totals(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        // Looked up in this round, so that nobody reads another program's by its number.
        $item = array_column($area->services->itensRh->daRodada((int) $round['rodada_id'], HrArea::user($request))['itens'], null, 'item_id')[(int) $request->query['item']] ?? null;
        if (($item['tipo'] ?? null) !== 'perguntas') {
            throw ApiError::notFound('Este item não tem respostas para somar.');
        }
        $totals = $area->services->itens->totais($item['item_id']);
        $kinds = ['(em branco)' => 'blank', '(texto)' => 'text', 'outros' => 'few'];
        return [
            'name' => $item['nome'], 'answered' => $totals['responderam'], 'unconfirmed' => $totals['nao_confirmadas'], 'silent' => $totals['sem_resposta'], 'is_for_kitchen' => $area->services->itens->ehDaCozinha($item['item_id']),
            'questions' => array_map(static fn(string $code, array $q): array => [
                'code' => $code, 'text' => $q['enunciado'], 'unconfirmed' => $q['nao_confirmadas'],
                'answers' => array_map(static fn(string $label, int $people): array => ['kind' => $kinds[$label] ?? 'option', 'label' => $label, 'people' => $people], array_map(strval(...), array_keys($q['respostas'])), $q['respostas']),
            ], array_map(strval(...), array_keys($totals['perguntas'])), $totals['perguntas']),
        ];
    }

    private static function people(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $isHr = Shown::to($request)->toHr;
        $number = $request->body['page'] ?? 1;
        $page = $area->services->itensRh->pendentes(
            (int) $round['rodada_id'], HrArea::filters($request, ['item' => 'item', 'late' => 'atrasado']), HrArea::user($request),
            is_int($number) ? $number : throw ApiError::invalidFields(['page' => 'Página desconhecida.'])
        );
        $registrations = $area->registrationsOf(array_column($page->itens, 'pessoa_id'), $request);
        return [
            'items' => array_map(static fn(array $p): array => [
                'id' => $p['candidatura_id'], 'registration' => $registrations[$p['pessoa_id']] ?? null, 'name' => $p['nome'], 'nickname' => $p['apelido'],
                'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']), 'items' => array_map(static fn(array $i): array => self::item($i, $isHr), $p['itens']),
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    private static function person(HrArea $area, Request $request): array
    {
        return self::of($area, $request, RoundArea::personOf($area, RoundArea::read($area, $request, Permission::VOLUNTARIO_READ), (int) $request->query['person'])['id']);
    }

    // ---- Writing down ------------------------------------------------------

    private static function mark(HrArea $area, Request $request): array
    {
        $done = $request->body['done'] ?? null;
        if (!is_bool($done)) {
            throw ApiError::invalidFields(['done' => 'Diga se já foi feito.']);
        }
        return self::change($area, $request, static fn(int $item, int $person) => $area->services->itensRh->marcar($item, $person, $done, HrArea::user($request)));
    }

    private static function document(HrArea $area, Request $request): array
    {
        $state = $request->body['state'] ?? null;
        $text = static function (string $field) use ($request): ?string {
            $value = $request->body[$field] ?? null;
            return $value === null || is_string($value) ? $value : throw ApiError::invalidFields([$field => 'Confira este campo.']);
        };
        [$receivedOn, $address] = [$text('received_on'), $text('address')];
        if (!in_array($state, ['pendente', 'enviado', 'assinado', 'recusado'], true)) {
            throw ApiError::invalidFields(['state' => 'Diga onde está o documento.']);
        }
        if (($state === 'assinado') !== ($receivedOn !== null)) {
            throw ApiError::invalidFields(['received_on' => 'Diga em que dia o documento assinado voltou.']);
        }
        if ($address !== null && !\Baja\Voluntario\Itens::enderecoWeb($address)) {
            throw ApiError::invalidFields(['address' => 'O endereço precisa começar com https://.']);
        }
        return self::change($area, $request, static fn(int $item, int $person) => $area->services->itensRh->documento($item, $person, $state, $receivedOn, HrArea::user($request), $address));
    }

    /** {"deadline": "2027-02-20"} is until the end of that day; null is everybody's again. */
    private static function deadline(HrArea $area, Request $request): array
    {
        $day = $request->body['deadline'] ?? null;
        if (!array_key_exists('deadline', $request->body) || ($day !== null && (!is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1))) {
            throw ApiError::invalidFields(['deadline' => 'Escolha um dia.']);
        }
        return self::change($area, $request, static fn(int $item, int $person) => $area->services->itensRh->mudarPrazo($item, $person, $day === null ? null : "$day 23:59:59", HrArea::user($request)));
    }

    // ---- Shared ------------------------------------------------------------

    /** @param \Closure(int, int): void $work gets the item and the person */
    private static function change(HrArea $area, Request $request, \Closure $work): array
    {
        $seen = $request->body['seen'] ?? null;
        if (!is_string($seen)) {
            throw ApiError::invalidFields(['seen' => 'Falta dizer o que estava na tela.']);
        }
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $seen, $work): array {
            $person = RoundArea::personOf($area, $round, $request->body['person'] ?? null)['id'];
            $item = array_column(self::of($area, $request, $person)['items'], null, 'id')[$request->body['item'] ?? null] ?? null;
            // Also when they gave up the place meanwhile: then nothing is asked of them any more.
            if (($item['mark'] ?? null) !== $seen) {
                throw new ApiError(409, ApiError::OUT_OF_DATE, 'Isto mudou depois que você abriu a lista. Nada foi salvo. Atualize a lista para ver.');
            }
            $work($item['id'], $person);
            return self::of($area, $request, $person);
        });
    }

    /** Everything of one person, done or not. Nothing: they have no place. */
    private static function of(HrArea $area, Request $request, int $person): array
    {
        $isHr = Shown::to($request)->toHr;
        return ['items' => array_map(static fn(array $i): array => self::item($i, $isHr), $area->services->itensRh->dePessoa($person, HrArea::user($request)))];
    }

    /** @param array<string, mixed> $i see Itens::da() @param bool $isHr the address of a document may open it for anybody, so it is only for them */
    private static function item(array $i, bool $isHr): array
    {
        return [
            'id' => $i['item_id'], 'name' => $i['nome'], 'kind' => $i['tipo'], 'deadline' => VolunteerArea::moment($i['prazo']), 'is_done' => $i['feito'], 'is_late' => $i['atrasado'], 'cannot' => $i['estado'] === 'nao_pode',
            'document' => $i['tipo'] !== 'documento' ? null : ['state' => $i['feito'] ? 'assinado' : $i['estado'], 'address' => $isHr ? $i['endereco'] : null, 'received_on' => $i['recebido_em']],
            'mark' => $isHr ? substr(hash('sha256', (string) json_encode([$i['estado'], $i['prazo'], $i['endereco'], $i['recebido_em']])), 0, 16) : '',
        ];
    }
}
