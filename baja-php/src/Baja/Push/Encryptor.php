<?php
declare(strict_types=1);

namespace Baja\Push;

use Minishlink\WebPush\ContentEncoding;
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
 */
final class Encryptor extends WebPush
{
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
        // Padding hides a message's length from the push service. Ours are
        // public scores, and it would be 3 KB for each.
        $encryptor->setAutomaticPadding(false);
        return $encryptor;
    }

    /** @param array<string, mixed> $row from Outbox::claim() */
    public function request(array $row, int $nowMs): RequestInterface
    {
        $payload = json_encode(
            ['id' => (int) $row['mensagem_id'], 'title' => $row['titulo'], 'text' => $row['texto'], 'link' => $row['link']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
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
