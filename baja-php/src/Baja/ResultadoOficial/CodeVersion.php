<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Util\Env;

/**
 * Which commit of the code is running, for whoever reads a saved result years
 * from now.
 *
 * On the servers the code arrives with "git pull". Git then writes a line in
 * .git/logs/HEAD: "<commit before> <commit after> <who> <when> <what>". The
 * container sees only that folder, read-only (docker-compose.prod.yml), at the
 * address in CODE_LOG_DIR. Null when it can't be known: on a development
 * machine, or after git has emptied an old log. It is then saved as unknown.
 */
final class CodeVersion
{
    public const SETTING = 'CODE_LOG_DIR';

    /** More than any line of it. */
    private const LAST_BYTES = 4096;

    public static function current(): ?string
    {
        $folder = (string) Env::get(self::SETTING);
        return $folder === '' ? null : self::in($folder . '/HEAD');
    }

    public static function in(string $log): ?string
    {
        $size = is_file($log) ? (int) @filesize($log) : 0;
        if ($size === 0) {
            return null;
        }
        $end = @file_get_contents($log, false, null, max(0, $size - self::LAST_BYTES));
        $lines = explode("\n", trim((string) $end));
        return preg_match('/^[0-9a-f]{40} ([0-9a-f]{40}) /', end($lines), $match) === 1 ? $match[1] : null;
    }
}
