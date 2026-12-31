<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Contagem\Service\LockBusy;
use Baja\Evento\EventEnding;
use Baja\Evento\EventLock;
use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Rbac\Permission\Permission;
use Baja\ResultadoOficial\Finishing\Check;
use Baja\ResultadoOficial\Finishing\Finishing;
use Baja\ResultadoOficial\Finishing\Notice;
use Baja\ResultadoOficial\Finishing\Outcome;
use Baja\ResultadoOficial\KnownDifferences;
use Baja\ResultadoOficial\OfficialResults;

/**
 * The screen "Finalizar evento" (docs/evento.md, "Depois do fim").
 *
 *   GET  event/finish              how the event stands; checks it when it is open
 *   POST event/finish              ends it and saves its official result
 *   POST event/finish/recalculate  the points of now in place of the published ones
 *   POST event/reopen              opens it again
 *
 * What is refused is a normal answer (200, "result"), as in ConfigEndpoints.
 * The rules are in Baja\ResultadoOficial\Finishing.
 */
final class EventFinishEndpoints
{
    /** @return Endpoint[] */
    public static function all(): array
    {
        $access = Access::permission(Permission::EVENTO_MANAGE);
        return [
            new Endpoint('GET', '/api/app/event/finish', $access, static fn(Request $request): array => self::page($request->query['evt']), Place::evento()),
            new Endpoint('POST', '/api/app/event/finish', $access, self::finish(...), Place::evento()),
            new Endpoint('POST', '/api/app/event/finish/recalculate', $access, self::recalculate(...), Place::evento()),
            new Endpoint('POST', '/api/app/event/reopen', $access, self::reopen(...), Place::evento()),
        ];
    }

    /** @return array<string, mixed> schema EventFinishAnswer */
    private static function finish(Request $request): array
    {
        $body = $request->body;
        $wrong = array_diff_key($body, ['fingerprint' => 0, 'keep' => 0, 'reason' => 0]);
        if (!is_string($body['fingerprint'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $body['fingerprint']) !== 1) {
            $wrong['fingerprint'] = 0;
        }
        if (!is_bool($body['keep'] ?? null)) {
            $wrong['keep'] = 0;
        }
        self::refuseWrong($wrong);
        $eventId = $request->query['evt'];
        $reason = self::reason($body, required: false);
        self::mayTakeLong();
        return self::answer($eventId, (new Finishing())->finish($eventId, self::user($request), $body['fingerprint'], $body['keep'], $reason));
    }

    /** @return array<string, mixed> schema EventFinishAnswer */
    private static function recalculate(Request $request): array
    {
        $body = $request->body;
        $eventId = $request->query['evt'];
        $ofTheEvent = array_map('strval', ProvaQuery::create()->filterByEventoId($eventId)->select('ProvaId')->find()->getData());
        $wrong = array_diff_key($body, ['provas' => 0, 'counts' => 0]);
        foreach (['provas', 'counts'] as $list) {
            $sent = $body[$list] ?? null;
            if (!is_array($sent) || !array_is_list($sent) || array_filter($sent, static fn(mixed $id): bool => !in_array($id, $ofTheEvent, true)) !== []) {
                $wrong[$list] = 0;
            }
        }
        self::refuseWrong($wrong);
        self::mayTakeLong();
        return self::answer($eventId, (new Finishing())->recalculate($eventId, $body['provas'], $body['counts']));
    }

    /** @return array<string, mixed> schema EventFinishAnswer */
    private static function reopen(Request $request): array
    {
        self::refuseWrong(array_diff_key($request->body, ['reason' => 0]));
        $eventId = $request->query['evt'];
        self::mayTakeLong();
        return self::answer($eventId, (new Finishing())->reopen($eventId, self::user($request), self::reason($request->body, required: true)));
    }

    /** @return array<string, mixed> */
    private static function answer(string $eventId, Outcome $outcome): array
    {
        $hasPage = !in_array($outcome->result, [Outcome::BUSY, Outcome::FAILED], true);
        return ['result' => $outcome->result, 'message' => $outcome->message, 'page' => $hasPage ? self::page($eventId, $outcome->check) : null];
    }

    /**
     * @param ?Check $check when it was just made
     * @return array<string, mixed> schema EventFinishPage
     */
    private static function page(string $eventId, ?Check $check = null): array
    {
        self::mayTakeLong();
        $event = EventoQuery::create()->findPk($eventId);
        $page = ['event' => ['id' => $eventId, 'title' => (string) $event->getTitulo(), 'test' => $event->isTeste()]];
        $isEnded = EventLock::isLocked($eventId);
        $version = OfficialResults::forApp()->latest($eventId);
        $reopening = EventEnding::lastReopening($eventId);
        $busy = null;
        if (!$isEnded && $check === null) {
            try {
                $check = (new Finishing())->check($eventId);
            } catch (LockBusy) {
                $busy = 'A contagem de voltas ainda está gravando. Espere alguns segundos e confira de novo.';
            }
        }
        $end = EventEnding::lastEnd($eventId);
        return $page + [
            'ended' => !$isEnded ? null : [
                'by' => $end['username'] ?? null,
                'at' => $end['at'] ?? null,
                'version' => $version === null ? null : [
                    'number' => $version->number,
                    'code' => $version->codeVersion === null ? null : substr($version->codeVersion, 0, 8),
                    'contents' => Check::contentsOf($version->items),
                    'reason' => $version->reason,
                    'warnings' => array_values(array_filter($version->warnings, static fn(string $line): bool => !KnownDifferences::isOne($line))),
                ],
            ],
            'reopened' => $reopening === null ? null : ['by' => $reopening['username'], 'at' => $reopening['at'], 'reason' => $reopening['reason']],
            'saved_version' => $version?->number,
            'busy' => $busy,
            'check' => $isEnded || $check === null ? null : self::check($check),
        ];
    }

    /** @return array<string, mixed> schema EventFinishCheck */
    private static function check(Check $check): array
    {
        $notices = static fn(array $list): array => array_map(static fn(Notice $notice): array => $notice->toArray(), $list);
        return [
            'fingerprint' => $check->fingerprint(),
            'problems' => $notices($check->problems),
            'warnings' => $notices($check->warnings),
            'points' => $check->points === null || !$check->points->isNeeded() ? null : [
                'cars' => count($check->points->cars()),
                'provas' => $check->points->provas,
                'groups' => $check->points->groups,
            ],
            'laps' => $check->laps,
            'contents' => $check->contents(),
        ];
    }

    private static function user(Request $request): string
    {
        return (string) $request->caller()->user->getUsername();
    }

    private static function reason(array $body, bool $required): string
    {
        $reason = $body['reason'] ?? '';
        if (!is_string($reason) || !mb_check_encoding($reason, 'UTF-8')) {
            throw ApiError::invalidFields(['reason' => 'Valor inválido.']);
        }
        $reason = trim($reason);
        if ($required && $reason === '') {
            throw ApiError::invalidFields(['reason' => 'Escreva por quê.']);
        }
        if (mb_strlen($reason) > EventEnding::LONGEST_REASON) {
            throw ApiError::invalidFields(['reason' => 'O motivo pode ter até ' . EventEnding::LONGEST_REASON . ' letras.']);
        }
        return $reason;
    }

    /** @param array<string, mixed> $wrong field => anything. A wrong shape is a mistake of the app */
    private static function refuseWrong(array $wrong): void
    {
        if ($wrong !== []) {
            throw ApiError::invalidFields(array_map(static fn(): string => 'Valor inválido.', $wrong));
        }
    }

    private static function mayTakeLong(): void
    {
        ignore_user_abort(true); // closing the page must not stop it half way
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
    }
}
