<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Support;

use Baja\Push\Settings;
use Propel\Runtime\Connection\ConnectionInterface;
use RuntimeException;

/**
 * Made-up phones, and the push service that serves them
 * (fake-push-service.php, which this starts on this machine).
 *
 * No real phone and no real push service has any part in these tests.
 */
final class PushWorld
{
    /** The pair of .env.example: the private key is the number 1. */
    public const PRIVATE_KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAE';
    /** Another pair, of "another environment": the number 2. */
    public const OTHER_PRIVATE_KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAI';

    /** How long the service has to start answering, in seconds. It usually needs a tenth of one. */
    private const PATIENCE = 5.0;

    private static ?self $running = null;

    /** @param resource $server its process */
    private function __construct(public readonly string $url, private $server)
    {
        register_shutdown_function(fn() => $this->stop());
    }

    /**
     * Starts the push service on the first of these ports that works.
     *
     * A port may be taken: by a server, or by the near end of a connection,
     * such as the tests' own to MySQL. The service cannot start there, and
     * without it every test fails for a reason that looks like something else.
     *
     * @param list<int> $ports
     */
    public static function onOneOf(array $ports): self
    {
        $problems = [];
        foreach ($ports as $port) {
            $started = self::startOn($port);
            if (!is_string($started)) {
                return new self("http://127.0.0.1:$port", $started);
            }
            $problems[] = "port $port: $started";
        }
        throw new RuntimeException("The tests' push service (fake-push-service.php) did not start.\n" . implode("\n", $problems));
    }

    /** @return resource|string the process, already answering, or why there is none */
    private static function startOn(int $port)
    {
        // Somebody else's server there could answer in place of ours.
        $other = @fsockopen('127.0.0.1', $port, timeout: 1);
        if ($other !== false) {
            fclose($other);
            return 'another program answers there';
        }
        $output = tmpfile();
        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake-push-service.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => $output],
            $pipes,
            null,
            ['PHP_CLI_SERVER_WORKERS' => '6'] + getenv()
        );
        $askWithin = stream_context_create(['http' => ['timeout' => 1]]);
        $until = microtime(true) + self::PATIENCE;
        // With its port taken, PHP says so and ends at once.
        while (proc_get_status($server)['running'] && microtime(true) < $until) {
            if (@file_get_contents("http://127.0.0.1:$port/count", false, $askWithin) !== false) {
                return $server;
            }
            usleep(50_000);
        }
        $why = proc_get_status($server)['running'] ? 'no answer in ' . self::PATIENCE . ' s' : 'it ended by itself';
        self::end($server);
        rewind($output);
        return trim("$why. " . stream_get_contents($output));
    }

    /** @return list<int> ten to try, below those Linux gives to connections (from 32768 on) */
    private static function somePorts(): array
    {
        return array_map(static fn(): int => random_int(20_000, 32_000), range(1, 10));
    }

    /** The one of this run of the tests; it starts the first time. */
    public static function start(): self
    {
        self::$running ??= self::onOneOf(self::somePorts());
        self::$running->ask('/reset', []);
        self::env('ENV', 'dev');
        self::env('PUSH_FAKE_SERVICE', self::$running->url);
        return self::$running;
    }

    /** Baja\Util\Env looks in two places; both must say the same. */
    public static function env(string $name, ?string $value): void
    {
        putenv($value === null ? $name : "$name=$value");
        unset($_ENV[$name]);
    }

    public function stop(): void
    {
        self::end($this->server);
        if (self::$running === $this) {
            self::$running = null;
        }
    }

    /** @param resource $server */
    private static function end($server): void
    {
        ['running' => $isRunning, 'pid' => $pid] = proc_get_status($server);
        if (!$isRunning) {
            return;
        }
        // Its workers are children of its own, in the same group of processes only by chance.
        exec("pkill -P $pid");
        proc_terminate($server);
    }

    public static function settings(string $mode = Settings::REAL, string $privateKey = self::PRIVATE_KEY): Settings
    {
        return new Settings($mode, self::publicKeyOf($privateKey), $privateKey, 'mailto:contato@example.com');
    }

    /**
     * A phone that turned notifications on, straight into the database.
     *
     * @param string $how the way its push service behaves: see fake-push-service.php
     * @param list<array{string, int}> $follows [event, team], team 0 for the event in general
     * @return int its id
     */
    public function phone(ConnectionInterface $con, string $how = 'ok', array $follows = [], ?Settings $settings = null, bool $receivesForReal = false): int
    {
        $browser = $this->browser($how);
        $settings ??= self::settings();
        $con->prepare(
            "INSERT INTO push_aparelho (programa_id, endereco_hash, endereco, p256dh, auth, servico, par, criado_em, visto_em, de_verdade)
             VALUES ('BAJA', ?, ?, ?, ?, 'teste', ?, ?, ?, ?)"
        )->execute([hash('sha256', $browser['address'], true), $browser['address'], $browser['p256dh'], $browser['auth'], $settings->pair(), self::now(), self::now(), (int) $receivesForReal]);
        $id = (int) $con->lastInsertId();
        foreach ($follows as [$event, $team]) {
            $con->prepare('INSERT INTO push_segue (evento_id, equipe_id, aparelho_id) VALUES (?, ?, ?)')->execute([$event, $team, $id]);
        }
        $this->names[$id] = $browser['id'];
        return $id;
    }

    /** @var array<int, string> phone => its name at the push service */
    private array $names = [];

    /**
     * What a browser has after it subscribes: an address and two keys.
     *
     * @return array{id: string, address: string, p256dh: string, auth: string}
     */
    public function browser(string $how = 'ok'): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $private = self::base64url(str_pad(openssl_pkey_get_details($key)['ec']['d'], 32, "\0", STR_PAD_LEFT));
        $device = ['id' => bin2hex(random_bytes(8)), 'private' => $private, 'auth' => self::base64url(random_bytes(16))];
        $this->ask('/devices', $device);
        return [
            'id' => $device['id'],
            'address' => "$this->url/send/$how/{$device['id']}",
            'p256dh' => self::publicKeyOf($private),
            'auth' => $device['auth'],
        ];
    }

    /** @return list<array<string, mixed>> what this phone received, decrypted */
    public function received(int|string $phone): array
    {
        return $this->ask('/messages/' . (is_int($phone) ? $this->names[$phone] : $phone));
    }

    /** How many requests reached the push service, whatever it answered. */
    public function requests(): int
    {
        return $this->ask('/count');
    }

    public function ask(string $path, ?array $body = null): mixed
    {
        $options = $body === null ? [] : ['http' => ['method' => 'POST', 'content' => json_encode($body), 'header' => 'Content-Type: application/json']];
        return json_decode((string) file_get_contents($this->url . $path, false, stream_context_create($options)), true);
    }

    public static function publicKeyOf(string $private): string
    {
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => base64_decode(strtr($private, '-_', '+/'))]]);
        $ec = openssl_pkey_get_details($key)['ec'];
        return self::base64url("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function now(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
