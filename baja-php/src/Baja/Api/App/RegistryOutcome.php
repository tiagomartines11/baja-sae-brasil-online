<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Equipes\History;
use Baja\Equipes\Kind;
use Baja\Equipes\Records;
use Baja\Equipes\Refused;

/**
 * The answer to a change of a school, a campus, a team or a car (schema
 * TeamRegistryOutcome). A refusal or a conflict is a normal answer; something
 * typed wrong is 422, and what the person may not touch is 403 or 404.
 */
final class RegistryOutcome
{
    /**
     * @param array<string, mixed> $sent the fields of the request, to say where they are not what is stored
     * @param callable(): (int|string|null) $change the id of what it created, or the new version of what it saved
     * @return array<string, mixed> schema TeamRegistryOutcome
     */
    public static function of(Kind $kind, array $sent, callable $change): array
    {
        try {
            $result = $change();
            return self::answer('done', id: is_int($result) ? $result : null, version: is_string($result) ? $result : null);
        } catch (Refused $refused) {
            return match ($refused->reason) {
                Refused::INVALID => throw ApiError::invalidFields($refused->fields),
                Refused::NOT_FOUND => throw ApiError::notFound($refused->getMessage()),
                Refused::NOT_ALLOWED => throw new ApiError(403, ApiError::FORBIDDEN, $refused->getMessage()),
                Refused::RULE => self::answer('refused', message: $refused->getMessage()),
                Refused::CONFLICT => self::answer('conflict', message: $refused->getMessage(), conflict: $refused->stored === null ? null : [
                    // Sent back with the next save, which then goes over it on purpose.
                    'version' => Records::version($refused->stored),
                    'differences' => self::differences($kind, $refused->stored, $sent),
                ]),
            };
        }
    }

    /** @return array{0: array<string, mixed>, 1: string} the fields sent, and the version of the record on the person's screen */
    public static function opened(Request $request): array
    {
        $version = $request->body['version'] ?? null;
        if (!is_string($version) || preg_match('/^[0-9a-f]{16}$/D', $version) !== 1) {
            throw ApiError::invalidFields(['version' => 'Valor inválido.']);
        }
        return [array_diff_key($request->body, ['version' => 0]), $version];
    }

    /** @return list<array{field: string, stored: ?string}> */
    private static function differences(Kind $kind, array $stored, array $sent): array
    {
        return array_map(static fn(array $change): array => [
            'field' => $change['field'],
            // A team by its name: the person never sees its number.
            'stored' => $change['field'] === 'team_id' && $change['before'] !== null
                ? (Records::find(Kind::TEAM, (int) $change['before'])['name'] ?? $change['before'])
                : $change['before'],
        ], History::changes($kind, $stored, array_merge($stored, array_intersect_key($sent, $stored))));
    }

    /** @return array<string, mixed> schema TeamRegistryOutcome */
    private static function answer(string $outcome, ?int $id = null, ?string $version = null, ?string $message = null, ?array $conflict = null): array
    {
        return ['outcome' => $outcome, 'id' => $id, 'version' => $version, 'message' => $message, 'conflict' => $conflict];
    }
}
