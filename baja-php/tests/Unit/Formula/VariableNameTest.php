<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Formula;

use Baja\Formula\VariableName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The names a prova's config may give to a variable (BAJAAPP-143).
 *
 * A formula reads a variable as $NAME, so a name has to look like one:
 * letters without accent, numbers and _, and it cannot start with a number.
 * Each line below is one name and whether it is accepted. No database is
 * needed:
 *
 *     docker compose exec baja-app vendor/bin/phpunit --testsuite unit --filter VariableNameTest
 */
final class VariableNameTest extends TestCase
{
    /** @return array<string, array{string, bool}> what is tried => [the name, is it valid?] */
    public static function names(): array
    {
        return [
            'one letter' => ['T', true],
            'letters' => ['TEMPO', true],
            'small letters' => ['tempo', true],
            'a number after a letter' => ['T1', true],
            'an underscore' => ['PEN_ATRASO', true],
            'an underscore first' => ['_x', true],

            'nothing' => ['', false],
            'a number first' => ['1T', false],
            'only a number' => ['12', false],
            'an accent' => ['POSIÇÃO', false],
            'a space' => ['MELHOR TEMPO', false],
            'a hyphen' => ['MELHOR-TEMPO', false],
            'a dot' => ['T.1', false],
            'the $ of the formulas' => ['$T', false],
            'a line break at the end' => ["T\n", false],
        ];
    }

    #[DataProvider('names')]
    public function testWhichNamesAreValid(string $name, bool $valid): void
    {
        $this->assertSame($valid, VariableName::isValid($name));
    }
}
