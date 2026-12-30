<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api;

use Baja\Api\ClientAddress;
use Baja\Api\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whose requests are counted together, by internet address. */
final class ClientAddressTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testAnAddressIsCountedByItsLine(string $address, string $counted): void
    {
        $this->assertSame($counted, ClientAddress::toCount($address));
        $this->assertSame($counted, RateLimiter::clientIdentifier(['REMOTE_ADDR' => $address]));
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'IPv4, as it is' => ['192.0.2.1', '192.0.2.1'],
            'IPv6' => ['2001:db8:1:2::1', '2001:db8:1:2::/64'],
            'another device on the same line' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '2001:db8:1:2::/64'],
            'the line next door' => ['2001:db8:1:3::1', '2001:db8:1:3::/64'],
            'IPv4 written as IPv6' => ['::ffff:192.0.2.1', '192.0.2.1'],
            'no address' => ['unknown', 'unknown'],
        ];
    }
}
