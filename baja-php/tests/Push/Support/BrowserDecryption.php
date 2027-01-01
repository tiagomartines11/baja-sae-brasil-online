<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Support;

use RuntimeException;

/**
 * Opens an encrypted message as a browser does, and is as strict.
 *
 * FOR SOMEONE NEW TO THIS
 *
 * A browser that gets a message it cannot open says nothing: no notification
 * appears, and the push service had already answered "201, taken". So a
 * mistake in our encryption is seen by nobody, except here.
 *
 * It is written from the standards, and uses nothing of the library that
 * encrypts our messages (minishlink/web-push), or both could be wrong in the
 * same way:
 *
 *   - RFC 8188, how the encrypted bytes are laid out ("aes128gcm");
 *   - RFC 8291, which keys a push message is encrypted with.
 *
 * The message, byte by byte:
 *
 *     salt (16) | record size (4) | key length (1) | sender's key (65) | encrypted text | seal (16)
 *
 * and the text, once decrypted:
 *
 *     what we wrote | 0x02 | zeros, any number of them, also none
 *
 * 0x02 means "this is the last record". Without it a browser cannot tell
 * where the text ends, and throws the message away.
 */
final class BrowserDecryption
{
    /** What every push service must take, all included (RFC 8291, section 4). */
    private const LONGEST_MESSAGE = 4096;

    /**
     * @param string $message the body of the request to the push service
     * @param string $private the browser's private key, 32 bytes
     * @param string $auth the browser's other secret, 16 bytes
     * @return string what we wrote
     * @throws RuntimeException when a browser would throw the message away, with the reason
     */
    public static function open(string $message, string $private, string $auth): string
    {
        if (strlen($message) > self::LONGEST_MESSAGE) {
            throw new RuntimeException('too long: ' . strlen($message) . ' bytes');
        }
        if (strlen($message) < 86 + 18) {
            throw new RuntimeException('too short to be a message');
        }
        $salt = substr($message, 0, 16);
        $recordSize = unpack('N', $message, 16)[1];
        $senderKey = substr($message, 21, 65);
        $record = substr($message, 86);
        if (ord($message[20]) !== 65 || $senderKey[0] !== "\x04") {
            throw new RuntimeException("the sender's key is not a P-256 key");
        }
        // A push message is one record, never more (RFC 8291, section 4).
        if ($recordSize < 18 || strlen($record) > $recordSize) {
            throw new RuntimeException('it does not fit in one record');
        }

        $own = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => $private]]);
        $ec = openssl_pkey_get_details($own)['ec'];
        $ownKey = "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $shared = str_pad((string) openssl_pkey_derive(self::publicKey($senderKey), $own), 32, "\0", STR_PAD_LEFT);
        $secret = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $ownKey . $senderKey, $auth);
        $key = hash_hkdf('sha256', $secret, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $secret, 12, "Content-Encoding: nonce\0", $salt);
        $text = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($record, -16));
        if ($text === false) {
            throw new RuntimeException('this device cannot read it');
        }

        // The last byte that is not zero must be the 0x02.
        $text = rtrim($text, "\0");
        if (!str_ends_with($text, "\x02")) {
            throw new RuntimeException('the text does not end with 0x02: a browser throws it away');
        }
        return substr($text, 0, -1);
    }

    /** A P-256 public key of 65 bytes, for OpenSSL. */
    public static function publicKey(string $point): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point), 64, "\n")
            . '-----END PUBLIC KEY-----'
        ) ?: throw new RuntimeException('not a P-256 key');
    }
}
