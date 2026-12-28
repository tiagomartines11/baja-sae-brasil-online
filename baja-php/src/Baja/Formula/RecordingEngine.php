<?php
declare(strict_types=1);

namespace Baja\Formula;

use Throwable;

/**
 * Works formulas out with another engine, and writes each one down: what it
 * read, and what came out. For showing a calculation step by step while the
 * real one runs, instead of writing it a second time (Configuracao\CarSteps).
 */
final class RecordingEngine implements FormulaEngine
{
    /** @var list<array{formula: mixed, values: array<string, mixed>, result: string|int|float|null, failed: bool}> in the order they ran */
    public array $runs = [];

    public function __construct(private readonly FormulaEngine $engine)
    {
    }

    public function evaluate(mixed $vars, mixed $formula): string|int|float|null
    {
        $run = ['formula' => $formula, 'values' => self::valuesRead((array) $vars, $formula), 'result' => null, 'failed' => true];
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
