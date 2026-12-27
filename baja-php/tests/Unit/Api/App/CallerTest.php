<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api\App;

use Baja\Api\App\Caller;
use PHPUnit\Framework\TestCase;

/**
 * The forum account and our `user` row are matched by name, which must be the
 * same name: somebody whose name merely looks like another person's must
 * never receive that person's roles.
 */
final class CallerTest extends TestCase
{
    public function testOnlyCapitalLettersMayDiffer(): void
    {
        $this->assertTrue(Caller::isSameName('ana1', 'Ana1'));
        $this->assertTrue(Caller::isSameName('JOÃO', 'joão'));
        foreach (['ana2', 'ana 1', 'ana1 ', 'aná1', ''] as $other) {
            $this->assertFalse(Caller::isSameName('ana1', $other), "\"$other\" is not ana1");
        }
    }
}
