<?php
declare(strict_types=1);

namespace Baja\Formula;

use Throwable;

/**
 * Works formulas out with another engine, and writes each one down: what it
 * was given, what it read of that, and what came out. For showing a
 * calculation step by step while the real one runs, instead of writing it a
 * second time (Configuracao\CarSteps).
 */
final class RecordingEngine implements FormulaEngine
{
    /** @var list<array{formula: mixed, given: array<string, mixed>, values: array<string, mixed>, result: string|int|float|null, failed: bool}> in the order they ran */
    public array $runs = [];

    /** @param bool $withValues false leaves "values" and "given" empty: they take reading each formula once more */
    public function __construct(private readonly FormulaEngine $engine, private readonly bool $withValues = true)
    {
    }

    public function evaluate(mixed $vars, mixed $formula): string|int|float|null
    {
        $given = $this->withValues ? (array) $vars : [];
        $run = ['formula' => $formula, 'given' => $given, 'values' => $this->withValues ? self::valuesRead($given, $formula) : [], 'result' => null, 'failed' => true];
        try {
            $run['result'] = $this->engine->evaluate($vars, $formula);
            $run['failed'] = false;
            return $run['result'];
        } finally {
            $this->runs[] = $run;
        }
    }

    /** The variables the formula can read; null for one that nothing gives. */
    private static function valuesRead(array $vars, mixed $formula): array
    {
        try {
            $names = SafeEngine::read($formula)->variables;
        } catch (Throwable) {
            return [];  // it cannot be read, and so it fails too
        }
        $values = [];
        foreach ($names as $name) {
            $values[$name] = $vars[$name] ?? null;
        }
        return $values;
    }
}
