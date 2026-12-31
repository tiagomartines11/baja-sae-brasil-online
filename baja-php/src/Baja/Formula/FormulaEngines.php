<?php
declare(strict_types=1);

namespace Baja\Formula;

use Baja\Logger;
use Baja\Util\Env;

/**
 * Which engine runs the formulas: the FORMULA_ENGINE setting (an environment
 * variable, from baja-infra/.env).
 *
 *   safe    (the default, also when unset) SafeEngine: reads the formula and
 *           allows only what formulas need
 *   eval    EvalEngine: the formula is run as PHP code, as the site once did
 *   shadow  ShadowEngine: both; pages get eval's answer, and every formula
 *           where SafeEngine would differ is logged
 *
 * eval and shadow are for comparing the two engines. They are used only when
 * .env says so in full, and the log then has a warning. Anything else is a
 * mistake in .env: it is logged, and safe is used.
 */
final class FormulaEngines
{
    public const EVAL = 'eval';
    public const SAFE = 'safe';
    public const SHADOW = 'shadow';
    public const SETTING = 'FORMULA_ENGINE';

    /** The log gets the same warning once in this many seconds, not once per page. */
    private const WARN_EVERY = 3600;

    /** The engine the setting asks for, in this environment. */
    public static function configured(): FormulaEngine
    {
        return self::named(Env::get(self::SETTING), self::warnNowAndThen(...));
    }

    /** The name of the engine whose answers the app uses: with "shadow", eval's. */
    public static function answering(): string
    {
        return self::configured() instanceof SafeEngine ? self::SAFE : self::EVAL;
    }

    /**
     * The engine for a setting's value; null and "" mean the default.
     *
     * @param null|callable(string, array): void $warn where any engine but
     *        safe, and a wrong value, are reported (message, context); the
     *        app's log by default
     */
    public static function named(?string $setting, ?callable $warn = null): FormulaEngine
    {
        $name = strtolower(trim((string)$setting));
        $warn ??= Logger::warning(...);
        if ($name === self::EVAL || $name === self::SHADOW) {
            $warn(self::SETTING . ' is ' . $name . ': formulas run with eval()', ['value' => $name]);
        } elseif ($name !== '' && $name !== self::SAFE) {
            $warn('Unknown ' . self::SETTING . ', using safe', ['value' => $name, 'expected' => [self::EVAL, self::SAFE, self::SHADOW]]);
        }
        return match ($name) {
            self::EVAL => new EvalEngine(),
            self::SHADOW => new ShadowEngine(new EvalEngine(), new SafeEngine(), ShadowEngine::logToApp()),
            default => new SafeEngine(),
        };
    }

    /**
     * Every results page asks for the engine, so the log would fill with one
     * line per visit. A file in the temporary folder remembers the last one.
     * The tools (command line) say nothing: whoever runs one chose the engine
     * on that same line, and some read each other's output.
     */
    private static function warnNowAndThen(string $message, array $context): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $last = sys_get_temp_dir() . '/baja-formula-engine-warning';
        if (time() - (int)@filemtime($last) >= self::WARN_EVERY) {
            @touch($last);
            Logger::warning($message, $context);
        }
    }
}
