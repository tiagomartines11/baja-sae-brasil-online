<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Loading;

use Baja\Evento\EventCode;
use Baja\Formula\FormulaEngines;
use Baja\ResultadoOficial\Difference;
use Baja\ResultadoOficial\EachEvent;
use Baja\ResultadoOficial\Picture;
use PDO;
use Propel\Runtime\Propel;
use Throwable;

/** scripts/resultado-oficial-carregar.php, minus the wiring. */
final class Command
{
    /** Every event of the record with results is loaded, or would be. */
    public const OK = 0;
    /** Some were not. */
    public const HELD = 1;
    /** Nothing was done. */
    public const CANNOT_RUN = 2;

    private const USAGE = <<<'TXT'
        Usage: php scripts/resultado-oficial-carregar.php --record <folder> [--events <list>] [--accept <list>] [--jobs <n>] [--apply]

          --record <folder>   the record of v6.1, unpacked
          --events <list>     only these events, comma separated, e.g. 22BR,23SU
          --accept <list>     load these with what the record shows, even if the app now
                              shows another number or position
          --jobs <n>          how many PHP processes to run at once (default: 2)
          --apply             save. Without it, it only says what it would do

        An event that already has an official result is left alone. Exit code: 0 all are
        loaded or would be, 1 some are not, 2 nothing was done. See docs/resultado-oficial.md.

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
            return $this->load(...$options);
        } catch (BrokenRecord $broken) {
            $this->say('STOPPED, nothing was loaded. In the record: ' . $broken->getMessage() . "\n");
        } catch (Throwable $e) {
            $this->say('Stopped: ' . $e::class . ': ' . $e->getMessage() . "\n");
        }
        return self::CANNOT_RUN;
    }

    /**
     * @param ?list<string> $only
     * @param list<string> $accept
     */
    private function load(string $folder, ?array $only, array $accept, int $jobs, bool $apply): int
    {
        $record = new Record($folder);
        $unknown = array_diff([...$only ?? [], ...$accept], $record->events());
        if ($unknown !== []) {
            $this->say('Not in the record: ' . implode(', ', $unknown) . "\n");
            return self::CANNOT_RUN;
        }
        // Every text, of every event, before anything is written.
        $toLoad = $open = [];
        $without = 0;
        foreach ($record->events() as $eventId) {
            $record->texts($eventId);
            if ($only !== null && !in_array($eventId, $only, true)) {
                continue;
            }
            if (!$record->hasResults($eventId)) {
                $without++;
            } elseif (!$record->isFinished($eventId)) {
                $open[] = $eventId;
            } else {
                $toLoad[] = $eventId;
            }
        }

        $this->say($apply ? "Loading.\n" : "A TRIAL: nothing is saved. --apply saves.\n");
        $this->say('Formula engine: the record was made with "' . EventLoad::RECORD_ENGINE . '" (' . EventLoad::RECORD_CODE . '); the app calculates now with "' . FormulaEngines::answering() . "\".\n\n");

        $loaded = $before = $held = [];
        $works = array_map(static fn(string $eventId): EventLoad => new EventLoad($eventId, $folder, $apply, in_array($eventId, $accept, true)), $toLoad);
        foreach (EachEvent::run($this->projectRoot, $works, $jobs) as $work) {
            $this->report($work, $apply);
            match (true) {
                !$work->isGood() => $held[] = $work->eventId,
                $work->wasLoaded => $before[] = $work->eventId,
                default => $loaded[] = $work->eventId,
            };
        }

        $this->say("\n");
        $this->list($apply ? 'Loaded now' : 'Would be loaded', $loaded);
        $this->list('Already had an official result, left alone', $before);
        $this->list('NOT LOADED', $held);
        $this->list('Not finished in the record: they are finished on their page', $open);
        $this->list('Finished in the app, with results, and not in the record or not finished in it', $only === null ? self::notInRecord($toLoad) : []);
        if ($without > 0) {
            $this->say($without . " in the record without results: nothing to load.\n");
        }
        return $held === [] ? self::OK : self::HELD;
    }

    private function report(EventLoad $work, bool $apply): void
    {
        $this->say($work->eventId . '  ' . match (true) {
            !$work->isGood() => 'NOT LOADED: ' . ($work->error ?? $work->held),
            $work->wasLoaded => 'already loaded',
            default => $work->texts . ' texts, ' . ($apply ? 'loaded' : 'would be loaded'),
        } . "\n");
        $this->say(Difference::report('The app shows now, with the stored points (record -> now)', $work->stored ?? []));
        $this->say(Difference::report('A new calculation would give (record -> calculated)', $work->recalculated ?? []));
    }

    /** @param list<string> $events */
    private function list(string $title, array $events): void
    {
        if ($events !== []) {
            $this->say($title . ', ' . count($events) . ': ' . implode(', ', $events) . "\n");
        }
    }

    /**
     * @param list<string> $inRecord
     * @return list<string>
     */
    private static function notInRecord(array $inRecord): array
    {
        $finished = Propel::getWriteConnection('resultados')->query('SELECT evento_id FROM evento WHERE finalizado = 1 ORDER BY evento_id')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter(array_diff($finished, $inRecord), Picture::hasResults(...)));
    }

    /**
     * @param list<string> $arguments
     * @return array{folder: string, only: ?list<string>, accept: list<string>, jobs: int, apply: bool}|string the options, or what is wrong with them
     */
    private static function parse(array $arguments): array|string
    {
        $apply = false;
        $values = [];
        for ($i = 0; $i < count($arguments); $i++) {
            if ($arguments[$i] === '--apply') {
                $apply = true;
                continue;
            }
            if (preg_match('/^--(record|events|accept|jobs)(?:=(.*))?$/s', $arguments[$i], $match) !== 1) {
                return 'Unknown option: ' . $arguments[$i];
            }
            $value = $match[2] ?? $arguments[++$i] ?? '';
            if ($value === '') {
                return '--' . $match[1] . ' needs a value.';
            }
            $values[$match[1]] = $value;
        }
        if (!isset($values['record'])) {
            return 'Say where the record is: --record.';
        }
        // The processes of each event need the whole path.
        $folder = realpath($values['record']);
        if ($folder === false || !is_dir($folder)) {
            return 'No such folder: ' . $values['record'];
        }
        $lists = [];
        foreach (['events', 'accept'] as $option) {
            $lists[$option] = isset($values[$option]) ? array_map('trim', explode(',', $values[$option])) : null;
            foreach ($lists[$option] ?? [] as $event) {
                if (!EventCode::isValid($event)) {
                    return 'Not an event code: ' . $event;
                }
            }
        }
        $jobs = $values['jobs'] ?? '2';
        return preg_match('/^[1-9]\d?$/D', $jobs) === 1
            ? ['folder' => $folder, 'only' => $lists['events'], 'accept' => $lists['accept'] ?? [], 'jobs' => (int) $jobs, 'apply' => $apply]
            : '--jobs must be a whole number from 1 to 99.';
    }

    private function say(string $text): void
    {
        ($this->out)($text);
    }
}
