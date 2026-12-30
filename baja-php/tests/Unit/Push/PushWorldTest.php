<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Push;

use Baja\Tests\Push\Support\PushWorld;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The made-up push service of the notifications' tests starts, whatever else
 * runs on the machine.
 *
 * It needs a port of its own. Once, in CI, it did not answer: nobody noticed
 * when it started, and 26 tests failed one by one with an error about something
 * else. Here the port is taken on purpose.
 */
final class PushWorldTest extends TestCase
{
    /** @var list<resource> what keeps the ports taken, until the test ends */
    private array $taken = [];

    protected function tearDown(): void
    {
        array_map(fclose(...), $this->taken);
    }

    public function testWithItsPortTakenItUsesAnother(): void
    {
        $byAServer = $this->portOfAServer();
        $byAConnection = $this->portOfAConnection();
        $free = $this->freePort();

        $service = PushWorld::onOneOf([$byAServer, $byAConnection, $free]);
        try {
            $this->assertSame("http://127.0.0.1:$free", $service->url);
            $this->assertSame(0, $service->requests());
        } finally {
            $service->stop();
        }
    }

    public function testWithEveryPortTakenItSaysWhy(): void
    {
        $byAServer = $this->portOfAServer();
        $byAConnection = $this->portOfAConnection();

        try {
            PushWorld::onOneOf([$byAServer, $byAConnection]);
            $this->fail('it started on a taken port');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('push service (fake-push-service.php) did not start', $error->getMessage());
            $this->assertStringContainsString("port $byAServer: another program answers there", $error->getMessage());
            // The reason is PHP's own, word for word.
            $this->assertMatchesRegularExpression("/port $byAConnection: it ended by itself\\. .*Address (already )?in use/", $error->getMessage());
        }
    }

    /** A server that takes connections and never answers. */
    private function portOfAServer(): int
    {
        $this->taken[] = $server = stream_socket_server('tcp://127.0.0.1:0');
        return self::portOf($server);
    }

    /** The near end of a connection, as the tests' to MySQL. Nobody answers there, and it is taken all the same. */
    private function portOfAConnection(): int
    {
        $this->taken[] = $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->taken[] = $near = stream_socket_client('tcp://127.0.0.1:' . self::portOf($server));
        return self::portOf($near);
    }

    private function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = self::portOf($server);
        fclose($server);
        return $port;
    }

    /** @param resource $socket */
    private static function portOf($socket): int
    {
        return (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    }
}
