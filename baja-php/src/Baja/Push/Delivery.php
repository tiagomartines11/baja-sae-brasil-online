<?php
declare(strict_types=1);

namespace Baja\Push;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Multiplexing;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The requests to the push services: many at once, none waiting for another.
 *
 *     $delivery->send($row);        starts one
 *     $results = $delivery->tick(); lets them advance, returns what is over
 *
 * A host that keeps failing is left alone for a while, so that a message to
 * 5,000 devices does not make 5,000 requests that will time out. Each host
 * counts for itself: one that does not exist holds up no other.
 */
final class Delivery
{
    private const CONNECT_SECONDS = 3;
    /** This many failures in a row, and the host rests. */
    private const FAILURES_TO_PAUSE = 10;
    private const PAUSE_MS = 30_000;
    /** How long tick() waits for something to happen. */
    private const TICK_SECONDS = 0.05;

    private CurlMultiHandler $handler;
    private Client $client;
    private int $inFlight = 0;
    /** @var list<Result> */
    private array $over = [];
    /** @var array<string, int> host => failures in a row */
    private array $failures = [];
    /** @var array<string, int> host => until when */
    private array $paused = [];
    /** @var array<string, true> what the log has already */
    private array $said = [];

    /**
     * @param \Closure(): int $nowMs
     * @param \Closure(string): void $log
     */
    public function __construct(
        private Encryptor $encryptor,
        private int $timeoutSeconds,
        private \Closure $nowMs,
        private \Closure $log,
    ) {
        $this->handler = new CurlMultiHandler(['select_timeout' => self::TICK_SECONDS]);
        $this->client = new Client(['handler' => HandlerStack::create($this->handler)]);
    }

    public function inFlight(): int
    {
        return $this->inFlight;
    }

    /** @param array<string, mixed> $row from Outbox::claim() */
    public function send(array $row): void
    {
        $service = Address::service((string) $row['endereco']);
        if ($service === null) {
            $this->say($row, 'an address that is not of a known push service; not sent');
            $this->end($row, Outcome::OUR_MISTAKE);
            return;
        }
        try {
            $request = $this->encryptor->request($row, ($this->nowMs)());
        } catch (Throwable $error) {
            $this->say($row, 'could not be encrypted: ' . $error->getMessage());
            $this->end($row, Outcome::OUR_MISTAKE);
            return;
        }
        $this->inFlight++;
        $this->client->sendAsync($request, [
            // An address of theirs could otherwise send us anywhere.
            'allow_redirects' => false,
            'http_errors' => false,
            'connect_timeout' => self::CONNECT_SECONDS,
            'timeout' => $this->timeoutSeconds,
            // One connection carries all the messages to a service.
            ...($service === Address::FAKE ? [] : ['version' => 2.0, 'multiplex' => Multiplexing::WAIT]),
        ])->then(
            function (ResponseInterface $response) use ($row): void {
                $this->inFlight--;
                $status = $response->getStatusCode();
                $outcome = Outcome::ofStatus($status);
                if ($outcome === Outcome::OUR_MISTAKE || $outcome === Outcome::TRY_AGAIN) {
                    $this->say($row, "refused with $status: " . substr((string) $response->getBody(), 0, 500));
                }
                $this->end($row, $outcome, self::retryAfterMs($response->getHeaderLine('Retry-After'), ($this->nowMs)()));
            },
            function (Throwable $error) use ($row): void {
                $this->inFlight--;
                $this->say($row, 'no answer: ' . $error->getMessage());
                $this->end($row, Outcome::TRY_AGAIN);
            }
        );
    }

    /** @return list<Result> */
    public function tick(): array
    {
        if ($this->inFlight > 0) {
            $this->handler->tick();
        }
        [$over, $this->over] = [$this->over, []];
        return $over;
    }

    /** @return list<string> the hosts that are being left alone */
    public function paused(): array
    {
        $now = ($this->nowMs)();
        $this->paused = array_filter($this->paused, static fn(int $until): bool => $until > $now);
        return array_keys($this->paused);
    }

    /** @param array<string, mixed> $row */
    private function end(array $row, Outcome $outcome, int $retryAfterMs = 0): void
    {
        $host = Address::host((string) $row['endereco']);
        if ($outcome === Outcome::TRY_AGAIN) {
            $this->failures[$host] = ($this->failures[$host] ?? 0) + 1;
            if ($this->failures[$host] >= self::FAILURES_TO_PAUSE) {
                // From zero: after the pause, ten more tell whether it is back.
                $this->failures[$host] = 0;
                $this->paused[$host] = ($this->nowMs)() + self::PAUSE_MS;
                ($this->log)("$host keeps failing: nothing is sent to it for " . intdiv(self::PAUSE_MS, 1000) . ' s');
            }
        } else {
            unset($this->failures[$host]);
        }
        $this->over[] = new Result(
            (int) $row['mensagem_id'],
            (int) $row['aparelho_id'],
            (string) $row['servico'],
            $outcome,
            (int) $row['tentativas'] + 1,
            (int) $row['vale_ate'],
            $retryAfterMs,
        );
    }

    /**
     * Once for each message, service and reason: 5,000 equal lines help nobody.
     *
     * @param array<string, mixed> $row
     */
    private function say(array $row, string $what): void
    {
        $line = "message {$row['mensagem_id']}, {$row['servico']}: " . Address::hide($what);
        $key = "{$row['mensagem_id']} {$row['servico']} " . substr($what, 0, 20);
        if (!isset($this->said[$key])) {
            $this->said[$key] = true;
            ($this->log)($line);
        }
    }

    /** Seconds, or a date. */
    private static function retryAfterMs(string $header, int $nowMs): int
    {
        if (ctype_digit($header)) {
            return 1000 * min((int) $header, 86_400);
        }
        $date = $header === '' ? false : strtotime($header);
        return $date === false ? 0 : max(0, $date * 1000 - $nowMs);
    }
}
