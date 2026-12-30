<?php
declare(strict_types=1);

namespace Baja\Tests\Unit;

use Baja\Model\UserQuery;
use PHPUnit\Framework\TestCase;

/**
 * When two names are the same name. A name that merely looks like another
 * person's must never be taken for it.
 */
final class SameNameTest extends TestCase
{
    public function testOnlyCapitalLettersMayDiffer(): void
    {
        $this->assertTrue(UserQuery::isSameName('ana1', 'Ana1'));
        $this->assertTrue(UserQuery::isSameName('JOÃO', 'joão'));
        foreach (['ana2', 'ana 1', 'ana1 ', 'aná1', ''] as $other) {
            $this->assertFalse(UserQuery::isSameName('ana1', $other), "\"$other\" is not ana1");
        }
    }
}
