<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Site;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Which files our pages ask OTHER companies' servers for (BAJAAPP-121).
 *
 * A page is more than its own text: it also tells the browser to fetch
 * scripts, styles and fonts. When one of them lives on another company's
 * server, that company learns the visitor's IP address and which site they
 * were on, and the page breaks if that server is down. So we keep copies of
 * those files in default/js and default/css and serve them ourselves.
 *
 * These tests open no page. They read the source code as plain text and look
 * for the ways a page asks for a file: <script src="...">,
 * <link href="...">, @import, url(...) and importScripts(...). An ordinary
 * link the visitor clicks (<a href="...">) is fine and is not counted.
 *
 * They cannot see an address put together while the page runs. Turnstile, the
 * "are you human?" check of /requerimento (Baja\Util\Turnstile), is one: its
 * address is a constant, and it is only on that page when it has a key.
 */
final class ExternalFilesTest extends TestCase
{
    /** The folders with pages, and src/, which prints their top and bottom. */
    private const FOLDERS = ['certificado', 'default', 'fila', 'juiz', 'resultados', 'src'];

    /**
     * What still comes from another server: file => the servers it uses.
     * Before adding a line here, try to keep a copy of the file instead.
     */
    private const STILL_EXTERNAL = [
        // The font of the tournament bracket, resultados/torneio.php.
        'default/css/tournament.less' => ['fonts.googleapis.com'],
        // Push notifications. OneSignal is the service that sends them, and
        // it only works with its own script.
        'resultados/OneSignalSDKWorker.js' => ['cdn.onesignal.com'],
        // OneSignal again, and "less", which turns tournament.less into
        // normal CSS in the visitor's browser.
        'src/Baja/Site/Template.php' => ['cdn.jsdelivr.net', 'cdn.onesignal.com'],
    ];

    /** Every script, style and page of ours: path from baja-php/ => its text. */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 3);
        $sources = [];
        foreach (self::FOLDERS as $folder) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                // cache/ holds what the site itself wrote while running.
                if (preg_match('/\.(php|html|js|css|less)$/', $path) && !str_contains($path, '/cache/')) {
                    $sources[$path] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        return $sources;
    }

    /** The other servers a piece of source code fetches files from, in ABC order. */
    private static function externalServers(string $source): array
    {
        // Between these two marks is code only Internet Explorer 9 and older
        // read. To every other browser it is a comment, and fetches nothing.
        $source = (string) preg_replace('/<!--\[if IE\]>.*?<!\[endif\]-->/s', '', $source);

        $address = '(?:https?:)?\/\/([a-z0-9.-]+)';
        $ways = [
            '/<(?:script|link|img|iframe|audio|video|source)\b[^>]*?\b(?:src|href)=["\']' . $address . '/i',
            '/@import\s+(?:url\()?["\']?' . $address . '/i',
            '/\burl\(["\']?' . $address . '/i',
            '/\bimportScripts\(["\']' . $address . '/i',
        ];
        $servers = [];
        foreach ($ways as $way) {
            preg_match_all($way, $source, $found);
            $servers = array_merge($servers, $found[1]);
        }
        $servers = array_values(array_unique($servers));
        sort($servers);
        return $servers;
    }

    /** Google Analytics is gone, and no page may bring it back by copy and paste. */
    public function testNoPageHasGoogleAnalytics(): void
    {
        $with = [];
        foreach (self::sources() as $path => $source) {
            if (preg_match('/googletagmanager|google-analytics|\bgtag\(/i', $source)) {
                $with[] = $path;
            }
        }
        $this->assertSame([], $with, 'These files still have Google Analytics.');
    }

    /**
     * The list above is exactly what is left. The test fails when a page
     * starts using another server, and also when a line of the list is no
     * longer needed, so that the list stays true.
     */
    public function testOnlyTheKnownFilesComeFromOtherServers(): void
    {
        $found = [];
        foreach (self::sources() as $path => $source) {
            $servers = self::externalServers($source);
            if ($servers !== []) {
                $found[$path] = $servers;
            }
        }
        ksort($found);
        $this->assertSame(self::STILL_EXTERNAL, $found);
    }

    /**
     * Checks the search itself. If it were broken and found nothing, the test
     * above could not notice a new address.
     */
    public function testTheSearchSeesEveryWayAPageAsksForAFile(): void
    {
        $this->assertSame(['a.example'], self::externalServers('<script async src="https://a.example/x.js">'));
        $this->assertSame(['b.example'], self::externalServers('<link rel="stylesheet" href="//b.example/x.css">'));
        $this->assertSame(['c.example'], self::externalServers("@import 'https://c.example/font';"));
        $this->assertSame(['d.example'], self::externalServers('src: url(https://d.example/x.woff2)'));
        $this->assertSame(['e.example'], self::externalServers('importScripts("https://e.example/x.js");'));

        // A link to click, and a file of our own.
        $this->assertSame([], self::externalServers('<a href="https://f.example/">site</a>'));
        $this->assertSame([], self::externalServers('<script src="js/materialize.min.js"></script>'));
    }
}
