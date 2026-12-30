<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Juiz;

use Baja\Juiz\SpreadsheetRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which requests to juiz/remote.php are the Enduro spreadsheet's: those with
 * the server's key in their JSON, no bigger than the spreadsheet's ever are.
 * What happens then is in tests/Contagem/Db/HttpRemoteKeyTest.php.
 */
final class SpreadsheetRequestTest extends TestCase
{
    /** Obviously not a real key. The "/" and the "é" may be written in two ways in JSON. */
    private const KEY = 'fake/kéy-for-tests';

    public function testTheSpreadsheetsRequestIsRead(): void
    {
        $request = ['key' => self::KEY, 'cars' => [['number' => 11, 'laps' => 9]], 'raceTime' => 600];

        $this->assertSame($request, SpreadsheetRequest::read(json_encode($request), self::KEY));
        $this->assertSame($request, SpreadsheetRequest::read(json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), self::KEY));
        $this->assertSame($request, SpreadsheetRequest::read(json_encode($request, JSON_PRETTY_PRINT), self::KEY));
        // The key may come last.
        $last = ['truncate' => 'all', 'key' => self::KEY];
        $this->assertSame($last, SpreadsheetRequest::read(json_encode($last), self::KEY));
    }

    /** @return array<string, array{string}> */
    public static function otherBodies(): array
    {
        $key = json_encode(self::KEY);
        return [
            'nothing' => [''],
            'no key' => ['{"truncate": "all"}'],
            'another key' => ['{"key": "fake-other"}'],
            'the key in capitals' => ['{"key": ' . json_encode(mb_strtoupper(self::KEY)) . '}'],
            'an empty key' => ['{"key": ""}'],
            'true' => ['{"key": true}'],
            'the key inside a list' => ['{"key": [' . $key . ']}'],
            'the key inside something else' => ['{"cars": {"key": ' . $key . '}}'],
            'the key, and another after it' => ['{"key": ' . $key . ', "key": "fake-other"}'],
            'the key inside a list of requests' => ['[{"key": ' . $key . '}]'],
            'the key, and then no JSON' => ['{"key": ' . $key . ', '],
            'a form' => ['key=' . rawurlencode(self::KEY)],
        ];
    }

    #[DataProvider('otherBodies')]
    public function testAnythingElseIsNot(string $body): void
    {
        $this->assertNull(SpreadsheetRequest::read($body, self::KEY));
    }

    /** A server with no key takes no request, not even one that agrees with it. */
    public function testAServerWithoutAKeyTakesNone(): void
    {
        foreach (['', null, false] as $none) {
            $this->assertNull(SpreadsheetRequest::read('{"key": ""}', $none));
            $this->assertNull(SpreadsheetRequest::read('{"key": null}', $none));
        }
    }

    /**
     * How big a request may be. An event had at most 100 cars; with 300, each
     * with the longest numbers, it still fits. One character over the limit
     * and it is not read, with the right key too.
     */
    public function testTheBiggestRequestFitsAndABiggerOneIsNotRead(): void
    {
        $car = ['number' => 999, 'laps' => 9999, 'bestLapTime' => 2147483647, 'lastPass' => 2147483647, 'averageLapTime' => 1234.567890123];
        $biggest = json_encode(['key' => self::KEY, 'cars' => array_fill(0, 300, $car), 'raceTime' => 2147483647]);
        $this->assertNotNull(SpreadsheetRequest::read($biggest, self::KEY));

        $filled = str_pad($biggest, SpreadsheetRequest::MOST_BYTES);
        $this->assertNotNull(SpreadsheetRequest::read($filled, self::KEY));
        $this->assertNull(SpreadsheetRequest::read($filled . ' ', self::KEY));
    }
}
