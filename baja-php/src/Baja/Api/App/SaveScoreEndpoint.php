<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Notas\Conflict;
use Baja\Notas\JudgePhones;
use Baja\Notas\Recalculations;
use Baja\Notas\SaveOutcome;
use Baja\Notas\ScoreSaver;
use Baja\Notas\ScoreSheet;
use Baja\Notas\SentSaves;
use Baja\Rbac\Permission\Permission;

/**
 * POST /api/app/scores?evt=26BR&p=AVF: one save of one car.
 *
 * Every rule is in Baja\Notas\ScoreSaver, which today's pages use too. Here
 * is only the translation from JSON and back.
 *
 * A refused save is a normal answer (200, "result"), not an error of the
 * API: the app then knows that the server judged it, and shows the judge why
 * and what is stored now. An error means it was not judged, so the app keeps
 * it and sends it again, with the same id.
 */
final class SaveScoreEndpoint
{
    private const ACTIONS = [
        ScoreSheet::NORMAL => ['save', 'clear'],
        ScoreSheet::LAPS => ['save', 'clear'],
        ScoreSheet::ROLLING => ['add', 'correct', 'remove'],
    ];

    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'POST',
            path: '/api/app/scores',
            access: Access::permission(Permission::PROVA_ENTER_SCORES),
            place: Place::prova(),
            handler: self::answer(...),
        );
    }

    /** @return array<string, mixed> */
    public static function answer(Request $request): array
    {
        $prova = ScoresEndpoint::prova($request);
        $body = self::checked($request->body, self::ACTIONS[ScoreSheet::kind($prova)]);
        ['id' => $id, 'action' => $action, 'car' => $car, 'values' => $values, 'version' => $version, 'entry' => $entry] = $body;

        $username = (string) $request->caller()->user->getUsername();
        $saver = new ScoreSaver($prova, $username, $id, $body['form']);
        $outcome = match ($action) {
            'save' => $saver->save($car, $values, $version),
            'clear' => $saver->clear($car, $values, $version),
            'add' => $saver->addEntry((string) $car, $values),
            'correct' => $saver->correctEntry($car, $entry, $values, $version),
            'remove' => $saver->removeEntry($car, $entry, $version),
        };
        if ($outcome->status === SaveOutcome::FAILED) {
            throw new ApiError(500, ApiError::INTERNAL_ERROR, 'Erro no servidor. A nota não foi salva.');
        }

        if ($outcome->status === SaveOutcome::EVENT_ENDED) {
            // An error, and not one more "result": also an app opened before this
            // existed then keeps the score on the phone, with the message.
            throw ApiError::eventFinished();
        }

        [$eventId, $provaId] = [(string) $prova->getEventoId(), (string) $prova->getProvaId()];
        if ($body['phone'] !== null) {
            JudgePhones::called($eventId, $provaId, $body['phone'], $username, $body['waiting'], $body['attention']);
        }
        if ($outcome->status === SaveOutcome::SAVED) {
            $request->afterAnswer(static fn() => Recalculations::afterAnswer($eventId, $provaId));
        }
        return [
            'result' => $outcome->status,
            'now' => date('Y-m-d H:i:s'),
            'version' => $outcome->version,
            'errors' => (object) $outcome->errors,
            'conflict' => $outcome->conflict === null ? null : self::conflict($outcome->conflict),
            'stored' => ScoreSheet::car($prova, $car),
        ];
    }

    /** @return array<string, mixed> schema ScoreConflict */
    private static function conflict(Conflict $conflict): array
    {
        return [
            'by' => $conflict->by,
            'at' => $conflict->at,
            'deleted' => $conflict->deleted,
            'entry' => $conflict->entry,
            'fields' => (object) array_map(
                static fn(array $field): array => ['typed' => ScoreSheet::text($field['typed']), 'stored' => ScoreSheet::text($field['stored'])],
                $conflict->fields
            ),
        ];
    }

    /**
     * Only the shape: what each field of the prova accepts is EntryValidator's
     * to say. A wrong shape is a mistake of the app, never of the judge.
     *
     * @param list<string> $actions
     * @return array{id: string, action: string, car: int, form: string, version: ?int, entry: ?string, values: array<string, string|list<string>>, phone: ?string, waiting: int, attention: int}
     */
    private static function checked(array $body, array $actions): array
    {
        $body += ['version' => null, 'entry' => null, 'values' => [], 'phone' => null, 'waiting' => 0, 'attention' => 0];
        $isText = static fn(mixed $value, string $pattern): bool => is_string($value) && preg_match($pattern, $value) === 1;
        $isCount = static fn(mixed $value, int $most): bool => is_int($value) && $value >= 0 && $value <= $most;
        $action = $body['action'] ?? null;
        $changesEntry = in_array($action, ['correct', 'remove'], true);
        $right = [
            'id' => $isText($body['id'] ?? null, SentSaves::ID_PATTERN),
            'action' => in_array($action, $actions, true),
            'car' => $isCount($body['car'] ?? null, 999999),
            'form' => $isText($body['form'] ?? null, '/^[0-9a-f]{16}$/D'),
            // Without the version it was opened with, a save could erase somebody else's.
            'version' => $isCount($body['version'], PHP_INT_MAX) || ($action === 'add' && $body['version'] === null),
            'entry' => $changesEntry ? $isText($body['entry'], '/^\d{1,6}-[0-9a-f]{12}$/D') : $body['entry'] === null,
            'values' => is_array($body['values']) && array_filter($body['values'], static fn(mixed $value): bool => !(is_string($value)
                || (is_array($value) && array_is_list($value) && array_filter($value, static fn(mixed $item): bool => !is_string($item)) === []))) === [],
            'phone' => $body['phone'] === null || $isText($body['phone'], JudgePhones::ID_PATTERN),
            'waiting' => $isCount($body['waiting'], 999),
            'attention' => $isCount($body['attention'], 999),
        ];
        $wrong = array_diff_key($body, $right) + array_filter($right, static fn(bool $isRight): bool => !$isRight);
        if ($wrong !== []) {
            throw ApiError::invalidFields(array_map(static fn(): string => 'Valor inválido.', $wrong));
        }
        return $body;
    }
}
