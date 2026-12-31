<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\ResultadoOficial;

use Baja\ResultadoOficial\CodeVersion;
use PHPUnit\Framework\TestCase;

/** The commit the server runs, out of the log git keeps (.git/logs/HEAD). */
final class CodeVersionTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $log;

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'code-version');
    }

    protected function tearDown(): void
    {
        unlink($this->log);
    }

    private static function line(string $before, string $after, string $what = 'pull: Fast-forward'): string
    {
        return "$before $after José da Silva <jose@example.invalid> 1767000000 -0300\t$what\n";
    }

    public function testItIsTheLastLinesNewCommit(): void
    {
        file_put_contents($this->log, self::line(str_repeat('0', 40), self::A, 'clone') . self::line(self::A, self::B));
        $this->assertSame(self::B, CodeVersion::in($this->log));
    }

    public function testALongLogIsReadFromItsEnd(): void
    {
        file_put_contents($this->log, str_repeat(self::line(self::B, self::A), 2000) . self::line(self::A, self::B));
        $this->assertSame(self::B, CodeVersion::in($this->log));
    }

    public function testWhatCannotBeKnownIsUnknown(): void
    {
        $this->assertNull(CodeVersion::in($this->log), 'empty, as git leaves an old one');
        $this->assertNull(CodeVersion::in($this->log . '-nao-existe'));
        file_put_contents($this->log, "outra coisa\n");
        $this->assertNull(CodeVersion::in($this->log));
        $this->assertNull(CodeVersion::current(), 'a machine without CODE_LOG_DIR');
    }
}
