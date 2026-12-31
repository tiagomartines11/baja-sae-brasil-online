<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\Evento\EventCode;
use Baja\Formula\FormulaEngines;
use PDO;
use Propel\Runtime\Propel;
use Throwable;

/** scripts/resultado-oficial.php, minus the wiring. It only reads. */
final class Command
{
    /** No number and no position differs. */
    public const OK = 0;
    /** One does, a copy was altered, or an event could not be calculated. */
    public const DIFFERENT = 1;
    public const CANNOT_RUN = 2;

    private const USAGE = <<<'TXT'
        Usage: php scripts/resultado-oficial.php --check [--events <list>] [--jobs <n>]

          --check           calculate every event that has an official result again, in memory,
                            and compare it with the latest saved version; check that no saved
                            version was altered; list the finished events that have none
          --events <list>   only these events, comma separated, e.g. 22BR,23SU
          --jobs <n>        how many PHP processes to run at once (default: 2)

        It writes nothing. Exit code: 0 no number or position differs, 1 something does,
        2 could not run. See docs/resultado-oficial.md.

        TXT;

    /** @var callable(string): void */
    private $out;

    /** @param callable(string): void $out where to print */
    public function __construct(private readonly string $projectRoot, callable $out)
    {
        $this->out = $out;
    }

    /** @param list<string> $arguments the command line, without the script name */
    public function run(array $arguments): int
    {
        $options = self::parse($arguments);
        if (is_string($options)) {
            $this->say($options . "\n\n" . self::USAGE);
            return self::CANNOT_RUN;
        }
        try {
            return $this->check($options['events'], $options['jobs']);
        } catch (Throwable $e) {
            $this->say('Could not check: ' . $e::class . ': ' . $e->getMessage() . "\n");
            return self::CANNOT_RUN;
        }
    }

    /** @param ?list<string> $only */
    private function check(?array $only, int $jobs): int
    {
        $con = Propel::getWriteConnection('resultados');
        $finished = $con->query('SELECT evento_id, finalizado FROM evento ORDER BY evento_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $saved = $con->query('SELECT DISTINCT evento_id FROM resultado_oficial')->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_diff($only ?? [], array_map('strval', array_keys($finished)));
        if ($missing !== []) {
            $this->say('No such event: ' . implode(', ', $missing) . "\n");
            return self::CANNOT_RUN;
        }

        $toCheck = [];
        $withoutCopy = [];
        $withoutResults = 0;
        foreach ($finished as $eventId => $isFinished) {
            $eventId = (string) $eventId;
            if ($only !== null && !in_array($eventId, $only, true)) {
                continue;
            }
            if (in_array($eventId, $saved, true)) {
                $toCheck[] = $eventId;
            } elseif ($isFinished && Picture::hasResults($eventId)) {
                $withoutCopy[] = $eventId;
            } elseif ($isFinished) {
                $withoutResults++;
            }
        }

        $failed = 0;
        $engine = FormulaEngines::answering();
        if ($toCheck !== []) {
            $this->say('Calculated now with the formula engine "' . $engine . "\".\n");
        }
        foreach (EachEvent::run($this->projectRoot, array_map(static fn(string $eventId): EventCheck => new EventCheck($eventId), $toCheck), $jobs) as $check) {
            $failed += $check->failed() ? 1 : 0;
            $this->report($check, $engine);
        }
        $this->say(($toCheck === [] ? '' : "\n") . count($toCheck) . ' with an official result, ' . $failed . " of them to look at.\n");
        if ($withoutCopy !== []) {
            $this->say(count($withoutCopy) . ' finished, with results and no official one: ' . implode(', ', $withoutCopy) . "\n");
        }
        if ($withoutResults > 0) {
            $this->say($withoutResults . " finished, without results: nothing to save.\n");
        }
        return $failed > 0 ? self::DIFFERENT : self::OK;
    }

    private function report(EventCheck $check, string $engine): void
    {
        $this->say($check->eventId . '  version ' . ($check->version ?? '?') . ': ' . ($check->failed() ? 'LOOK AT IT' : 'the same') . "\n");
        if ($check->error !== null) {
            $this->say('  Could not be checked to the end: ' . $check->error . "\n");
        }
        foreach ($check->alterations ?? [] as $alteration) {
            $this->say('  ALTERED: ' . $alteration . "\n");
        }
        if ($check->note !== null) {
            $this->say('  ' . $check->note . "\n");
        }
        foreach ($check->lostRaces as $provaId) {
            $this->say('  The lap count of ' . $provaId . " is not in Redis now; its saved race was not compared. The review page brings it back.\n");
        }
        if ($check->engine !== null && $check->engine !== $engine && [...$check->stored ?? [], ...$check->recalculated ?? []] !== []) {
            $this->say('  Saved with the formula engine "' . $check->engine . "\".\n");
        }
        if ($check->known > 0) {
            $this->say('  ' . $check->known . " differences known since it was loaded, not listed.\n");
        }
        $this->say(Difference::report('The event, or how its tables are made, changed (saved -> now)', $check->stored ?? []));
        $this->say(Difference::report('Another calculation gives something else (saved -> calculated)', $check->recalculated ?? []));
    }

    /**
     * @param list<string> $arguments
     * @return array{events: ?list<string>, jobs: int}|string the options, or what is wrong with them
     */
    private static function parse(array $arguments): array|string
    {
        $check = false;
        $values = [];
        for ($i = 0; $i < count($arguments); $i++) {
            if ($arguments[$i] === '--check') {
                $check = true;
                continue;
            }
            if (preg_match('/^--(events|jobs)(?:=(.*))?$/s', $arguments[$i], $match) !== 1) {
                return 'Unknown option: ' . $arguments[$i];
            }
            $value = $match[2] ?? $arguments[++$i] ?? '';
            if ($value === '') {
                return '--' . $match[1] . ' needs a value.';
            }
            $values[$match[1]] = $value;
        }
        if (!$check) {
            return 'Say --check: it is all this command does.';
        }
        $events = isset($values['events']) ? array_map('trim', explode(',', $values['events'])) : null;
        foreach ($events ?? [] as $event) {
            if (!EventCode::isValid($event)) {
                return 'Not an event code: ' . $event;
            }
        }
        $jobs = $values['jobs'] ?? '2';
        return preg_match('/^[1-9]\d?$/D', $jobs) === 1 ? ['events' => $events, 'jobs' => (int) $jobs] : '--jobs must be a whole number from 1 to 99.';
    }

    private function say(string $text): void
    {
        ($this->out)($text);
    }
}
