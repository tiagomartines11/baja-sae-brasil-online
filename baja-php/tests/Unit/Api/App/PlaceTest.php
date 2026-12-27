<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Place;
use Baja\Api\Resultados\ApiError;
use Baja\Api\Resultados\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which place an address names. Whether it exists is the Dispatcher's question. */
final class PlaceTest extends TestCase
{
    /** @return array<string, array{0: Place, 1: string, 2: string}> */
    public static function places(): array
    {
        return [
            'the whole system' => [Place::platform(), '', 'platform:'],
            'a program' => [Place::programa(), 'prog=BAJA_SE', 'programa:BAJA_SE'],
            'an event' => [Place::evento(), 'evt=26BR', 'evento:26BR'],
            'a prova' => [Place::prova(), 'evt=26BR&p=END', 'prova:26BR/END'],
        ];
    }

    #[DataProvider('places')]
    public function testTheAddressNamesThePlace(Place $place, string $query, string $expected): void
    {
        $node = $place->node(Query::parse($query, $place->parameters));
        $this->assertSame($expected, $node->type->value . ':' . $node->id);
    }

    /** @return array<string, array{0: string}> */
    public static function badPrograms(): array
    {
        return ['missing' => [''], 'empty' => ['prog='], 'small letters' => ['prog=baja'], 'too long' => ['prog=ABCDEFGHIJKLMNOPQ'], 'another character' => ['prog=BAJA/26BR']];
    }

    #[DataProvider('badPrograms')]
    public function testAMalformedProgramIsRefused(string $query): void
    {
        $this->expectException(ApiError::class);
        Query::parse($query, Place::programa()->parameters);
    }
}
