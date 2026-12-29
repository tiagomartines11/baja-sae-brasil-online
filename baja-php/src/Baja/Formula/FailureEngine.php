<?php
declare(strict_types=1);

namespace Baja\Formula;

use Baja\Formula\Syntax\FormulaSyntaxError;
use Throwable;

/**
 * Works formulas out with another engine, and notes where each one failed,
 * the first time it did for each reason. The values and the errors are the
 * other engine's, untouched.
 */
final class FailureEngine implements FormulaEngine
{
    /** @var array<string, ?array{int, int}> */
    private array $parts = [];

    public function __construct(private readonly FormulaEngine $engine)
    {
    }

    public function evaluate(mixed $vars, mixed $formula): string|int|float|null
    {
        try {
            return $this->engine->evaluate($vars, $formula);
        } catch (FormulaSyntaxError $error) {
            throw $error;  // it never ran
        } catch (Throwable $error) {
            $key = self::key($formula, $error::class . ': ' . $error->getMessage());
            if (!array_key_exists($key, $this->parts)) {
                $this->parts[$key] = FailedPart::of($vars, $formula);
            }
            throw $error;
        }
    }

    /**
     * @param string $error as FormulaErrors writes it: "TypeError: ..."
     * @return ?array{int, int} where it is written, in bytes: [from, to]
     */
    public function partOf(mixed $formula, string $error): ?array
    {
        return $this->parts[self::key($formula, $error)] ?? null;
    }

    private static function key(mixed $formula, string $error): string
    {
        return serialize([$formula, $error]);
    }
}
