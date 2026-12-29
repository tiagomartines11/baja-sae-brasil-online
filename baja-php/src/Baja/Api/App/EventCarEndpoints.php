<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\Resultados\Query;
use Baja\Equipes\Cars;
use Baja\Equipes\EventCars;
use Baja\Equipes\History;
use Baja\Equipes\Kind;
use Baja\Model\ProgramaQuery;
use Baja\Model\User;
use Baja\Notas\Recalculations;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/**
 * The cars of an event (docs/equipes.md), for who manages them:
 * equipe.manage on the event, as on the old pages.
 *
 *   GET    cars         the cars, the program's teams, and the events to start from
 *   GET    cars/repeat  the cars of another event, ready to be added to this one
 *   POST   cars         adds one or many: all of them, or none
 *   GET    car          one car, what keeps it from being deleted, and its history
 *   PUT    car          changes it, with its team
 *   DELETE car          only one that has nothing in the event
 *
 * The rules are in Baja\Equipes\Cars.
 */
final class EventCarEndpoints
{
    /** A number that a car has. A new one is from 1 to 999, but older cars may have others. */
    private const NUMBER = '/^(0|[1-9][0-9]{0,5})$/';
    private const LONGEST_REASON = 500;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = []): Endpoint
            => new Endpoint($method, "/api/app/$path", Access::permission(Permission::EQUIPE_MANAGE), $handler, Place::evento(), $query);
        $one = ['car' => [self::NUMBER, true]];
        return [
            $endpoint('GET', 'cars', self::list(...)),
            $endpoint('GET', 'cars/repeat', self::repeat(...), ['from' => [Query::EVENTO, true]]),
            $endpoint('POST', 'cars', self::add(...)),
            $endpoint('GET', 'car', self::car(...), $one),
            $endpoint('PUT', 'car', self::save(...), $one),
            $endpoint('DELETE', 'car', self::delete(...), $one),
        ];
    }

    /** Whether Início shows the way to this event's cars. */
    public static function mayManage(?User $user, string $eventId): bool
    {
        return Authorization::can($user, Permission::EQUIPE_MANAGE, ScopeNode::evento($eventId));
    }

    /** @return array<string, mixed> schema EventCars */
    private static function list(Request $request): array
    {
        $event = self::event($request);
        $user = $request->caller()->user;
        return [
            'event' => array_diff_key($event, ['program' => 0]),
            'program' => ['id' => $event['program'], 'name' => (string) ProgramaQuery::create()->findPk($event['program'])->getNome()],
            'cars' => EventCars::cars($event['id']),
            'teams' => EventCars::teams($event['program'], $event['id'], self::managesCars($request)),
            'sources' => self::sources($request, $event),
            // Who may not can still add a car without a team.
            'can_create_teams' => Authorization::can($user, Permission::EQUIPE_PERMANENTE_MANAGE, ScopeNode::programa($event['program'])),
        ];
    }

    /** @return array<string, mixed> */
    private static function repeat(Request $request): array
    {
        $event = self::event($request);
        $from = $request->query['from'];
        if (!in_array($from, array_column(self::sources($request, $event), 'id'), true)) {
            throw ApiError::notFound('Este evento não existe, não tem carros, ou é de outro programa.');
        }
        return ['cars' => EventCars::toRepeat($event['program'], $from)];
    }

    /** @return array<string, mixed> schema TeamRegistryOutcome */
    private static function add(Request $request): array
    {
        $cars = $request->body['cars'] ?? null;
        $isList = is_array($cars) && array_is_list($cars) && $cars !== [] && count($cars) <= Cars::MOST
            && array_filter($cars, static fn(mixed $car): bool => !is_array($car)) === [];
        if (!$isList || array_diff_key($request->body, ['cars' => 0, 'reason' => 0]) !== []) {
            throw ApiError::invalidFields(['cars' => 'Valor inválido.']);
        }
        $reason = self::reason($request);
        return RegistryOutcome::of(Kind::CAR, [], static function () use ($request, $cars, $reason): null {
            Cars::add($request->query['evt'], $cars, $reason, self::username($request));
            return null;
        });
    }

    /** @return array<string, mixed> schema EventCarPage */
    private static function car(Request $request): array
    {
        $event = self::event($request);
        $number = (int) $request->query['car'];
        $fields = Cars::find($event['id'], $number) ?? throw ApiError::notFound("Não existe o carro $number neste evento.");
        return [
            'car' => EventCars::car($number, $fields),
            'kept_by' => Cars::keptBy($event['id'], $number),
            'history' => History::ofCar($event['id'], $number),
        ];
    }

    /** @return array<string, mixed> schema TeamRegistryOutcome */
    private static function save(Request $request): array
    {
        [$sent, $opened] = RegistryOutcome::opened($request);
        $reason = self::reason($request);
        $typed = array_diff_key($sent, ['reason' => 0]);
        return RegistryOutcome::of(Kind::CAR, $typed, static fn(): string
            => Cars::save($request->query['evt'], (int) $request->query['car'], $typed, $opened, $reason, self::username($request)));
    }

    /** @return array<string, mixed> schema TeamRegistryOutcome */
    private static function delete(Request $request): array
    {
        $reason = self::reason($request);
        return RegistryOutcome::of(Kind::CAR, [], static function () use ($request, $reason): null {
            $eventId = $request->query['evt'];
            foreach (Cars::delete($eventId, (int) $request->query['car'], $reason, self::username($request)) as $provaId) {
                $request->afterAnswer(static fn() => Recalculations::afterAnswer($eventId, $provaId));
            }
            return null;
        });
    }

    /** @return array{id: string, title: string, year: ?int, finished: bool, program: string} */
    private static function event(Request $request): array
    {
        return EventCars::event($request->query['evt']) ?? throw ApiError::notFound('Este evento não existe.');
    }

    /** @return list<array<string, mixed>> */
    private static function sources(Request $request, array $event): array
    {
        return EventCars::sources($event['program'], $event['id'], self::managesCars($request));
    }

    /** @return \Closure(string): bool whether who asks manages the cars of an event */
    private static function managesCars(Request $request): \Closure
    {
        $user = $request->caller()->user;
        return static fn(string $eventId): bool => self::mayManage($user, $eventId);
    }

    /** Why, which only a finished event needs. Null when nothing was typed. */
    private static function reason(Request $request): ?string
    {
        $reason = $request->body['reason'] ?? null;
        if ($reason !== null && (!is_string($reason) || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > self::LONGEST_REASON)) {
            throw ApiError::invalidFields(['reason' => 'Use até ' . self::LONGEST_REASON . ' letras.']);
        }
        return $reason === null || trim($reason) === '' ? null : trim($reason);
    }

    private static function username(Request $request): string
    {
        return (string) $request->caller()->user->getUsername();
    }
}
