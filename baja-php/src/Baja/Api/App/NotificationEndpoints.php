<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Api\RateLimiter;
use Baja\Api\Resultados\Query;
use Baja\Programa\SitePrograma;
use Baja\Push\Audience;
use Baja\Push\Devices;
use Baja\Push\Kind;
use Baja\Push\Notifications;
use Baja\Push\Refused;
use Baja\Push\Settings;

/**
 * "Notificações": a visitor's device turns them on and chooses what to
 * follow (docs/notificacoes.md). Nobody logs in for this.
 *
 * The device is known by its address at its push service, which only its
 * browser and we have: sending it proves whose it is. It is therefore a
 * secret. It comes in the body, never in the address of the request, where a
 * log would keep it, and is in no answer.
 */
final class NotificationEndpoints
{
    /**
     * New devices from one internet address. At an event hundreds of phones
     * share the venue's; they do not all turn notifications on in the same
     * ten minutes.
     */
    private const NEW_DEVICES = 300;
    private const NEW_DEVICES_SECONDS = 600;
    /** And in a whole day: more than one address of a venue needs. */
    private const NEW_DEVICES_A_DAY = 2000;

    /**
     * Of each request, a minute, from one internet address: a venue where
     * hundreds of people turn notifications on at once has to fit.
     */
    private const PER_MINUTE = 600;

    /** "Enviar um teste para mim", per device. */
    private const TESTS_PER_MINUTE = 3;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $limit = static fn(string $name): StricterLimit => new StricterLimit("notifications-$name", perAccount: self::PER_MINUTE, perAddress: self::PER_MINUTE, seconds: 60);
        $device = static fn(string $action, \Closure $handler): Endpoint
            => new Endpoint('POST', "/api/app/notifications/device/$action", Access::anyone(), $handler, limit: $limit($action), withoutLogin: true);
        return [
            new Endpoint('GET', '/api/app/notifications', Access::anyone(), self::page(...), query: ['evt' => [Query::EVENTO, false]], limit: $limit('page'), withoutLogin: true),
            $device('save', self::save(...)),
            $device('read', self::read(...)),
            $device('follow', self::follow(...)),
            $device('remove', self::remove(...)),
            $device('send-test', self::test(...)),
        ];
    }

    /** What can be followed, and the key a browser subscribes with. @return array<string, mixed> */
    public static function page(Request $request): array
    {
        $devices = self::devices();
        $events = $devices->events($request->query['evt'] ?? null);
        $ids = array_column($events, null, 'id');
        $event = $ids[$request->query['evt'] ?? ''] ?? $events[0] ?? null;
        return [
            'public_key' => Settings::fromEnv()->publicKey,
            'events' => $events,
            'event' => $event,
            'teams' => $event === null ? [] : $devices->teams($event['id']),
        ];
    }

    /** @return array<string, mixed> */
    public static function save(Request $request): array
    {
        $previous = self::text($request, 'previous', true);
        $event = self::text($request, 'event', true);
        return self::answer(static fn(Devices $devices): ?int => $devices->save(
            self::address($request),
            self::text($request, 'p256dh'),
            self::text($request, 'auth'),
            $previous,
            $event,
            static function (): void {
                $from = RateLimiter::clientIdentifier($_SERVER);
                self::limit("push-new:$from", self::NEW_DEVICES, self::NEW_DEVICES_SECONDS);
                self::limit("push-new-day:$from", self::NEW_DEVICES_A_DAY, 86_400);
            },
        ));
    }

    /** @return array<string, mixed> */
    public static function read(Request $request): array
    {
        return self::answer(static function (Devices $devices) use ($request): ?int {
            $id = $devices->find(self::address($request));
            if ($id !== null) {
                $devices->markSeen($id);
            }
            return $id;
        });
    }

    /** @return array<string, mixed> */
    public static function follow(Request $request): array
    {
        $event = self::text($request, 'event');
        $team = $request->body['team'] ?? null;
        $follows = $request->body['follows'] ?? null;
        if (($team !== null && (!is_int($team) || $team < 1)) || !is_bool($follows)) {
            throw ApiError::invalidFields(['follows' => 'Valor inválido.']);
        }
        return self::answer(static function (Devices $devices) use ($request, $event, $team, $follows): ?int {
            $id = $devices->find(self::address($request));
            if ($id !== null) {
                $devices->follow($id, $event, $team ?? Audience::EVENT_IN_GENERAL, $follows);
            }
            return $id;
        });
    }

    /** @return array<string, mixed> */
    public static function remove(Request $request): array
    {
        return self::answer(static function (Devices $devices) use ($request): ?int {
            $id = $devices->find(self::address($request));
            if ($id !== null) {
                $devices->remove($id);
            }
            return null;
        });
    }

    /** @return array<string, mixed> */
    public static function test(Request $request): array
    {
        return self::answer(static function (Devices $devices) use ($request): ?int {
            $id = $devices->find(self::address($request));
            if ($id !== null) {
                self::limit("push-test:$id", self::TESTS_PER_MINUTE, 60);
                Notifications::forRequest()->send(
                    Audience::device($id), 'Teste', 'As notificações chegam neste aparelho.', '/notificacoes', Kind::TEST
                );
            }
            return $id;
        });
    }

    /**
     * Every answer about a device is the device as it is stored now, so that
     * the page never shows something else. Null: it is not stored.
     *
     * @param callable(Devices): ?int $work
     * @return array<string, mixed>
     */
    public static function answer(callable $work): array
    {
        $devices = self::devices();
        try {
            $id = $work($devices);
        } catch (Refused $refused) {
            throw ApiError::refused($refused->getMessage());
        }
        return ['device' => $id === null ? null : $devices->describe($id)];
    }

    public static function address(Request $request): string
    {
        return self::text($request, 'address');
    }

    private static function devices(): Devices
    {
        return Devices::forRequest(SitePrograma::doPedido()->id());
    }

    private static function text(Request $request, string $field, bool $orNull = false): ?string
    {
        $value = $request->body[$field] ?? null;
        if ($value === null && $orNull) {
            return null;
        }
        if (!is_string($value) || $value === '' || strlen($value) > 1000) {
            throw ApiError::invalidFields([$field => 'Valor inválido.']);
        }
        return $value;
    }

    private static function limit(string $bucket, int $limit, int $seconds): void
    {
        if (!RateLimiter::hit($bucket, $limit, $seconds)['allowed']) {
            throw new ApiError(429, ApiError::RATE_LIMITED, 'Muitos pedidos em pouco tempo. Tente de novo em alguns minutos.', headers: ['Retry-After' => '60']);
        }
    }
}
