<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Equipes;

use Baja\Equipes\SameName;
use PHPUnit\Framework\TestCase;

/** When two names are one name. RegistryTest checks that the database agrees. */
final class SameNameTest extends TestCase
{
    public function testAccentsAndCapitalsMakeNoDifference(): void
    {
        $this->assertSame(SameName::key('Itajuba'), SameName::key('ITAJUBÁ'));
        $this->assertNotSame(SameName::key('Itajuba'), SameName::key('Itajuba 2'));
        $this->assertNotSame(SameName::key('Baja A'), SameName::key('Baja-A'), 'a space is not a dash');
    }

    /** Names that a person should look at. They are only pointed out, so a wrong guess costs little. */
    public function testNamesThatLookAlike(): void
    {
        $this->assertTrue(SameName::looksLike('Universidade Federal de Itajubá', 'Universidade Federal de Itajuba '));
        $this->assertTrue(SameName::looksLike('Poli-USP', 'Poli USP'));
        $this->assertTrue(SameName::looksLike('Universidade Inventada', 'Univercidade Inventada'));
        $this->assertFalse(SameName::looksLike('UFMG', 'UFMT'), 'short names differ by one letter all the time');
        $this->assertFalse(SameName::looksLike('Universidade de Lá', 'Universidade de Outra Parte'));
    }
}
