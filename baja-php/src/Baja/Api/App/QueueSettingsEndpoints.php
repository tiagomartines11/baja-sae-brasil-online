<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\Resultados\Query;
use Baja\Evento\EventLock;
use Baja\Fila\Actor;
use Baja\Fila\QueueSettings;
use Baja\Fila\Refused;
use Baja\Rbac\NodeLifecycle;
use Baja\Rbac\Permission\Permission;

/**
 * The settings of an event's queues, for who manages the queues of the event
 * (fila.manage on the event; managing one queue is not enough).
 */
final class QueueSettingsEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, \Closure $handler, array $query = []): Endpoint
            => new Endpoint($method, '/api/app/queue/settings', Access::permission(Permission::FILA_MANAGE), $handler, Place::evento(), $query);
        $one = ['id' => [Query::FILA, true]];
        return [
            $endpoint('GET', self::read(...)),
            $endpoint('POST', self::create(...)),
            $endpoint('PUT', self::update(...), $one),
            $endpoint('DELETE', self::delete(...), $one),
        ];
    }

    /** @return array<string, mixed> */
    public static function read(Request $request): array
    {
        return self::queues($request) + ['defaults' => QueueSettings::defaults(), 'finished' => EventLock::isLocked($request->query['evt'])];
    }

    /** @return array<string, mixed> */
    public static function create(Request $request): array
    {
        $values = self::values($request);
        return self::outcome($request, static fn(QueueSettings $settings, string $evt, Actor $actor)
            => $settings->create($evt, $values, $actor));
    }

    /** @return array<string, mixed> */
    public static function update(Request $request): array
    {
        $values = self::values($request);
        $seen = $request->body['seen'] ?? null;
        if (!is_string($seen)) {
            throw ApiError::invalidFields(['seen' => 'Valor inválido.']);
        }
        return self::outcome($request, static fn(QueueSettings $settings, string $evt, Actor $actor)
            => $settings->update($evt, (int) $request->query['id'], $values, $seen, $actor));
    }

    /** @return array<string, mixed> */
    public static function delete(Request $request): array
    {
        return self::outcome($request, static fn(QueueSettings $settings, string $evt, Actor $actor)
            => $settings->delete($evt, (int) $request->query['id'], $actor, NodeLifecycle::forRequest()));
    }

    /** @return array<string, mixed> what was sent, once it is right */
    private static function values(Request $request): array
    {
        $wrong = QueueSettings::validate($request->body);
        if ($wrong !== []) {
            throw ApiError::invalidFields($wrong);
        }
        return $request->body;
    }

    /**
     * @param callable(QueueSettings, string, Actor): mixed $action
     * @return array<string, mixed>
     */
    private static function outcome(Request $request, callable $action): array
    {
        $refused = null;
        try {
            $action(QueueSettings::forRequest(), $request->query['evt'], Actor::of($request->caller()->user));
        } catch (Refused $refused) {
            // Answered below, with the queues as they are.
        }
        return [
            'outcome' => $refused === null ? 'done' : 'refused',
            'reason' => $refused?->reason,
            'message' => $refused?->getMessage(),
        ] + self::queues($request);
    }

    /** @return array<string, mixed> */
    private static function queues(Request $request): array
    {
        return ['queues' => QueueSettings::forRequest()->all($request->query['evt'])];
    }
}
