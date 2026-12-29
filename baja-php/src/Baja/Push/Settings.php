<?php
declare(strict_types=1);

namespace Baja\Push;

use Baja\Util\Env;

/**
 * What the .env says about phone notifications (docs/notificacoes.md).
 *
 *   PUSH_MODO                "real" sends. Anything else, nothing included, is
 *                            "captura": messages are kept and shown, not sent.
 *   PUSH_VAPID_PUBLIC_KEY    the pair our server proves who it is with. Each
 *   PUSH_VAPID_PRIVATE_KEY   environment has its own. Only the worker has the
 *                            private one.
 *   PUSH_CONTACT             whom a push service may write to about our
 *                            messages: "mailto:..." or "https://..."
 */
final class Settings
{
    public const REAL = 'real';
    public const CAPTURE = 'captura';

    /**
     * The public half of the pair in .env.example, whose private key is the
     * number 1. Good for tests; anybody could send as us with it.
     */
    public const FAKE_PUBLIC_KEY = 'BGsX0fLhLEJH-Lzm5WOkQPJ3A32BLeszoPShOUXYmMKWT-NC4v4af5uO5-tKfA-eFivOM1drMV7Oy7ZAaDe_UfU';

    private ?bool $keysMatch = null;

    public function __construct(
        public readonly string $mode,
        /** Null when there is none that can be used. */
        public readonly ?string $publicKey,
        public readonly ?string $privateKey,
        public readonly ?string $contact,
        /** What PUSH_MODO says, when it is neither of the two words. */
        public readonly ?string $unknownMode = null,
    ) {
    }

    public static function fromEnv(): self
    {
        $written = (string) Env::get('PUSH_MODO', '');
        $public = (string) Env::get('PUSH_VAPID_PUBLIC_KEY', '');
        $private = (string) Env::get('PUSH_VAPID_PRIVATE_KEY', '');
        $contact = (string) Env::get('PUSH_CONTACT', '');
        $isUsable = preg_match('/^B[A-Za-z0-9_-]{86}$/D', $public) === 1
            && ($public !== self::FAKE_PUBLIC_KEY || Env::isDevelopment());
        return new self(
            $written === self::REAL ? self::REAL : self::CAPTURE,
            $isUsable ? $public : null,
            preg_match('/^[A-Za-z0-9_-]{43}$/D', $private) === 1 ? $private : null,
            preg_match('~^(mailto:[^\s@]+@[^\s@]+\.[^\s@]+|https://\S+)$~D', $contact) === 1 ? $contact : null,
            in_array($written, ['', self::REAL, self::CAPTURE], true) ? null : $written,
        );
    }

    public function isReal(): bool
    {
        return $this->mode === self::REAL;
    }

    /**
     * Names the pair, to be stored with each device. Staging's database is a
     * copy of production's: this is how its worker knows that a device in it
     * is not its own.
     */
    public function pair(): string
    {
        return $this->publicKey === null ? '' : substr(hash('sha256', $this->publicKey), 0, 16);
    }

    /** Whether the worker can send to anybody at all. */
    public function canSend(): bool
    {
        return $this->publicKey !== null && $this->privateKey !== null && $this->contact !== null && $this->keysMatch();
    }

    /** With keys of two pairs, push services would refuse every message. */
    private function keysMatch(): bool
    {
        return $this->keysMatch ??= self::publicKeyOf((string) $this->privateKey) === $this->publicKey;
    }

    private static function publicKeyOf(string $privateKey): ?string
    {
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => (string) base64_decode(strtr($privateKey, '-_', '+/'))]]);
        $point = $key === false ? null : (openssl_pkey_get_details($key)['ec'] ?? null);
        return $point === null ? null : rtrim(strtr(base64_encode(
            "\x04" . str_pad($point['x'], 32, "\0", STR_PAD_LEFT) . str_pad($point['y'], 32, "\0", STR_PAD_LEFT)
        ), '+/', '-_'), '=');
    }

    /** @return list<string> what is wrong, for the worker's log and its alarm */
    public function problems(): array
    {
        return array_keys(array_filter([
            "PUSH_MODO is \"{$this->unknownMode}\", which is neither \"real\" nor \"captura\": nothing is sent" => $this->unknownMode !== null,
            'PUSH_VAPID_PUBLIC_KEY is missing, malformed, or the fake one of .env.example' => $this->publicKey === null,
            'PUSH_VAPID_PRIVATE_KEY is missing or malformed' => $this->privateKey === null,
            'PUSH_VAPID_PUBLIC_KEY and PUSH_VAPID_PRIVATE_KEY are not of the same pair' => $this->publicKey !== null && $this->privateKey !== null && !$this->keysMatch(),
            'PUSH_CONTACT is missing, or is not "mailto:..." or "https://..."' => $this->contact === null,
        ]));
    }
}
