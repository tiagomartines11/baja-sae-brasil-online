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

/**
 * "The head judge asked for this person". HR writes down who asked, for whom
 * and why. Under /api/app/manage/volunteers/:
 *
 *     GET  round/requests?round=12
 *     POST round/requests/find      who signed up for the round, by a part of the name
 *     POST round/requests/add
 *     POST round/requests/withdraw
 *
 * What it is worth is for the rules to say: without the tie-breaker "pedido do
 * chefe" it changes nothing, and with it only so many count.
 */
final class RequestEndpoints
{
    /** How many people the search shows. More than that, and the person writes more of the name. */
    private const FOUND = 8;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission(Permission::VOLUNTARIO_MANAGE), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '/round/requests', self::requests(...), RoundArea::QUERY),
            // A POST, although it saves nothing: a name is never in an address.
            $endpoint('POST', '/round/requests/find', self::find(...)),
            $endpoint('POST', '/round/requests/add', self::add(...)),
            $endpoint('POST', '/round/requests/withdraw', self::withdraw(...)),
        ];
    }

    /** How many requests the newest rules let count; null when they do not look at requests. */
    public static function limit(HrArea $area, int $roundId): ?int
    {
        return array_column($area->services->regras->maisNova($roundId)['definicao']['desempates'] ?? [], 'limite', 'tipo')['pedido_do_chefe'] ?? null;
    }

    private static function requests(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $id = (int) $round['rodada_id'];
        $items = $area->services->pedidosChefe->listar($id, HrArea::user($request));
        $registrations = $area->registrationsOf(array_column($items, 'pessoa_id'), $request);
        return RoundArea::head($round) + [
            'limit' => self::limit($area, $id), 'has_rules' => $area->services->regras->maisNova($id) !== null,
            'requests' => array_map(static fn(array $r): array => [
                'id' => $r['pedido_id'], 'name' => $r['nome'], 'registration_id' => $registrations[$r['pessoa_id']] ?? null,
                'asked_by' => $r['solicitante'], 'reason' => $r['motivo'], 'by' => $r['quem'], 'at' => VolunteerArea::moment($r['quando']),
            ], $items),
        ];
    }

    private static function find(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request);
        $text = HrArea::requiredText($request, 'text', 100, 'Escreva uma parte do nome.');
        $page = $area->services->analiseInscricoes->listar((int) $round['campanha_id'], ['texto' => $text, 'rodada' => $round['codigo'], 'estado' => 'enviada'], HrArea::user($request));
        $asked = array_column($area->services->pedidosChefe->listar((int) $round['rodada_id'], HrArea::user($request)), 'pessoa_id');
        return [
            'people' => array_map(static fn(array $i): array => [
                'signup' => $i['inscricao_id'], 'name' => $i['nome'], 'nickname' => $i['apelido'], 'rank' => $i['cargo']['nome'] ?? null, 'was_asked_for' => in_array($i['pessoa_id'], $asked, true),
            ], array_slice($page->itens, 0, self::FOUND)),
            'total' => $page->total,
        ];
    }

    private static function add(HrArea $area, Request $request): array
    {
        $signup = $request->body['signup'] ?? null;
        if (!is_int($signup)) {
            throw ApiError::invalidFields(['signup' => 'Escolha a pessoa.']);
        }
        $askedBy = HrArea::requiredText($request, 'asked_by', 120, 'Escreva quem pediu.');
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva por quê.');
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $signup, $askedBy, $reason): void {
            // A sign-up of another event has nothing to do with this round.
            $person = $area->services->banco->valor('SELECT pessoa_id FROM voluntario_inscricao WHERE inscricao_id = ? AND campanha_id = ?', [$signup, $round['campanha_id']]) ?? throw ApiError::forbidden();
            try {
                $area->services->pedidosChefe->registrar((int) $round['rodada_id'], (int) $person, $askedBy, $reason, HrArea::user($request));
            } catch (Recusado $refused) {
                // This user already sees the person: they left the round while the page was open.
                throw $refused->motivo === Recusado::NAO_EXISTE ? new ApiError(409, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()) : $refused;
            }
        });
        return self::requests($area, $request);
    }

    private static function withdraw(HrArea $area, Request $request): array
    {
        $id = $request->body['request'] ?? null;
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $id): void {
            if (!is_int($id) || $area->services->banco->valor('SELECT 1 FROM voluntario_pedido_chefe WHERE pedido_id = ? AND rodada_id = ?', [$id, $round['rodada_id']]) === null) {
                throw ApiError::forbidden();
            }
            $area->services->pedidosChefe->retirar($id, HrArea::user($request));
        });
        return self::requests($area, $request);
    }
}
