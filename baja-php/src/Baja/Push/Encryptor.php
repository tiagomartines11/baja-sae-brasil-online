<?php
declare(strict_types=1);

namespace Baja\Push;

use LengthException;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\Notification;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Message\RequestInterface;

/**
 * Turns a message into the encrypted, signed request a push service accepts.
 *
 * The library does all of it, but only offers to send the requests itself,
 * one whole batch at a time. We send them (Delivery), so that a slow push
 * service never holds up the next message.
 *
 * So we call the library's prepare() directly, and not queueNotification(),
 * which comes before it on the usual path. What that one does, request() must
 * do: refuse a message that is too long, and mark where the text ends.
 */
final class Encryptor extends WebPush
{
    /**
     * The longest text, in bytes. Push services must take 4096 for the whole
     * request (RFC 8291, section 4), and the encryption adds 103. The library
     * allows 4078, because it counts only 17 of those 103.
     */
    private const LONGEST = 3993;

    public static function with(Settings $settings): self
    {
        $encryptor = new self(
            ['VAPID' => ['subject' => $settings->contact, 'publicKey' => $settings->publicKey, 'privateKey' => $settings->privateKey]],
            client: new \GuzzleHttp\Client(),
            requestFactory: new \GuzzleHttp\Psr7\HttpFactory(),
            streamFactory: new \GuzzleHttp\Psr7\HttpFactory(),
            // Without one, the library complains aloud that GMP is not installed.
            logger: new \Psr\Log\NullLogger(),
        );
        // The signature is the same for every message to one service, and
        // lasts 12 hours. A process of the worker lives 15 minutes.
        $encryptor->setReuseVAPIDHeaders(true);
        return $encryptor;
    }

    /**
     * @param array<string, mixed> $row from Outbox::claim()
     * @throws LengthException when it is too long for a push service
     */
    public function request(array $row, int $nowMs): RequestInterface
    {
        $payload = json_encode(
            ['id' => (int) $row['mensagem_id'], 'title' => $row['titulo'], 'text' => $row['texto'], 'link' => $row['link']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        // The longest title, text and link give about 3,100: see EncryptorTest.
        if (strlen($payload) > self::LONGEST) {
            throw new LengthException('the message is too long: ' . strlen($payload) . ' bytes, and the most is ' . self::LONGEST);
        }
        // Adds the byte 0x02, which tells the browser where the text ends (RFC
        // 8188). Without it the push service still answers 201, and the
        // browser throws the message away in silence.
        // 0: no zeros after it. They would hide the message's length from the
        // push service, but ours are public scores, and it would be 3 KB for each.
        $payload = Encryption::padPayload($payload, 0, ContentEncoding::aes128gcm);
        return $this->prepare([new Notification(
            new Subscription((string) $row['endereco'], (string) $row['p256dh'], (string) $row['auth'], ContentEncoding::aes128gcm),
            $payload,
            [
                // A phone without signal gets it later, but not too late.
                'TTL' => max(0, intdiv((int) $row['vale_ate'] - $nowMs, 1000)),
                'urgency' => Kind::from((string) $row['tipo'])->urgency(),
            ],
            [],
        )])[0];
    }
}
