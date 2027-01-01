<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\ApiError;
use Baja\Api\App\BodySize;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Endpoints;
use Baja\EventLinks\Link;
use Baja\EventLinks\LinkList;
use Baja\Tests\Support\AppTestEndpoints;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * How big a request that saves may be: small by default, larger only where the
 * page really sends more. No real save may ever be refused for its size.
 */
final class BodySizeTest extends AppApiTestCase
{
    private const HR = '/api/app/manage/volunteers';

    /** Up to the limit it saves. One character more, and it is refused without being read. */
    public function testTheLimitIsExact(): void
    {
        $body = static fn(int $size): string => '{"value":"' . str_repeat('a', $size - 12) . '"}';
        $this->assertSame(200, $this->save(body: $body(BodySize::NORMAL))->status);
        AppTestEndpoints::$saved = 0;
        $this->assertRefused(413, 'too_large', $this->save(body: $body(BodySize::NORMAL + 1)));
        // Not even JSON: the size is what it is refused for.
        $this->assertRefused(413, 'too_large', $this->save(body: str_repeat('x', BodySize::NORMAL + 1)));
    }

    /** Whoever saves without a login may send little: a phone's address, an answer to an e-mail. */
    public function testWithoutALoginTheLimitIsTheSmallOne(): void
    {
        $addresses = [];
        foreach (Endpoints::all() as $endpoint) {
            if ($endpoint->saves() && $endpoint->withoutLogin) {
                $addresses[] = $endpoint->path;
                $this->assertSame(BodySize::NORMAL, BodySize::mostFor($endpoint->path), $endpoint->path);
            }
        }
        $this->assertContains('/api/app/notifications/device/save', $addresses);
        $this->assertRefused(413, 'too_large', $this->call('POST', '/api/app/test/save-without-login', null, [
            'HTTP_ORIGIN' => self::APP,
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'CONTENT_TYPE' => 'application/json',
        ], str_repeat('x', BodySize::NORMAL + 1)));
    }

    /** An address written wrong in the list would leave its endpoint with the small limit. */
    public function testEveryAddressOfTheListIsOneThatSaves(): void
    {
        $saving = array_map(static fn(Endpoint $e): string => $e->path, array_filter(Endpoints::all(), static fn(Endpoint $e): bool => $e->saves()));
        $this->assertSame([], array_values(array_diff(array_keys(BodySize::LARGER), $saving)));
    }

    /** The most that each handler accepts, as the page sends it, with room to spare. */
    #[DataProvider('theBiggest')]
    public function testTheBiggestRealSaveFits(string $path, mixed $body): void
    {
        $sent = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->assertLessThan(BodySize::mostFor($path), strlen($sent));
        BodySize::check($path, $sent); // Nor does it have too many fields.
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function theBiggest(): iterable
    {
        $mark = str_repeat('f', 64);
        $note = str_repeat('ç', 500);
        $each = static fn(int $many, \Closure $one): array => array_map($one, range(1_000_001, 1_000_000 + $many));

        // 300 thousand characters, a third of them quotes and line ends.
        yield 'a config' => ['/api/app/config/prova', ['action' => 'save', 'text' => str_repeat("\"ab\"\ncd", 37_500), 'reason' => $note]];
        // As in the page's readPhoto.ts (MOST_BYTES). Inside JSON a file is text, a third longer.
        yield 'a photo of 700 thousand bytes' => ['/api/app/profile/photo', ['photo' => base64_encode(str_repeat("\xFF\xD8\x00\x01", 175_000)), 'privacy_id' => 1_000_000]];
        yield 'the same photo, sent by HR with a reason' => [self::HR . '/registration/change-photo', ['id' => 1_000_000, 'photo' => str_repeat('f', 32), 'picture' => base64_encode(str_repeat("\xFF\xD8\x00\x01", 175_000)), 'reason' => $note]];
        yield 'an event with 100 links' => ['/api/app/event/links', ['version' => $mark, 'links' => $each(LinkList::MOST_LINKS, static fn(): array
            => ['section' => 'documents', 'name' => str_repeat('ç', Link::LONGEST_NAME), 'address' => str_repeat('ç', Link::LONGEST_ADDRESS), 'visible' => true])]];
        yield 'a score sheet with 200 fields' => ['/api/app/scores', ['values' => array_fill_keys($each(200, static fn(int $i): string => "CAMPO_$i"), $note)]];
        yield 'a form with 20 of the longest answers' => ['/api/app/volunteer/signup', ['answers' => array_fill_keys($each(20, static fn(int $i): string => "pergunta_$i"), str_repeat('ç', 5000))]];
        yield 'a text of 60 thousand characters' => [self::HR . '/setup/text', ['body' => str_repeat("linha\n", 10_000)]];
        yield 'an e-mail of 60 thousand characters' => [self::HR . '/setup/email', ['body' => str_repeat("linha\n", 10_000)]];
        yield 'telling a thousand people' => [self::HR . '/round/allocation/tell', ['message' => $note, 'people' => $each(1000, static fn(int $id): array => ['id' => $id, 'mark' => $mark])]];
        yield 'moving a thousand people' => [self::HR . '/round/allocation/change', ['reason' => $note, 'mark' => $mark, 'change' => ['people' => $each(1000, static fn(int $id): int => $id)]]];
        yield 'copying a thousand lines' => [self::HR . '/round/demand/copy', ['lines' => $each(1000, static fn(int $id): int => $id), 'days' => ['2099-03-18']]];
        yield 'deciding about 200 people' => [self::HR . '/round/selection/decide', ['reason' => $note, 'people' => $each(200, static fn(int $id): array => ['id' => $id, 'mark' => $mark])]];
        yield 'the attendance of a thousand people' => [self::HR . '/attendance/mark', ['marks' => $each(1000, static fn(int $id): array => ['person' => $id, 'activity' => $id, 'mark' => 'came', 'seen' => 'absent'])]];
        yield 'a round with 500 activities' => [self::HR . '/setup/activities', ['activities' => $each(500, static fn(int $id): array => ['id' => $id, 'is_shown' => true, 'judges_teams' => false])]];
        yield 'one line of the demand' => [self::HR . '/round/demand/save', ['data' => ['activities' => $each(10, static fn(int $id): int => $id), 'note' => $note]]];
    }

    /** A great many fields take long to read, also where a long text is allowed. */
    public function testTooManyFieldsAreRefusedAlsoWhereMuchFits(): void
    {
        $fields = static fn(int $many): string => '{' . implode(',', array_map(static fn(int $i): string => "\"field$i\" : 0", range(1, $many))) . '}';
        BodySize::check('/api/app/profile/photo', $fields(BodySize::KEYS));
        // The ":" inside a text is no field, nor is a quote that belongs to the text.
        BodySize::check('/api/app/config/prova', (string) json_encode(['text' => str_repeat('"a": 1, ', 20_000)]));
        $this->expectExceptionObject(new ApiError(413, 'too_large', 'O conteúdo enviado é grande demais.'));
        BodySize::check('/api/app/profile/photo', $fields(BodySize::KEYS + 1));
    }

    /** The photo page shrinks the picture until it fits in nginx's 1 MB. Here it must fit too. */
    public function testAPhotoMayBeAsBigAsTheWebServerLets(): void
    {
        $this->assertSame(1024 * 1024, BodySize::mostFor('/api/app/profile/photo'));
        $this->assertSame(1024 * 1024, BodySize::mostFor(self::HR . '/registration/change-photo'), 'the same for HR, who sends it with a reason');
    }
}
