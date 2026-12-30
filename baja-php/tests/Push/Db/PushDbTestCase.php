<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Kind;
use Baja\Push\Notifications;
use Baja\Push\Settings;
use Baja\Push\Wake;
use Baja\Push\Worker;
use Baja\Tests\Push\Support\PushWorld;
use Baja\Tests\Rbac\Db\RbacDbTestCase;
use PDO;

/**
 * Base of the phone notifications' database tests (BAJAAPP-153).
 *
 * FOR SOMEONE NEW TO THIS
 *
 * A visitor turns notifications on in the app, and chooses an event and some
 * teams. From then on their browser has an address at a "push service" (of
 * Google, Apple...), and whatever we send there appears on the phone.
 *
 * The site never sends anything itself. It writes the message to a table
 * (Baja\Push\Notifications), and another program, the worker
 * (Baja\Push\Worker), finds out whom it is for and sends it.
 *
 * THE MADE-UP WORLD
 *
 *   - Events, from RbacDbTestCase: 96BR (Baja), 96SU (Baja, region South) and
 *     96AR (another competition), all in 2099. 96BR and 96SU have the teams 7
 *     and 12.
 *   - Phones, made with $this->phones->phone(). Each has a real key, so its
 *     messages are really encrypted.
 *   - A push service on this machine, that checks and decrypts them:
 *     Support/fake-push-service.php. Its answers can be told: refuse, be
 *     slow, be down.
 *
 * The worker runs inside the test: work() lets it do everything there is to
 * do now. $this->ahead moves its clock forward, in milliseconds, so that
 * nobody has to wait ten seconds to see what happens after ten seconds.
 *
 * HOW TO RUN
 *
 *     docker compose stop push-worker      (or it takes the tests' messages)
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite push-db
 */
abstract class PushDbTestCase extends RbacDbTestCase
{
    protected const SECOND = 1000;
    protected const MINUTE = 60_000;

    protected PushWorld $phones;
    protected Notifications $notifications;
    /** How far the worker's clock is ahead of the real one. */
    protected int $ahead = 0;
    /** @var list<string> what the worker wrote to its log */
    protected array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->removePush();
        foreach (['96BR', '96SU', '96AR'] as $event) {
            foreach ([7, 12] as $team) {
                $this->con->prepare("INSERT INTO equipe (evento_id, equipe_id, escola, equipe, presente) VALUES (?, ?, 'Escola de teste', ?, 1)")
                    ->execute([$event, $team, "Equipe $team"]);
            }
        }
        $this->phones = PushWorld::start();
        $this->notifications = new Notifications($this->con);
    }

    protected function tearDown(): void
    {
        if (isset($this->phones)) {
            $this->removePush();
            // What a test wrote to the environment is not for the next one.
            foreach (['PUSH_MODO', 'PUSH_VAPID_PUBLIC_KEY', 'PUSH_VAPID_PRIVATE_KEY', 'PUSH_CONTACT'] as $name) {
                PushWorld::env($name, null);
            }
            PushWorld::env('ENV', 'dev');
        }
        parent::tearDown();
    }

    private function removePush(): void
    {
        $this->con->exec("DELETE FROM push_mensagem WHERE aparelho_id IN (SELECT id FROM push_aparelho WHERE servico = 'teste') OR evento_id IN ('96BR','96SU','96SE','96AR','96FA')");
        $this->con->exec("DELETE FROM push_aparelho WHERE servico IN ('teste', 'outro') OR endereco LIKE '%/zz-teste-%'");
    }

    /** The organisers write something; anything not said is the usual. */
    protected function send(Audience $to, string $title = 'Título', Kind $kind = Kind::GENERAL, ?int $lastsMs = null): int
    {
        $now = $this->now();
        return $this->notifications->send($to, $title, 'Texto', '/resultados?evt=96BR', $kind, $lastsMs === null ? null : $now + $lastsMs, nowMs: $now);
    }

    protected function worker(?Settings $settings = null, string $process = Worker::GENERAL): Worker
    {
        return new Worker(
            $process, $this->con, $settings ?? PushWorld::settings(), new Wake(),
            function (string $line): void {
                $this->log[] = $line;
            },
            nowMs: $this->now(...),
        );
    }

    /** The worker does everything that can be done now. */
    protected function work(?Settings $settings = null, ?Worker $worker = null): void
    {
        $worker ??= $this->worker($settings);
        for ($i = 0; $worker->work(); $i++) {
            $this->assertLessThan(5000, $i, 'the worker never finishes');
        }
        foreach ($this->log as $line) {
            // The push service on this machine says why it refused a message.
            $this->assertStringNotContainsString('"broken"', $line);
        }
    }

    protected function now(): int
    {
        return Notifications::nowMs() + $this->ahead;
    }

    /** @return list<string> the titles this phone received */
    protected function titles(int $phone): array
    {
        return array_column($this->phones->received($phone), 'title');
    }

    /** @return array<string, mixed> a message, as the history has it */
    protected function message(int $id): array
    {
        return $this->rows('SELECT * FROM push_mensagem WHERE id = ?', [$id])[0];
    }

    /** What became of a message: only the counts that are not zero. */
    protected function counts(int $id): array
    {
        $counts = array_intersect_key($this->message($id), array_flip(['aparelhos', 'entregues', 'capturados', 'outro_par', 'removidos', 'falharam', 'descartados']));
        return array_filter(array_map(intval(...), $counts));
    }

    protected function exists(int $phone): bool
    {
        return $this->rows('SELECT 1 FROM push_aparelho WHERE id = ?', [$phone]) !== [];
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql, array $values = []): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
