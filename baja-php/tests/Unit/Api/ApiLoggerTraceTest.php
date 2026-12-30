<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Api;

use Baja\Api\ApiLogger;
use PHPUnit\Framework\TestCase;

/** The log of an unexpected error says where it happened, never what somebody typed. */
final class ApiLoggerTraceTest extends TestCase
{
    private string|false $before;

    protected function setUp(): void
    {
        // As a server without our errors.ini, so that this tests the logger alone.
        $this->before = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->before);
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
