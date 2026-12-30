<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api;

use Baja\Api\ApiLogger;
use PHPUnit\Framework\TestCase;

/** The log of an unexpected error says where it happened, never what somebody typed. */
final class ApiLoggerTraceTest extends TestCase
{
    /** As a server without our errors.ini, so that this tests the logger alone. */
    private const PHP_OWN = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '15'];

    /** @var array<string, string|false> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::PHP_OWN as $name => $value) {
            $this->before[$name] = ini_set($name, $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            ini_set($name, (string) $value);
        }
    }

    public function testTheTraceHasTheFunctionsAndNotTheirArguments(): void
    {
        $error = self::failsWith('Nota inventada');
        // First, PHP's own trace does have it. Otherwise this would prove nothing.
        $this->assertStringContainsString('Nota inventada', $error->getTraceAsString());

        $trace = (new \ReflectionMethod(ApiLogger::class, 'formatTrace'))->invoke(null, $error);
        $this->assertStringNotContainsString('Nota', $trace);
        $this->assertStringContainsString('failsWith()', $trace);
        $this->assertStringContainsString('ApiLoggerTraceTest.php(', $trace);
    }

    private static function failsWith(string $typed): \Throwable
    {
        return new \RuntimeException('It failed');
    }
}
