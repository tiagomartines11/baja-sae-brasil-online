<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Push;

use Baja\Push\Encryptor;
use Baja\Push\Kind;
use Baja\Tests\Push\Support\BrowserDecryption;
use Baja\Tests\Push\Support\PushWorld;
use GuzzleHttp\Client;
use LengthException;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Encryption;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every message we encrypt can be opened by a browser.
 *
 * It matters to test this alone: a push service cannot read a message, so it
 * answers "201, taken" also to one that no browser can open, and the browser
 * throws it away in silence. Nothing in our database or log would show it.
 *
 * The messages are opened by BrowserDecryption, which is written from the
 * standards and shares nothing with the library that encrypts.
 */
final class EncryptorTest extends TestCase
{
    private const NOW = 1_800_000_000_000;
    private const DEVICES = 300;

    /**
     * SITUATION: 300 devices, each with random keys, and a message of random
     * length for each.
     * EXPECTED: each one opens its own and reads exactly what was written.
     */
    public function testEachDeviceOpensItsMessage(): void
    {
        $encryptor = Encryptor::with(PushWorld::settings());
        for ($i = 1; $i <= self::DEVICES; $i++) {
            $device = self::device();
            $row = self::row($device, self::randomText(random_int(1, 120)), self::randomText(random_int(1, 400)), ['mensagem_id' => $i]);
            $body = (string) $encryptor->request($row, self::NOW)->getBody();
            $this->assertSame(
                ['id' => $i, 'title' => $row['titulo'], 'text' => $row['texto'], 'link' => $row['link']],
                json_decode(BrowserDecryption::open($body, $device['private'], $device['auth']), true, flags: JSON_THROW_ON_ERROR),
                "device $i: " . json_encode(array_map(base64_encode(...), $device)),
            );
        }
    }

    /** The made-up push service, which the other tests rely on, takes it too. */
    public function testThePushServiceOfTheTestsTakesIt(): void
    {
        $service = PushWorld::onOneOf(array_map(static fn(): int => random_int(20_000, 32_000), range(1, 10)));
        try {
            $browser = $service->browser();
            $row = ['endereco' => $browser['address'], 'p256dh' => $browser['p256dh'], 'auth' => $browser['auth']] + self::row(self::device(), 'Título', 'Texto');
            $request = Encryptor::with(PushWorld::settings())->request($row, self::NOW);
            $this->assertSame(201, (new Client(['http_errors' => false]))->send($request)->getStatusCode());
            $this->assertSame('Título', $service->received($browser['id'])[0]['title']);

            // The same message without the 0x02 at its end: a browser would
            // throw it away, so the service of the tests must refuse it.
            $without = $request->withBody(\GuzzleHttp\Psr7\Utils::streamFor(self::encryptedAsItIs('{"title":"T"}', $browser['p256dh'], $browser['auth'])));
            $this->assertSame(400, (new Client(['http_errors' => false]))->send($without->withoutHeader('Content-Length'))->getStatusCode());
            $this->assertStringContainsString('0x02', $service->received($browser['id'])[1]['refused']);
        } finally {
            $service->stop();
        }
    }

    /** What the push service is told about the message, outside of it. */
    public function testTheHeaders(): void
    {
        $row = self::row(self::device(), 'T', 'T', ['tipo' => Kind::QUEUE->value, 'vale_ate' => self::NOW + 90_500]);
        $request = Encryptor::with(PushWorld::settings())->request($row, self::NOW);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
        $this->assertSame('90', $request->getHeaderLine('TTL'));
        $this->assertSame(Kind::QUEUE->urgency(), $request->getHeaderLine('Urgency'));
        $this->assertSame((string) $request->getBody()->getSize(), $request->getHeaderLine('Content-Length'));
        $this->assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
    }

    /**
     * SITUATION: the longest title, text and link there may be (push_mensagem),
     * made of what takes the most room: emojis take 4 bytes each, and a quote
     * in the link becomes two characters in JSON.
     * EXPECTED: it fits, and is read whole.
     */
    public function testTheLongestMessageFits(): void
    {
        $device = self::device();
        $row = self::row($device, str_repeat('🏁', 120), str_repeat('🏁', 400), ['mensagem_id' => PHP_INT_MAX, 'link' => str_repeat('"', 500)]);
        $body = (string) Encryptor::with(PushWorld::settings())->request($row, self::NOW)->getBody();
        $message = json_decode(BrowserDecryption::open($body, $device['private'], $device['auth']), true);
        $this->assertSame([PHP_INT_MAX, $row['titulo'], $row['texto'], $row['link']], array_values($message));
    }

    /** One byte more than every push service must take: refused here, and the error says why. */
    public function testAMessageThatIsTooLongIsRefused(): void
    {
        $encryptor = Encryptor::with(PushWorld::settings());
        $device = self::device();
        $around = strlen('{"id":1,"title":"T","text":"","link":"/"}');
        $longest = self::row($device, 'T', str_repeat('a', 3993 - $around), ['link' => '/']);

        $body = (string) $encryptor->request($longest, self::NOW)->getBody();
        $this->assertSame(4096, strlen($body));
        $this->assertSame(3993, strlen(BrowserDecryption::open($body, $device['private'], $device['auth'])));

        $this->expectException(LengthException::class);
        $this->expectExceptionMessage('too long: 3994 bytes, and the most is 3993');
        $encryptor->request(['texto' => $longest['texto'] . 'a'] + $longest, self::NOW);
    }

    /**
     * Who checks the checker? The example of RFC 8291 itself (section 5 and
     * appendix A): its keys are public, and made for this.
     */
    public function testTheExampleOfTheStandardIsOpened(): void
    {
        $bytes = static fn(string $text): string => base64_decode(strtr($text, '-_', '+/'));
        $this->assertSame('When I grow up, I want to be a watermelon', BrowserDecryption::open(
            $bytes('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN'),
            $bytes('q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94'),
            $bytes('BTBZMqHH6r4Tts7J_aSIgg'),
        ));
    }

    /** And it refuses what a browser refuses. */
    public function testWhatABrowserThrowsAwayIsNotOpened(): void
    {
        $device = self::device();
        $open = static fn(string $text): string => BrowserDecryption::open(
            self::encryptedAsItIs($text, self::base64url($device['public']), self::base64url($device['auth'])),
            $device['private'],
            $device['auth'],
        );
        $this->assertSame('texto', $open("texto\x02"));
        $this->assertSame('texto', $open("texto\x02\0\0\0"));
        $this->assertSame("texto\x02", $open("texto\x02\x02"), 'only the last one is the end');
        // No end; zeros and no end; "there is another record"; something after the end.
        foreach (['texto', "texto\0\0", "texto\x01", "texto\x02\0a"] as $wrong) {
            try {
                $open($wrong);
                $this->fail('opened: ' . json_encode($wrong));
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('does not end with 0x02', $error->getMessage());
            }
        }
    }

    /** These bytes, encrypted as they are: nothing is added at the end. */
    private static function encryptedAsItIs(string $text, string $p256dh, string $auth): string
    {
        $sealed = Encryption::encrypt($text, $p256dh, $auth, ContentEncoding::aes128gcm);
        return Encryption::getContentCodingHeader($sealed['salt'], $sealed['localPublicKey'], ContentEncoding::aes128gcm) . $sealed['cipherText'];
    }

    /** @return array{private: string, public: string, auth: string} the keys of a new browser, in bytes */
    private static function device(): array
    {
        $ec = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']))['ec'];
        // A number that begins with zeros comes shorter from OpenSSL.
        [$x, $y, $d] = array_map(static fn(string $number): string => str_pad($number, 32, "\0", STR_PAD_LEFT), [$ec['x'], $ec['y'], $ec['d']]);
        return ['private' => $d, 'public' => "\x04$x$y", 'auth' => random_bytes(16)];
    }

    /**
     * As Outbox::claim() gives it.
     *
     * @param array{private: string, public: string, auth: string} $device
     * @param array<string, mixed> $other
     * @return array<string, mixed>
     */
    private static function row(array $device, string $title, string $text, array $other = []): array
    {
        return $other + [
            'mensagem_id' => 1,
            'titulo' => $title,
            'texto' => $text,
            'link' => 'https://app.example.com/resultados?evt=96BR&equipe=7',
            'tipo' => Kind::GENERAL->value,
            'vale_ate' => self::NOW + 60_000,
            'endereco' => 'https://push.example.com/a-made-up-device',
            'p256dh' => self::base64url($device['public']),
            'auth' => self::base64url($device['auth']),
        ];
    }

    /** Letters, accents, quotes, line breaks and emojis. */
    private static function randomText(int $length): string
    {
        $characters = ['a', 'Z', '7', ' ', 'ç', 'ã', '"', '\\', "\n", "\u{2028}", '–', '🏁'];
        return implode('', array_map(static fn(): string => $characters[array_rand($characters)], range(1, $length)));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
