<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Configuracao;

use Baja\Configuracao\Backups;
use PHPUnit\Framework\TestCase;

/**
 * The older versions of a config: five automatic ones, "-1" the newest, and
 * those somebody gave a name (BAJAAPP-35). They live in the same place as
 * the old pages', and nothing in them may be lost or written another way.
 */
final class BackupsTest extends TestCase
{
    private static function names(Backups $backups): array
    {
        return array_column($backups->all(), 'name');
    }

    public function testANewOnePushesTheOthersDownAndTheSixthIsDropped(): void
    {
        $backups = Backups::read('{"antes": {"n": 0}}');
        for ($number = 1; $number <= 6; $number++) {
            $backups = $backups->push("{\"n\": $number.0}");
        }

        $this->assertSame(['-1', '-2', '-3', '-4', '-5', 'antes'], self::names($backups));
        $stored = json_decode($backups->json(), true);
        $this->assertSame([6.0, 2.0], [$stored['-1']['n'], $stored['-5']['n']]);
        $this->assertStringContainsString('"n": 6.0', $backups->json(), 'not rounded to 6');
    }

    public function testNamedOnes(): void
    {
        $backups = Backups::read('')->with('etapa "sul" 🙂', '{"a": 1}')->with('2026', '{"b": 1}');
        $this->assertEqualsCanonicalizing(['etapa "sul" 🙂', '2026'], self::names(Backups::read($backups->json())));
        $this->assertSame(['2026'], self::names($backups->without('etapa "sul" 🙂')));
    }

    /** Somebody who named a backup "-1" would see it vanish after five saves. */
    public function testWhatIsNotAName(): void
    {
        foreach (['', '  ', '-1', '-5', str_repeat('a', 61)] as $name) {
            $this->assertFalse(Backups::isName($name), $name);
        }
        $this->assertTrue(Backups::isName('antes da etapa'));
    }

    /** What the old pages left in the column when there was nothing, or an emptied one. */
    public function testOldContents(): void
    {
        $this->assertSame([], self::names(Backups::read('null')));
        $this->assertSame([], self::names(Backups::read('[]')));
        $this->assertSame(['-2'], self::names(Backups::read('{"-1": null, "-2": {"a": 1}}')));
    }
}
