<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial;

use Baja\ResultsSnapshot\Capture\ChildProcess;
use Baja\ResultsSnapshot\Capture\ErrorText;
use Baja\ResultsSnapshot\Capture\ProcessPool;
use RuntimeException;

/**
 * Runs scripts/resultado-oficial/event.php once for each event, some at a
 * time. A process for each, because a formula can end it, and because the
 * formulas count on what bootstrap.php sets up for one event.
 */
final class EachEvent
{
    /**
     * @template T of EventWork
     * @param list<T> $works
     * @return list<T> in the same order, each as far as it got, with $error when it did not get to the end
     */
    public static function run(string $projectRoot, array $works, int $jobs): array
    {
        $workDir = sys_get_temp_dir() . '/resultado-oficial-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($workDir, 0700)) {
            throw new RuntimeException('Could not create ' . $workDir);
        }
        $children = [];
        $done = [];
        try {
            foreach ($works as $work) {
                $file = $workDir . '/' . $work->eventId;
                file_put_contents($file . '.work', serialize($work));
                $children['e' . $work->eventId] = new ChildProcess(
                    arguments: [$projectRoot . '/scripts/resultado-oficial/event.php', $file . '.work'],
                    environment: ['REDIRECT_EVENT' => $work->eventId, 'SKIP_AUTH' => '1', 'ENV' => 'prod'],
                    workingDirectory: $projectRoot,
                    resultFile: $file . '.json',
                    stderrFile: $file . '.err',
                );
                $done['e' . $work->eventId] = $work;
            }
            (new ProcessPool($jobs))->run($children, static function (string $key, int $exitCode) use ($projectRoot, $children, &$done): void {
                $answer = json_decode((string) @file_get_contents($children[$key]->resultFile), true);
                $work = is_string($answer['work'] ?? null) ? unserialize(base64_decode($answer['work'])) : $done[$key];
                if (is_array($answer['fatal'] ?? null)) {
                    $work->error = (new ErrorText($projectRoot))->error($answer['fatal']);
                } elseif (!is_array($answer) || $exitCode !== 0) {
                    $work->error = 'The process ended with code ' . $exitCode . ': ' . trim((string) @file_get_contents($children[$key]->stderrFile));
                }
                $done[$key] = $work;
            });
        } finally {
            foreach (glob($workDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($workDir);
        }
        return array_values($done);
    }
}
