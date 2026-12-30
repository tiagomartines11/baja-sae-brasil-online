<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Fila\Actor;
use Baja\Fila\Fila;
use Baja\Fila\QueueService;
use Baja\Fila\QueueView;

/**
 * A queue for a team: its own numbers, taking one, swapping it and giving it
 * up. Who may: whoever holds that car's code for that queue
 * ({EVT}_FILA_{n}_{car}), and the queue's managers. It is not a role, so the
 * endpoint checks it (car()), for reading and for every action.
 */
final class QueueTeamEndpoints
{
    private const CAR = ['car' => ['/^[1-9][0-9]{0,5}$/', true]];

    /**
     * The numbers one person may take or swap in ten minutes: one every
     * twenty seconds. All the teams of a venue share its address, and all of
     * them take one in the minute the queue opens.
     */
    public const NUMBERS = 30;
    public const PER_ADDRESS = 3000;
    public const SECONDS = 600;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $numbers = new StricterLimit('queue-team-numbers', self::NUMBERS, self::PER_ADDRESS, self::SECONDS);
        $endpoint = static fn(string $method, string $path, \Closure $handler, ?StricterLimit $limit = null): Endpoint
            => new Endpoint($method, "/api/app/queue/team$path", Access::forumAccount(), $handler, Place::fila(), self::CAR, limit: $limit);
        return [
            $endpoint('GET', '', self::read(...)),
            $endpoint('POST', '/take', self::take(...), $numbers),
            $endpoint('POST', '/swap', self::swap(...), $numbers),
            $endpoint('POST', '/give-up', self::giveUp(...)),
        ];
    }

    /** @return array<string, mixed> */
    public static function read(Request $request): array
    {
        return self::view($request, self::car($request));
    }

    /** @return array<string, mixed> */
    public static function take(Request $request): array
    {
        $open = QueueBody::open($request);
        return self::act($request, static fn(QueueService $queues, string $evt, int $id, int $car, Actor $actor)
            => $queues->take($evt, $id, $car, $open, $actor));
    }

    /** @return array<string, mixed> */
    public static function swap(Request $request): array
    {
        [$number, $seen] = [QueueBody::integer($request, 'number'), QueueBody::integer($request, 'seen')];
        return self::act($request, static fn(QueueService $queues, string $evt, int $id, int $car, Actor $actor)
            => $queues->swap($evt, $id, $car, $number, $seen, $actor));
    }

    /** @return array<string, mixed> */
    public static function giveUp(Request $request): array
    {
        [$number, $seen] = [QueueBody::integer($request, 'number'), QueueBody::integer($request, 'seen')];
        return self::act($request, static fn(QueueService $queues, string $evt, int $id, int $car, Actor $actor)
            => $queues->giveUp($evt, $id, $car, $number, $seen, $actor));
    }

    /**
     * @param callable(QueueService, string, int, int, Actor): mixed $action
     * @return array<string, mixed>
     */
    private static function act(Request $request, callable $action): array
    {
        $car = self::car($request);
        return QueueBody::outcome(
            $request,
            static fn() => $action(QueueService::forRequest(), $request->query['evt'], (int) $request->query['id'], $car, Actor::of($request->caller()->user)),
            static fn(): array => ['view' => self::view($request, $car)]
        );
    }

    /** The car in the address, once it is certain that the person may act for it. */
    private static function car(Request $request): int
    {
        $user = $request->caller()->user;
        ['evt' => $evt, 'id' => $id, 'car' => $car] = $request->query;
        if ($user === null || !Fila::checkPermissaoFila((string) $user->getUsername(), $evt, $id, $car)) {
            throw ApiError::forbidden();
        }
        return (int) $car;
    }

    /** @return array<string, mixed> */
    private static function view(Request $request, int $car): array
    {
        return QueueView::forRequest()->forTeam($request->query['evt'], (int) $request->query['id'], $car)
            ?? throw ApiError::notFound('Esta fila não existe.');
    }
}
