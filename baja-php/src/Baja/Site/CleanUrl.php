<?php
declare(strict_types=1);

namespace Baja\Site;

/** The address of a page of the old results site, made safe to send somebody to. */
final class CleanUrl
{
    /**
     * The path for a Location header, which must stay on this site.
     *
     * The path comes from the visitor. "//evil.example/prova.php" would be
     * read by the browser as another host, and so would "/\evil.example"
     * (browsers treat "\" as "/"). Leading slashes are collapsed to one, and
     * a path with anything but plain URL characters falls back to "/".
     */
    public static function safePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if (preg_match('#^/[A-Za-z0-9_./-]*$#D', $path) !== 1) {
            return '/';
        }
        return $path;
    }
}
