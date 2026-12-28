<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Fila;

use Baja\Fila\QueueSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the settings form accepts, field by field. */
final class SettingsValuesTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> what was typed, which fields are wrong */
    public static function forms(): array
    {
        return [
            'as it starts, with a name' => [[], []],
            'accents are fine' => [['name' => 'Inspeção técnica – pátio'], []],
            'no name' => [['name' => '   '], ['name']],
            'an emoji, which the column cannot store' => [['name' => 'ICTS 🏁'], ['name']],
            'a name that is too long' => [['name' => str_repeat('a', 46)], ['name']],
            'an unknown way of opening' => [['mode' => 'sometimes'], ['mode']],
            'opens later, without saying when' => [['mode' => 'opens_at'], ['opens_at']],
            'opens later' => [['mode' => 'opens_at', 'opens_at' => '2027-03-31T08:00'], []],
            'closes before it opens' => [['mode' => 'opens_at', 'opens_at' => '2027-03-31T08:00', 'closes_at' => '2027-03-31T07:00'], ['closes_at']],
            'closes later, without saying when' => [['mode' => 'closes_at'], ['closes_at']],
            'a day that does not exist' => [['mode' => 'closes_at', 'closes_at' => '2027-02-31T08:00'], ['closes_at']],
            'no limit at the door' => [['wait_seconds' => null], []],
            'no time to arrive at all' => [['wait_seconds' => 0], ['wait_seconds']],
            'text where a number goes' => [['wait_seconds' => '120'], ['wait_seconds']],
            'neither yes nor no' => [['allows_swap' => 'yes'], ['allows_swap']],
        ];
    }

    /** @param array<string, mixed> $typed @param list<string> $wrong */
    #[DataProvider('forms')]
    public function testWhatIsAccepted(array $typed, array $wrong): void
    {
        $values = $typed + ['name' => 'ICTS'] + QueueSettings::defaults();
        $this->assertSame($wrong, array_keys(QueueSettings::validate($values)));
    }
}
