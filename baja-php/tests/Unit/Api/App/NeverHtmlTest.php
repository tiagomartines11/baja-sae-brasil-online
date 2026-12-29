<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Tests\Support\AppContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whatever an endpoint does, the app receives JSON.
 *
 * WHY THIS NEEDS A TEST
 *
 * Much of the older code was written for pages: when something is wrong it
 * prints a page and stops (`die`), or sends the browser to the login form. If
 * an endpoint calls such code, the app would get a web page where it expects
 * data, and could only say "something strange happened".
 *
 * So the test endpoints below misbehave on purpose, each in one of those
 * ways. They run behind a real, tiny web server (the one built into PHP),
 * because stopping the program is something that cannot be tried inside the
 * test itself: it would stop the test.
 */
final class NeverHtmlTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    /** The test endpoint "file-later" makes this file once its answer was sent. */
    private static string $workDone = '';

    public static function setUpBeforeClass(): void
    {
        // Port 0: the system picks a free one. Let it go and use that.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$workDone = sys_get_temp_dir() . '/app-test-work-' . getmypid();
        putenv('APP_TEST_WORK_DONE=' . self::$workDone);
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-S', '127.0.0.1:' . self::$port, dirname(__DIR__, 3) . '/Support/app-api-server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', self::$port) === false; $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        putenv('APP_TEST_WORK_DONE');
        @unlink(self::$workDone);
    }

    /** @return array{int, string, string} status, headers in lower case, body */
    private function get(string $path): array
    {
        $body = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, stream_context_create([
            'http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10],
        ]));
        $this->assertIsString($body, 'the test server did not answer');
        preg_match('/ (\d{3})/', $http_response_header[0], $m);
        return [(int) $m[1], strtolower(implode("\n", $http_response_header)), $body];
    }

    #[DataProvider('misbehaviours')]
    public function testAMisbehavingEndpointStillAnswersJson(string $endpoint): void
    {
        [$status, $headers, $body] = $this->get("/api/app/test/$endpoint");
        $this->assertSame(500, $status);
        $this->assertStringContainsString('content-type: application/json', $headers);
        $this->assertStringContainsString('cache-control: private, no-store', $headers);
        $this->assertStringNotContainsString('location:', $headers);
        AppContract::assertError($body);
        $this->assertStringNotContainsString('<', $body);
    }

    /** @return array<string, array{string}> */
    public static function misbehaviours(): array
    {
        return [
            'prints a page and stops' => ['dies'],
            'sends the browser elsewhere' => ['redirects'],
            'throws an exception' => ['throws'],
            'hits an error PHP cannot recover from' => ['fatal'],
            'uses the older pages\' login check' => ['old-login-check'],
            'uses the older pages\' permission check' => ['old-permission-check'],
        ];
    }

    /** A stray warning or echo is dropped, and the answer goes out whole. */
    public function testSomethingPrintedByAccidentIsDropped(): void
    {
        [$status, , $body] = $this->get('/api/app/test/prints');
        $this->assertSame([200, '{"ok":true}'], [$status, $body]);
    }

    /** A personal answer must never be kept by a cache on the way: it could be shown to someone else. */
    public function testAGoodAnswerIsNeverKept(): void
    {
        [$status, $headers] = $this->get('/api/app/test/me');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('cache-control: private, no-store', $headers);
    }

    /**
     * The other way around: a file (a person's photo) that a handler gives on
     * purpose goes out as it is, byte by byte and with its own headers. The
     * work it left for later is done too, and leaves no trace in the file.
     */
    public function testAFileGoesOutWholeAndItsWorkIsDoneAfterwards(): void
    {
        [$status, $headers, $body] = $this->get('/api/app/test/file-later');
        $this->assertSame([200, 'the bytes'], [$status, $body]);
        $this->assertStringContainsString('content-type: image/webp', $headers);
        $this->assertStringContainsString('cache-control: private, max-age=300', $headers);
        for ($i = 0; $i < 100 && !file_exists(self::$workDone); $i++) {
            usleep(20_000);
            clearstatcache();
        }
        $this->assertFileExists(self::$workDone, 'the work left for after the answer was never done');
    }
}
