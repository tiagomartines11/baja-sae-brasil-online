<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Fila\Notices;
use Baja\Fila\Refused;
use Propel\Runtime\Propel;

/** What the queues' endpoints share: reading what was sent, and answering an action. */
final class QueueBody
{
    /** Cars and numbers are whole numbers above zero; "seen" is a time in milliseconds. */
    public static function integer(Request $request, string $field): int
    {
        $value = $request->body[$field] ?? null;
        if (!is_int($value) || $value < 0) {
            throw ApiError::invalidFields([$field => 'Valor inválido.']);
        }
        return $value;
    }

    /** @return array<int, int> number => seen, from [{"number": 12, "seen": 1790000000000}] */
    public static function open(Request $request): array
    {
        $open = [];
        $sent = $request->body['open'] ?? null;
        foreach (is_array($sent) && array_is_list($sent) ? $sent : [null] as $item) {
            if (!is_array($item) || !is_int($item['number'] ?? null) || !is_int($item['seen'] ?? null)) {
                throw ApiError::invalidFields(['open' => 'Valor inválido.']);
            }
            $open[$item['number']] = $item['seen'];
        }
        return $open;
    }

    /**
     * Does the action and says how it went. A refusal is an answer like the
     * others (200), not an error: it carries the reason and the queue as it
     * is now, so that the screen shows what changed.
     *
     * @param callable(): mixed $action throws Refused
     * @param callable(?Refused): array<string, mixed> $now the rest of the answer, read after the action
     * @return array<string, mixed>
     */
    public static function outcome(Request $request, callable $action, callable $now): array
    {
        $refused = null;
        try {
            $action();
            $place = $request->query;
            $request->afterAnswer(static fn() => self::sendNotices($place['evt'], (int) $place['id']));
        } catch (Refused $refused) {
            if ($refused->reason === Refused::NO_SUCH_QUEUE) {
                throw ApiError::notFound($refused->getMessage());
            }
        }
        return [
            'outcome' => $refused === null ? 'done' : 'refused',
            'reason' => $refused?->reason,
            'message' => $refused?->getMessage(),
        ] + $now($refused);
    }

    /** The person has their answer and the queue is free: now OneSignal may take its time. */
    private static function sendNotices(string $eventoId, int $filaId): void
    {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            Notices::send(Propel::getWriteConnection('resultados'), $eventoId, $filaId);
        } catch (\Throwable $error) {
            // They stay pending, and the manager's page shows them as failed.
            error_log("Fila $eventoId/$filaId: notices not sent: " . $error->getMessage());
        }
    }
}
