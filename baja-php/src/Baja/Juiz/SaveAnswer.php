<?php
declare(strict_types=1);

namespace Baja\Juiz;

/**
 * Where the judge goes after a save that was accepted: a redirect, as
 * always, or its address in JSON when default/js/salvar-nota.js sent the
 * form.
 *
 * The script sends the form itself so that the page, and what was typed in
 * it, is still there when no good answer comes back (session ended, no
 * connection). A browser does not let a script see where a redirect leads,
 * and "saved, go to the list" and "session ended, go to the login" are both
 * redirects; hence the JSON for the first.
 */
final class SaveAnswer
{
    /** The header the script sends: X-Salvar-Nota: 1. */
    private const HEADER = 'HTTP_X_SALVAR_NOTA';

    /** Sends the answer's headers and body. The page may go on working after it. */
    public static function goTo(string $location): void
    {
        if (!isset($_SERVER[self::HEADER])) {
            header('Location: ' . $location);
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode(['location' => $location]);
    }

    /** The <script> for a page with such a form. */
    public static function script(): string
    {
        // /js/ is cached for 30 days: the version in the URL is the file's date.
        $file = dirname(__DIR__, 3) . '/default/js/salvar-nota.js';
        return '<script type="module" src="/js/salvar-nota.js?v=' . (int) @filemtime($file) . '"></script>';
    }
}
