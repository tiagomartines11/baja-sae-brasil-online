<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db\Support;

/**
 * Opens and submits juiz pages in a database test, as a logged-in user,
 * without a web server: each request runs the real page file in a PHP
 * process of its own (run-juiz-page.php explains how, and what stands in
 * for nginx and the forum). A process per request, because the pages call
 * exit, and because that is how php-fpm runs them: nothing carries over
 * from one request to the next but the database.
 *
 * Any PHP warning or error the page raises fails the test, with its text:
 * on the site it would be in the log, and the page may be broken.
 */
trait JuizPages
{
    /**
     * @param array<string, string> $query the address's ?a=b part
     * @return array{status: int, location: string, body: string, logged: string}
     */
    protected function openPage(string $event, string $page, string $username, array $query): array
    {
        return $this->runPage(['page' => $page, 'username' => $username, 'event' => $event, 'get' => $query, 'post' => []]);
    }

    /**
     * Sends a form the way a browser does: to $page?$query, with $fields.
     *
     * @param array<string, string> $query
     * @param array<string, string> $fields
     * @return array{status: int, location: string, body: string, logged: string}
     */
    protected function submitForm(string $event, string $page, string $username, array $query, array $fields): array
    {
        return $this->runPage(['page' => $page, 'username' => $username, 'event' => $event, 'get' => $query, 'post' => $fields]);
    }

    /**
     * Sends many forms AT THE SAME TIME, as judges do at an event: up to
     * $atOnce requests run side by side, each in a PHP process and with a
     * database connection of its own. (The site's php-fpm runs 8.)
     *
     * @param list<array{page: string, username: string, event: string, get: array<string, string>, post: array<string, string>}> $requests
     * @return list<array{status: int, location: string, body: string, logged: string}> the answers, in the same order
     */
    protected function runPagesTogether(array $requests, int $atOnce = 10): array
    {
        $running = [];
        $answers = [];
        $next = 0;
        while ($next < count($requests) || $running !== []) {
            while ($next < count($requests) && count($running) < $atOnce) {
                $out = (string)tempnam(sys_get_temp_dir(), 'pageout');
                $errors = (string)tempnam(sys_get_temp_dir(), 'pageerr');
                $process = proc_open(self::pageCommand($requests[$next]), [1 => ['file', $out, 'w'], 2 => ['file', $errors, 'w']], $pipes);
                $running[$next++] = [$process, $out, $errors];
            }
            usleep(2000);
            foreach ($running as $i => [$process, $out, $errors]) {
                if (proc_get_status($process)['running']) {
                    continue;
                }
                proc_close($process);
                $answers[$i] = $this->answerOf($requests[$i], (string)file_get_contents($out), (string)file_get_contents($errors));
                unlink($out);
                unlink($errors);
                unset($running[$i]);
            }
        }
        ksort($answers);
        return array_values($answers);
    }

    /** @return list<string> */
    protected static function pageCommand(array $request): array
    {
        return [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', __DIR__ . '/run-juiz-page.php', (string)json_encode($request)];
    }

    /** The form token a page printed (Baja\Auth\Csrf), to send back with the form. */
    protected function formTokenIn(string $html): string
    {
        $this->assertSame(1, preg_match('/name="_csrf" value="([0-9a-f]+)"/', $html, $found), 'the page has no form token');
        return $found[1];
    }

    /**
     * @param array<string, mixed> $request what run-juiz-page.php takes, and
     *        optionally warningsAllowed: true for a page known to raise PHP
     *        warnings, which are then in "errors" for the test to look at.
     * @return array{status: int, location: string, body: string, logged: string, errors: string}
     */
    protected function runPage(array $request): array
    {
        $process = proc_open(
            self::pageCommand($request),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process, 'could not start PHP for ' . $request['page']);
        $out = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return $this->answerOf($request, $out, $errors);
    }

    /** @return array{status: int, location: string, body: string, logged: string, errors: string} */
    private function answerOf(array $request, string $out, string $errors): array
    {
        $errors = trim($errors);
        if (empty($request['warningsAllowed'])) {
            $this->assertSame('', $errors, $request['page'] . ' raised PHP errors or warnings');
        }
        $answer = json_decode($out, true);
        $this->assertIsArray($answer, $request['page'] . ' did not finish normally; it printed: ' . substr($out, 0, 500));
        return $answer + ['errors' => $errors];
    }
}
