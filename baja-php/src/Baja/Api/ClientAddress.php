<?php
declare(strict_types=1);

namespace Baja\Api;

/**
 * The name under which an internet address is counted.
 *
 * An IPv4 address is one line, so it counts as it is. With IPv6 a line gets a
 * whole block, and the devices on it take a new address whenever they like.
 * The smallest block given out is a /64 (the first half of the address), so
 * that half is what counts.
 */
final class ClientAddress
{
    public static function toCount(string $address): string
    {
        $bytes = @inet_pton($address);
        if ($bytes === false || strlen($bytes) !== 16) {
            return $address;
        }
        // An IPv4 address written as IPv6 (::ffff:192.0.2.1) is still one line.
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($bytes, 12));
        }
        return inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
