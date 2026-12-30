<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Validacao\Telefone;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Candidatos;
use Baja\Voluntario\Candidaturas;
use Baja\Voluntario\EstadoCandidatura;

/**
 * The people of a round, one at a time: calling from the waitlist once the
 * result is out, refusing, and writing down what somebody told HR. Under
 * /api/app/manage/volunteers/:
 *
 *     GET  round/waitlist?round=12        the open places, and how many more people the round takes
 *     POST round/waitlist/people          who on the waitlist fits one of them
 *     POST round/waitlist/call            gives it to somebody, who gets the e-mail at once. Only who decides
 *     POST round/people                   everybody of the round, in whatever state
 *     POST round/people/decide            refuse, left, confirmed by phone. Only who decides
 *     GET  round/people/changes?round=12&person=34   everything that happened to somebody
 *
 * "person" is the number of their candidacy in this round.
 *
 * WHAT WAS ON THE SCREEN. A decision says in which state the person was. A call
 * of somebody with something against it ("needs_confirmation") sends the
 * warnings HR read: with another warning by then, nobody is called.
 */
final class WaitlistEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round';

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, Permission $permission = Permission::VOLUNTARIO_MANAGE, array $query = []): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/waitlist', self::waitlist(...), Permission::VOLUNTARIO_READ, RoundArea::QUERY),
            // POSTs, although these two save nothing: a name must not be in an address.
            $endpoint('POST', '/waitlist/people', self::whoFits(...), Permission::VOLUNTARIO_READ),
            $endpoint('POST', '/waitlist/call', self::call(...), Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/people', self::people(...), Permission::VOLUNTARIO_READ),
            $endpoint('POST', '/people/decide', self::decide(...), Permission::VOLUNTARIO_APPROVE),
            $endpoint('GET', '/people/changes', self::changes(...), Permission::VOLUNTARIO_READ, RoundArea::QUERY + ['person' => ['/^\d{1,9}$/', true]]),
        ];
    }

    // ---- The waitlist ------------------------------------------------------

    private static function waitlist(HrArea $area, Request $request): array
    {
        [$user, $round] = [HrArea::user($request), RoundArea::read($area, $request, Permission::VOLUNTARIO_READ)];
        $id = (int) $round['rodada_id'];
        $withPlace = array_column(EstadoCandidatura::COM_LUGAR, 'value');
        return RoundArea::head($round) + [
            'may_decide' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'limit' => $round['limite_pessoas'] === null ? null : (int) $round['limite_pessoas'],
            'with_place' => (int) $area->services->banco->valor('SELECT COUNT(*) FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($withPlace) . ')', [$id, ...$withPlace]),
            // Before the result is out nobody is called: HR changes the selection.
            'open' => $round['resultado_publicado_em'] === null ? [] : array_map(
                static fn(array $l): array => self::place($l) + ['people' => $l['quantidade'], 'missing' => $l['faltam'], 'fit' => $l['cabem']],
                $area->services->candidatos->vagas($id, $user)
            ),
        ];
    }

    private static function whoFits(HrArea $area, Request $request): array
    {
        $line = self::lineOf($area, RoundArea::read($area, $request, Permission::VOLUNTARIO_READ), $request->body['line'] ?? null);
        $isHr = Shown::to($request)->toHr;
        HrArea::filters($request, []);
        $page = $area->services->candidatos->quemCabe($line, HrArea::user($request), self::page($request));
        $registrations = $area->registrationsOf(array_column($page->itens, 'pessoa_id'), $request);
        $photos = $area->photosOf(array_column($page->itens, 'pessoa_id'));
        return [
            'items' => array_map(static fn(array $p): array => self::person($p, $registrations, $photos) + [
                'position' => $p['ordem'], 'experience' => $p['experiencia'], 'preference' => $p['preferencia'],
                // For who calls: they may be about the CPF.
                'warnings' => $isHr ? $p['avisos'] : [], 'needs_confirmation' => $isHr && $p['confirmar'],
                'other_places' => array_map(static fn(array $l): array => ['line' => $l['demanda_id'], 'day' => $l['dia'], 'activities' => $l['atividades'], 'is_default' => $l['padrao'] ?? false], $p['outros_lugares']),
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    private static function call(HrArea $area, Request $request): array
    {
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.');
        [$lines, $warnings] = [$request->body['lines'] ?? null, $request->body['warnings'] ?? null];
        if (!is_array($lines) || !array_is_list($lines) || $lines === [] || count($lines) > 50) {
            throw ApiError::invalidFields(['lines' => 'Escolha o lugar.']);
        }
        if ($warnings !== null && !is_array($warnings)) {
            throw ApiError::invalidFields(['warnings' => 'Falta dizer o que estava na tela.']);
        }
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $lines, $warnings, $reason): void {
            [$user, $person] = [HrArea::user($request), RoundArea::personOf($area, $round, $request->body['person'] ?? null)['id']];
            $lines = array_map(static fn(mixed $line): int => self::lineOf($area, $round, $line), $lines);
            if ($warnings !== null && $warnings !== self::warningsNow($area, $request, $lines[0], $person)) {
                throw self::warningsChanged();
            }
            try {
                $area->services->candidatos->chamar($person, $lines, $reason, $user, mesmoAssim: $warnings !== null);
            } catch (Recusado $refused) {
                // The page showed nothing against this person, and there is something now.
                throw $refused->motivo === Recusado::CONFIRMAR ? self::warningsChanged() : $refused;
            }
        }, Permission::VOLUNTARIO_APPROVE);
        return self::waitlist($area, $request);
    }

    /** What the list says now against calling this person for this place. Null: they are not in it any more. @return string[]|null */
    private static function warningsNow(HrArea $area, Request $request, int $line, int $person): ?array
    {
        for ($page = 1; ; $page++) {
            $list = $area->services->candidatos->quemCabe($line, HrArea::user($request), $page);
            foreach ($list->itens as $item) {
                if ($item['candidatura_id'] === $person) {
                    return $item['avisos'];
                }
            }
            if ($page >= $list->paginas()) {
                return null;
            }
        }
    }

    private static function warningsChanged(): ApiError
    {
        return new ApiError(409, ApiError::OUT_OF_DATE, 'O que sabemos desta pessoa mudou depois que você abriu a lista. Ninguém foi chamado. Atualize a lista e leia os avisos dela.');
    }

    // ---- Everybody ---------------------------------------------------------

    private static function people(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $isHr = Shown::to($request)->toHr;
        $filters = HrArea::filters($request, ['state' => 'estado', 'text' => 'texto', 'included' => 'incluida']);
        if (array_key_exists('incluida', $filters)) {
            $filters['incluida'] = match ($filters['incluida']) {
                '' => '', 'all' => 'sim', 'must_complete' => 'falta_completar', default => throw ApiError::invalidFields(['filters' => 'Filtro desconhecido.']),
            };
        }
        $page = $area->services->candidatos->daRodada((int) $round['rodada_id'], $filters, HrArea::user($request), self::page($request));
        $registrations = $area->registrationsOf(array_column($page->itens, 'pessoa_id'), $request);
        $photos = $area->photosOf(array_column($page->itens, 'pessoa_id'));
        return [
            'items' => array_map(static fn(array $p): array => self::person($p, $registrations, $photos) + [
                'position' => $p['ordem'], 'state' => $p['estado'], 'is_unpublished' => $p['falta_publicar'], 'included' => AllocationView::included($p['incluida'], $isHr), 'places' => array_map(static fn(array $l): array => self::place($l) + ['is_default' => $l['padrao']], $p['lugares']), 'may_become' => $isHr ? self::mayBecome($p['estado']) : [],
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    private static function decide(HrArea $area, Request $request): array
    {
        $to = is_string($request->body['to'] ?? null) ? EstadoCandidatura::tryFrom($request->body['to']) : null;
        if ($to === null) {
            throw ApiError::invalidFields(['to' => 'Escolha uma decisão.']);
        }
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.');
        return RoundArea::change($area, $request, static function (array $round) use ($area, $request, $to, $reason): array {
            $person = RoundArea::personOf($area, $round, $request->body['person'] ?? null);
            if (($request->body['seen'] ?? null) !== $person['state']) {
                throw new ApiError(409, ApiError::OUT_OF_DATE, 'A situação desta pessoa mudou depois que você abriu a lista. Nada foi feito. Atualize a lista para ver.');
            }
            $area->services->candidatos->decidir($person['id'], $to, $reason, HrArea::user($request));
            return ['id' => $person['id'], 'state' => $to->value, 'may_become' => self::mayBecome($to->value)];
        }, Permission::VOLUNTARIO_APPROVE);
    }

    private static function changes(HrArea $area, Request $request): array
    {
        $person = RoundArea::personOf($area, RoundArea::read($area, $request, Permission::VOLUNTARIO_READ), (int) $request->query['person']);
        $isHr = Shown::to($request)->toHr;
        return ['changes' => array_map(static fn(array $c): array => [
            'from' => $c['de'], 'to' => $c['para'], 'origin' => $c['origem'], 'reason' => $isHr ? $c['motivo'] : null, 'by' => $c['quem'], 'at' => VolunteerArea::moment($c['quando']),
        ], $area->services->candidatos->mudancas($person['id'], HrArea::user($request)))];
    }

    /** What HR can still decide about somebody in this state, for the page to offer nothing else. @return string[] */
    private static function mayBecome(string $state): array
    {
        $now = EstadoCandidatura::from($state);
        return array_values(array_map(static fn(EstadoCandidatura $to): string => $to->value, array_filter(
            Candidatos::DECISOES,
            // The service takes somebody to the waitlist also when it is more than one step away.
            static fn(EstadoCandidatura $to): bool => $to === EstadoCandidatura::LISTA_DE_ESPERA ? !in_array(Candidaturas::caminho($now, $to), [null, []], true) : in_array($to, $now->seguintes(), true)
        )));
    }

    // ---- Shared ------------------------------------------------------------

    /** @param array<string, mixed> $p a person of either list @param array<int, int> $registrations */
    private static function person(array $p, array $registrations, array $photos): array
    {
        return [
            'id' => $p['candidatura_id'], 'registration' => $registrations[$p['pessoa_id']] ?? null, 'name' => $p['nome'], 'nickname' => $p['apelido'], 'photo' => $photos[$p['pessoa_id']] ?? null, 'role' => $p['papel']['nome'] ?? null,
            'phone' => $p['telefone'] === null ? null : Telefone::mostrar($p['telefone']),
        ];
    }

    /** @param array<string, mixed> $l a line of the demand */
    private static function place(array $l): array
    {
        $hour = static fn(?string $moment): ?string => $moment === null ? null : substr($moment, 11, 5);
        return ['line' => $l['demanda_id'], 'day' => $l['dia'], 'from' => $hour($l['inicio']), 'to' => $hour($l['fim']), 'activities' => $l['atividades']];
    }

    private static function page(Request $request): int
    {
        $page = $request->body['page'] ?? 1;
        return is_int($page) ? $page : throw ApiError::invalidFields(['page' => 'Página desconhecida.']);
    }

    private static function lineOf(HrArea $area, array $round, mixed $id): int
    {
        $exists = is_int($id) && $area->services->banco->valor('SELECT 1 FROM voluntario_demanda WHERE demanda_id = ? AND rodada_id = ?', [$id, $round['rodada_id']]) !== null;
        return $exists ? $id : throw ApiError::forbidden();
    }
}
