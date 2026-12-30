<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Push;

use Baja\Push\Address;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which addresses our server agrees to send to.
 *
 * WHY IT MATTERS: the address comes from the visitor's browser, and nobody
 * logs in. If any address were accepted, anybody could make our server call
 * machines only it can reach, such as the database's.
 */
final class AddressTest extends TestCase
{
    private const NAMES = ['PUSH_FAKE_SERVICE', 'ENV'];
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->before[$name] = [getenv($name), $_ENV[$name] ?? null];
            unset($_ENV[$name]);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => [$value, $inEnv]) {
            putenv($value === false ? $name : "$name=$value");
            if ($inEnv !== null) {
                $_ENV[$name] = $inEnv;
            }
        }
    }

    public static function known(): array
    {
        return [
            ['google', 'https://fcm.googleapis.com/fcm/send/abc:APA91b_-x'],
            ['mozilla', 'https://updates.push.services.mozilla.com/wpush/v2/gAAA=='],
            ['apple', 'https://web.push.apple.com/QAbc-_'],
            ['microsoft', 'https://wns2-par02p.notify.windows.com/w/?token=BQYAAA%2f%2b'],
            ['google', 'https://fcm.googleapis.com:443/fcm/send/abc'],
        ];
    }

    #[DataProvider('known')]
    public function testTheKnownServices(string $service, string $address): void
    {
        $this->assertSame($service, Address::service($address));
    }

    public static function strange(): array
    {
        return array_map(static fn(string $address): array => [$address], [
            'http://fcm.googleapis.com/fcm/send/abc',             // not encrypted
            'https://fcm.googleapis.com:8443/fcm/send/abc',       // another port
            'https://fcm.googleapis.com.stranger.invalid/a',      // only begins like it
            'https://evil-push.apple.com.stranger.invalid/a',
            'https://xpush.apple.com/a',                          // only ends like it
            'https://other.fcm.googleapis.com/a',                 // Google has one host
            'https://other.push.services.mozilla.com/a',          // and Mozilla too
            'https://push.services.mozilla.com/a',
            'https://user@fcm.googleapis.com/a',
            'https://fcm.googleapis.com@stranger.invalid/a',
            'https://stranger.invalid/#fcm.googleapis.com',
            'https://stranger.invalid\\@fcm.googleapis.com/a',
            "https://fcm.googleapis.com/a\r\nHost: x",
            "https://fcm.googleapis.com/a\n",
            'https://FCM.googleapis.com/a',                       // browsers write it in small letters
            'https://127.0.0.1/a',
            'https://[::1]/a',
            'https://mysql/a',
            'file:///etc/passwd',
            'https://fcm.googleapis.com/' . str_repeat('a', 1000),
            '',
        ]);
    }

    #[DataProvider('strange')]
    public function testEverythingElse(string $address): void
    {
        $this->assertNull(Address::service($address));
    }

    /** Apple and Microsoft ask us to accept any name under theirs. */
    public function testAnyMachineOfAppleAndMicrosoft(): void
    {
        $this->assertSame('apple', Address::service('https://another-1.push.apple.com/Qa'));
        $this->assertSame('microsoft', Address::service('https://db5.other.notify.windows.com/w/?token=a'));
    }

    /** Each machine is counted by itself when it fails (Delivery). */
    public function testTheHost(): void
    {
        $this->assertSame('web.push.apple.com', Address::host('https://web.push.apple.com/Qa/b'));
        $this->assertSame('push-teste:8099', Address::host('http://push-teste:8099/send/ok/1'));
        $this->assertSame('', Address::host('nothing'));
    }

    /** The tests' push service is accepted in development only, and only itself. */
    public function testTheTestsOwnService(): void
    {
        putenv('PUSH_FAKE_SERVICE=http://push-teste:8099');
        $this->assertNull(Address::service('http://push-teste:8099/send/ok/1'), 'ENV says nothing: production');
        putenv('ENV=dev');
        $this->assertSame('teste', Address::service('http://push-teste:8099/send/ok/1'));
        $this->assertNull(Address::service('http://push-teste:80990/send/ok/1'));
        $this->assertNull(Address::service('http://mysql:3306/'));
    }

    /** What goes to our log never has an address in it, however it is written. */
    public function testAddressesAreHiddenInTheLog(): void
    {
        $secret = 'APA91bHPRgkF3JUikC4ENAHEeMrd41Zxv3hVZjC9KtT8OvPVGJ';
        foreach (["cURL error 28 for https://fcm.googleapis.com/fcm/send/$secret (see x)", json_encode(['to' => "https://fcm.googleapis.com/$secret"]), "unknown token $secret"] as $text) {
            $this->assertStringNotContainsString('APA91b', Address::hide($text));
        }
        $this->assertSame('Connection refused', Address::hide('Connection refused'));
    }
}
