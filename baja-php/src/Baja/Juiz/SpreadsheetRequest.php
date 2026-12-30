<?php
declare(strict_types=1);

namespace Baja\Juiz;

/**
 * What the old Enduro spreadsheet sends to juiz/remote.php: one JSON object,
 * with the secret it shares with the server in "key".
 *
 *     {"key": "...", "cars": [{"number": 11, "laps": 9, ...}], "raceTime": 600}
 *
 * The key is part of the JSON, and the spreadsheet cannot be changed to send
 * it in a header. So it is looked for in the text first, and the JSON is only
 * read when the right key is there.
 */
final class SpreadsheetRequest
{
    /**
     * The biggest body that is read. A line of a car takes about 100
     * characters: this is more than five times an event of 100 cars.
     */
    public const MOST_BYTES = 64 * 1024;

    /** The body of this request, never more than one byte over the limit. */
    public static function body(): string
    {
        return (string) file_get_contents('php://input', false, null, 0, self::MOST_BYTES + 1);
    }

    /**
     * The request, or null when it is not from the spreadsheet: the key is
     * missing or wrong, the server has none, or the body is too big.
     *
     * @param mixed $remoteKey the server's REMOTE_KEY
     * @return array<string, mixed>|null
     */
    public static function read(#[\SensitiveParameter] string $body, #[\SensitiveParameter] mixed $remoteKey): ?array
    {
        if (!is_string($remoteKey) || $remoteKey === '' || strlen($body) > self::MOST_BYTES) {
            return null;
        }
        if (!self::textHasKey($body, $remoteKey)) {
            return null;
        }
        // The key found in the text may be anywhere in it. What counts is the
        // one of the object itself.
        $request = json_decode($body, true);
        $key = is_array($request) ? ($request['key'] ?? null) : null;
        return is_string($key) && hash_equals($remoteKey, $key) ? $request : null;
    }

    /** Whether the first "key": "..." of the text is this key. */
    private static function textHasKey(#[\SensitiveParameter] string $body, #[\SensitiveParameter] string $remoteKey): bool
    {
        if (preg_match('/"key"\s*+:\s*+("(?:[^"\\\\]++|\\\\.)*+")/s', $body, $match) !== 1) {
            return false;
        }
        // Read as JSON too, on its own: a "/" may be written as "\/".
        $key = json_decode($match[1]);
        return is_string($key) && hash_equals($remoteKey, $key);
    }
}
