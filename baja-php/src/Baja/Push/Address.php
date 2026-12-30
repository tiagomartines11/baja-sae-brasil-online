<?php
declare(strict_types=1);

namespace Baja\Push;

use Baja\Util\Env;

/**
 * Where a device receives messages: an address at its browser's push service.
 *
 * It comes from the visitor, and our server will send requests to it. So only
 * the four known services are accepted: otherwise anybody could make our
 * server call any machine, those of its own network included. It is checked
 * when it is stored and again before each message, and redirects are never
 * followed (Delivery).
 */
final class Address
{
    public const MAX_LENGTH = 1000;

    /**
     * service => its host, or, starting with a dot, how its hosts end.
     *
     * Google and Mozilla have one host each. Apple and Microsoft ask senders
     * to accept any name under theirs, and say that it may change:
     * https://developer.apple.com/documentation/usernotifications/sending-web-push-notifications-in-web-apps-and-browsers
     * https://learn.microsoft.com/en-us/windows/apps/develop/notifications/push-notifications/request-create-save-notification-channel
     */
    private const HOSTS = [
        'google' => ['fcm.googleapis.com'],
        // https://mozilla-services.github.io/autopush-rs/http.html
        'mozilla' => ['updates.push.services.mozilla.com'],
        'apple' => ['.push.apple.com'],
        'microsoft' => ['.notify.windows.com'],
    ];

    /** The tests' own push service. It exists only where ENV=dev. */
    public const FAKE = 'teste';

    /** The push service this address belongs to, or null when it is refused. */
    public static function service(string $address): ?string
    {
        if (strlen($address) > self::MAX_LENGTH) {
            return null;
        }
        $fake = (string) Env::get('PUSH_FAKE_SERVICE', '');
        if ($fake !== '' && Env::isDevelopment() && preg_match('~^' . preg_quote($fake, '~') . '/[A-Za-z0-9/_-]+$~D', $address) === 1) {
            return self::FAKE;
        }
        // Strict on purpose: no user name, no other port, nothing two
        // programs could read differently.
        if (preg_match('~^https://([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?::443)?/[A-Za-z0-9._\~:/?&=%+,;!*()\'$-]+$~D', $address, $parts) !== 1) {
            return null;
        }
        foreach (self::HOSTS as $service => $hosts) {
            foreach ($hosts as $host) {
                if ($host[0] === '.' ? str_ends_with($parts[1], $host) : $parts[1] === $host) {
                    return $service;
                }
            }
        }
        return null;
    }

    /** The machine it is at, port included: "web.push.apple.com". Outbox::HOST is the same, in SQL. */
    public static function host(string $address): string
    {
        return explode('/', $address, 4)[2] ?? '';
    }

    /** What finds the device in the database. */
    public static function hash(string $address): string
    {
        return hash('sha256', $address, true);
    }

    /** A text from another program, fit for our log: without any address in it. */
    public static function hide(string $text): string
    {
        // Also as JSON writes it (https:\/\/), and the long secret part alone.
        return mb_substr((string) preg_replace(['~https?:[\\\\/]+\S+~i', '~[\w%:.=-]{40,}~'], '[endereço]', $text), 0, 300);
    }
}
