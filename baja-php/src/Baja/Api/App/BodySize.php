<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * How big the body of a request that saves may be. It is checked before the
 * JSON is read: reading a big one takes a worker's time, whoever sent it.
 *
 * Nearly everything a page sends is far below NORMAL. What may be bigger is in
 * LARGER, by address. Before adding one there, look for the most its handler
 * accepts, and give it room: nobody should ever lose what they typed to this.
 * BodySizeTest has the biggest real one of each kind.
 *
 * nginx has a limit too, 1 MB for all of them (baja-web.conf.template).
 */
final class BodySize
{
    public const NORMAL = 64 * 1024;
    /** Long texts, and lists with a line for each of up to a thousand people. */
    public const LONG = 256 * 1024;
    /** As much as nginx lets through. */
    public const MOST = 1024 * 1024;

    /**
     * The most names of fields, all of them together, in a body bigger than
     * NORMAL. What takes long to read is a great many names, not a long text.
     * The biggest real one, the marks of a thousand people, has four thousand.
     */
    public const KEYS = 10_000;

    private const HR = '/api/app/manage/volunteers';

    public const LARGER = [
        // A picture, inside the JSON.
        '/api/app/profile/photo' => self::MOST,
        self::HR . '/registration/change-photo' => self::MOST,
        // A whole config: up to 300 thousand characters, and each quote takes two.
        '/api/app/config/prova' => self::MOST,
        '/api/app/config/prova/new' => self::MOST,
        '/api/app/config/resultado' => self::MOST,
        '/api/app/config/resultado/new' => self::MOST,
        '/api/app/config/menu' => self::MOST,
        // A score sheet, whose fields each prova's config decides.
        '/api/app/scores' => self::LONG,
        // Up to 100 links, each with an address of up to 2000 characters.
        '/api/app/event/links' => self::MOST,
        // Forms with as many long answers as HR asks for.
        '/api/app/profile/card' => self::LONG,
        '/api/app/volunteer/registration' => self::LONG,
        '/api/app/volunteer/signup' => self::LONG,
        '/api/app/volunteer/signup/draft' => self::LONG,
        '/api/app/volunteer/signup/item' => self::LONG,
        // Texts of up to 60 thousand characters.
        self::HR . '/setup/email' => self::LONG,
        self::HR . '/setup/email/preview' => self::LONG,
        self::HR . '/setup/text' => self::LONG,
        // Lists: activities, people, lines of the demand, rules.
        self::HR . '/setup/activities' => self::LONG,
        self::HR . '/round/rules' => self::LONG,
        self::HR . '/round/demand/copy' => self::LONG,
        self::HR . '/round/selection/decide' => self::LONG,
        self::HR . '/round/selection/undo' => self::LONG,
        self::HR . '/round/allocation/change' => self::LONG,
        self::HR . '/round/allocation/was-saved' => self::LONG,
        self::HR . '/round/allocation/tell' => self::LONG,
        self::HR . '/relations/clear' => self::LONG,
        self::HR . '/attendance/mark' => self::LONG,
    ];

    public static function mostFor(string $path): int
    {
        return self::LARGER[$path] ?? self::NORMAL;
    }

    /** @throws ApiError 413, the same answer as nginx's */
    public static function check(string $path, #[\SensitiveParameter] string $rawBody): void
    {
        if (strlen($rawBody) > self::mostFor($path) || (strlen($rawBody) > self::NORMAL && self::keys($rawBody) > self::KEYS)) {
            throw new ApiError(413, 'too_large', 'O conteúdo enviado é grande demais.');
        }
    }

    /** Without what is between quotes, each ":" left is one name of a field. */
    private static function keys(#[\SensitiveParameter] string $json): int
    {
        $withoutTexts = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', $json);
        // Null: it could not be read, so it is not JSON that a page would send.
        return $withoutTexts === null ? PHP_INT_MAX : substr_count($withoutTexts, ':');
    }
}
