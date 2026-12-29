<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Support;

use Baja\Push\Settings;
use Propel\Runtime\Connection\ConnectionInterface;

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

    private static ?self $running = null;
    /** @var resource */
    private $server;
    public readonly string $url;

    private function __construct()
    {
        $port = random_int(20_000, 40_000);
        $this->url = "http://127.0.0.1:$port";
        $this->server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake-push-service.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['PHP_CLI_SERVER_WORKERS' => '6'] + getenv()
        );
        register_shutdown_function(fn() => $this->stop());
        for ($i = 0; $i < 100 && @file_get_contents("$this->url/count") === false; $i++) {
            usleep(50_000);
        }
    }

    /** The one of this run of the tests; it starts the first time. */
    public static function start(): self
    {
        self::$running ??= new self();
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

    private function stop(): void
    {
        // Its workers are children of its own, in the same group of processes only by chance.
        $pid = proc_get_status($this->server)['pid'];
        exec("pkill -P $pid");
        proc_terminate($this->server);
        self::$running = null;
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
