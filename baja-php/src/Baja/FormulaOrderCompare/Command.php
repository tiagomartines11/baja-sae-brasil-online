<?php
declare(strict_types=1);

namespace Baja\FormulaOrderCompare;

use Baja\Evento\EventCode;
use Baja\Model\Map\EquipeTableMap;
use Baja\Model\Map\InputTableMap;
use Baja\Model\Map\ProvaTableMap;
use Baja\Model\Prova;
use Baja\ResultsCheck\LiveSource;
use Throwable;

/**
 * scripts/formula-order-compare.php, minus the wiring: goes through every
 * event, finds the provas where some formula is now calculated in another
 * order (BAJAAPP-128), calculates those both ways (ProvaOrders) and prints
 * each formula that gives another value.
 *
 * A prova whose order did not change is not calculated: every formula has
 * the same place and sees the same values as before.
 *
 * Exit codes: 0 when no value changes, 1 when some do, 2 when it could not
 * run.
 */
final class Command
{
    public const SAME = 0;
    public const DIFFERENT = 1;
    public const CANNOT_RUN = 2;

    private const USAGE = <<<'TXT'
        Usage: php scripts/formula-order-compare.php [--events <list>]

          --events <list>   only these events, comma separated, e.g. 19SU,26BR (default: all events)

        Read-only: it never writes to the database. See docs/formula-engine.md.

        TXT;

    /** @var callable(): LiveSource */
    private $sourceFactory;

    /** @var callable(string): void */
    private $out;

    /**
     * @param callable(): LiveSource $sourceFactory connects to the database
     * @param callable(string): void $out           where to print
     */
    public function __construct(callable $sourceFactory, callable $out)
    {
        $this->sourceFactory = $sourceFactory;
        $this->out = $out;
    }

    /** @param list<string> $arguments the command line, without the script name */
    public function run(array $arguments): int
    {
        $only = self::parse($arguments);
        if (is_string($only)) {
            ($this->out)($only . "\n\n" . self::USAGE);
            return self::CANNOT_RUN;
        }
        $total = ['provas' => 0, 'moved' => 0, 'formulas' => 0];
        try {
            $source = ($this->sourceFactory)();
            $events = $source->events($only);
            $missing = array_values(array_diff($only ?? [], $events));
            if ($missing !== []) {
                ($this->out)('No such event: ' . implode(', ', $missing) . "\n");
                return self::CANNOT_RUN;
            }
            foreach ($events as $event) {
                $provas = $source->provas($event);
                $changed = 0;
                foreach ($provas as $prova) {
                    $changed += $this->prova($prova['prova'], $prova['inputs'], $total);
                }
                $total['provas'] += count($provas);
                $total['formulas'] += $changed;
                ($this->out)($event . ': ' . count($provas) . ' provas, ' . ($changed === 0 ? 'nothing changes' : $changed . ' formulas change') . "\n");
                // Propel keeps every object it read; production has 87 events.
                InputTableMap::clearInstancePool();
                EquipeTableMap::clearInstancePool();
                ProvaTableMap::clearInstancePool();
            }
        } catch (Throwable $e) {
            ($this->out)('Could not compare: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
            return self::CANNOT_RUN;
        }
        ($this->out)(count($events) . ' events, ' . $total['provas'] . ' provas. ' . $total['moved'] . " provas calculated in another order.\n");
        ($this->out)('Result: ' . ($total['formulas'] === 0 ? 'no formula changes its value.' : $total['formulas'] . ' formulas CHANGE their value.') . "\n");
        return $total['formulas'] === 0 ? self::SAME : self::DIFFERENT;
    }

    /** Prints what there is to say about one prova. @return int how many of its formulas change */
    private function prova(Prova $prova, iterable $inputs, array &$total): int
    {
        $orders = new ProvaOrders($prova, $inputs);
        $moves = $orders->moves();
        $circles = $orders->circles();
        if ($moves === [] && $circles === []) {
            return 0;
        }
        // Printed before calculating, so that if a formula stops PHP the
        // last line says which prova it is in.
        $teams = count($inputs);
        ($this->out)($prova->getFullCode() . ' (' . $prova->getNome() . '), ' . $teams . " teams\n");
        foreach ($moves as $move) {
            ($this->out)('  ' . $move . "\n");
        }
        foreach ($circles as $circle) {
            ($this->out)('  circle, keeps the old order: ' . $circle . "\n");
        }
        if ($moves === []) {
            return 0;
        }
        $total['moved']++;
        $changes = $orders->changes();
        foreach ($changes as $formula => $changed) {
            $example = $changed[0];
            ($this->out)('  CHANGES ' . $formula . ': ' . count($changed) . ' of ' . $teams . ' teams, e.g. car ' . $example['team']
                . ': ' . self::value($example['before']) . ' -> ' . self::value($example['now']) . "\n");
        }
        if ($changes === []) {
            ($this->out)($teams === 0 ? "  no team has an entry yet, so there is no value to compare\n" : "  same values for every team\n");
        }
        return count($changes);
    }

    private static function value(mixed $value): string
    {
        return $value === null ? 'empty' : (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Accepts both "--events list" and "--events=list".
     *
     * @param list<string> $arguments
     * @return list<string>|string|null the events, null for all, or what is wrong
     */
    private static function parse(array $arguments): array|string|null
    {
        $events = null;
        for ($i = 0; $i < count($arguments); $i++) {
            if (preg_match('/^--events(?:=(.*))?$/s', $arguments[$i], $match) !== 1) {
                return 'Unknown option: ' . $arguments[$i];
            }
            $value = $match[1] ?? $arguments[++$i] ?? '';
            $events = array_values(array_filter(array_map('trim', explode(',', strtoupper($value))), 'strlen'));
            if ($events === []) {
                return '--events needs a value.';
            }
            foreach ($events as $event) {
                if (!EventCode::isValid($event)) {
                    return 'Not an event code: ' . $event;
                }
            }
        }
        return $events;
    }
}
