<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Site;

use Baja\Site\CleanUrl;
use PHPUnit\Framework\TestCase;

/**
 * resultados/prova_juiz.php sends old links to prova.php, on the same path
 * they came with. That path is written by the visitor, and it goes into the
 * answer's "Location" header, so CleanUrl::safePath() makes sure that it
 * stays on this site.
 */
final class CleanUrlTest extends TestCase
{
    /** An ordinary path, with or without an event in front, is kept as it is. */
    public function testAnOrdinaryPathIsKept(): void
    {
        $this->assertSame('/prova_juiz.php', CleanUrl::safePath('/prova_juiz.php'));
        $this->assertSame('/24SE/prova_juiz.php', CleanUrl::safePath('/24SE/prova_juiz.php'));
    }

    /** Two slashes in front would name another host: only one is left. */
    public function testThePathNeverNamesAnotherSite(): void
    {
        $this->assertSame('/evil.example/prova.php', CleanUrl::safePath('//evil.example/prova.php'));
        $this->assertSame('/', CleanUrl::safePath('/\\evil.example'));
    }

    /** A line break would start another header. */
    public function testThePathIsOneLine(): void
    {
        $this->assertSame('/', CleanUrl::safePath("/prova.php\r\nSet-Cookie: x=1"));
        $this->assertSame('/', CleanUrl::safePath("/prova.php\n"));
    }
}
