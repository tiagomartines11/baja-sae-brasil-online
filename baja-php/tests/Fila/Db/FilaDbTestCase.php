<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Fila\Actor;
use Baja\Fila\QueueService;
use Baja\Fila\QueueView;
use Baja\Fila\Refused;
use Baja\Fila\Status;
use Baja\Tests\Rbac\Db\RbacDbTestCase;
use PDO;

/**
 * Base of the queues' database tests (BAJAAPP-149).
 *
 * FOR SOMEONE NEW TO THIS
 *
 * At an event, cars line up for an inspection by taking a number (senha) on
 * the phone. A manager at the door calls the numbers one by one. The rules of
 * who gets which number, and of what a manager may do, are in
 * Baja\Fila\QueueService. These tests use it on a real MySQL.
 *
 * THE MADE-UP WORLD
 *
 * Everything RbacDbTestCase makes, of which these tests use the event 96BR
 * (in the year 2099) with its queues 1 and 2, plus the cars 1 to 60 of that
 * event, called "Equipe 1" to "Equipe 60". Queue 1 starts open, with two
 * minutes for a called car to arrive and swapping allowed. It is all removed
 * after each test.
 *
 * The clock is the test's: it stands at 10:00:00 and moves only when a test
 * moves it. No phone notification leaves the machine: they stay in the queue
 * of phone notifications (push_mensagem), where NoticesTest looks at them.
 * tests/Push has the tests of how they are sent.
 *
 * HOW TO RUN
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite fila-db
 */
abstract class FilaDbTestCase extends RbacDbTestCase
{
    protected const EVENT = '96BR';
    protected const QUEUE = 1;

    protected QueueService $queues;
    protected QueueView $view;
    protected Actor $ana;
    protected Actor $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $team = $this->con->prepare("INSERT INTO equipe (evento_id, equipe_id, escola, equipe) VALUES ('96BR', ?, 'Escola de teste', ?)");
        for ($car = 1; $car <= 60; $car++) {
            $team->execute([$car, "Equipe $car"]);
        }
        $this->configure(['nome' => 'ICTS', 'status' => 1, 'tempo_espera' => 120, 'permite_troca' => 1]);
        $this->queues = new QueueService($this->con, $this->clock);
        $this->view = new QueueView($this->con, $this->clock);
        // Two managers at the door.
        $this->ana = new Actor($this->user('ana'), 'zzrbac_ana');
        $this->bruno = new Actor($this->user('bruno'), 'zzrbac_bruno');
    }

    protected function tearDown(): void
    {
        if (isset($this->con)) {
            $this->removeVolunteers();
        }
        parent::tearDown();
    }

    /**
     * The volunteers' people work at this queue: a round of theirs is this
     * event, and its activity "Fila de teste" points at the queue.
     */
    protected function volunteersUse(int $queue): void
    {
        foreach ([
            "INSERT INTO atividade_catalogo (programa_id, codigo, nome) VALUES ('BAJA', 'zzfila', 'Fila de teste')",
            "INSERT INTO voluntario_campanha (programa_id, codigo, nome, criado_em) VALUES ('BAJA', 'zzfila', 'Campanha de teste', '2099-01-01')",
            "INSERT INTO voluntario_rodada (campanha_id, evento_id, codigo, nome, conclusao, inicio, fim)
             SELECT campanha_id, '96BR', 'zzfila', 'Rodada de teste', 'presenca', '2099-03-10', '2099-03-12' FROM voluntario_campanha WHERE codigo = 'zzfila'",
            "INSERT INTO voluntario_atividade (rodada_id, evento_id, atividade_catalogo_id, fila_id)
             SELECT r.rodada_id, r.evento_id, k.atividade_catalogo_id, $queue FROM voluntario_rodada r JOIN atividade_catalogo k ON k.codigo = r.codigo WHERE r.codigo = 'zzfila'",
        ] as $sql) {
            $this->con->exec($sql);
        }
    }

    /** Before the event: MySQL refuses to delete one that the volunteers use. */
    private function removeVolunteers(): void
    {
        $this->con->exec("DELETE a FROM voluntario_atividade a JOIN voluntario_rodada r USING (rodada_id) WHERE r.codigo = 'zzfila'");
        $this->con->exec("DELETE FROM voluntario_rodada WHERE codigo = 'zzfila'");
        $this->con->exec("DELETE FROM voluntario_campanha WHERE codigo = 'zzfila'");
        $this->con->exec("DELETE FROM atividade_catalogo WHERE codigo = 'zzfila'");
    }

    /** Changes columns of the queue directly, as the starting point of a test. */
    protected function configure(array $columns): void
    {
        $set = implode(', ', array_map(static fn(string $column): string => "$column = ?", array_keys($columns)));
        $this->con->prepare("UPDATE fila SET $set WHERE evento_id = '96BR' AND fila_id = 1")->execute(array_values($columns));
    }

    /** Car $car takes a number, knowing the ones it has. */
    protected function take(int $car): int
    {
        return $this->queues->take(self::EVENT, self::QUEUE, $car, $this->openOf($car), new Actor(null, "equipe$car"));
    }

    /** A manager changes a number, knowing how it is now. */
    protected function set(int $number, Status $to, bool $asNext = false, ?Actor $by = null): void
    {
        $this->queues->setStatus(self::EVENT, self::QUEUE, $number, $to, $this->seen($number), $asNext, $by ?? $this->ana);
    }

    /** @return array<int, int> the car's open numbers, as its page would have them */
    protected function openOf(int $car): array
    {
        return array_column($this->view->forTeam(self::EVENT, self::QUEUE, $car)['numbers'], 'seen', 'number');
    }

    protected function seen(int $number): int
    {
        return (int) $this->row($number)['ts_status'];
    }

    /** @return array<string, mixed> the number, as stored */
    protected function row(int $number): array
    {
        return $this->rows('SELECT * FROM senha WHERE evento_id = ? AND fila_id = ? AND senha = ?', [self::EVENT, self::QUEUE, $number])[0];
    }

    protected function statusOf(int $number): Status
    {
        return Status::from((int) $this->row($number)['status']);
    }

    /** @return list<int> the numbers in line, first to last */
    protected function line(): array
    {
        return array_column($this->view->publicly(self::EVENT, self::QUEUE)['waiting'], 'number');
    }

    /** @return list<array<string, mixed>> the queue's history, oldest first */
    protected function history(): array
    {
        return $this->rows('SELECT * FROM fila_historico WHERE evento_id = ? AND fila_id = ? ORDER BY id', [self::EVENT, self::QUEUE]);
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql, array $values = []): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    protected function version(): int
    {
        return (int) $this->rows("SELECT versao FROM fila WHERE evento_id = '96BR' AND fila_id = 1")[0]['versao'];
    }

    /**
     * The action must be refused, for this reason, and must have changed
     * nothing at all: not the numbers, not the history, not the version.
     */
    protected function assertRefused(string $reason, callable $action): Refused
    {
        $everything = fn(): array => [
            $this->rows("SELECT * FROM senha WHERE evento_id = '96BR' ORDER BY fila_id, senha"),
            $this->rows("SELECT * FROM fila WHERE evento_id = '96BR' ORDER BY fila_id"),
            $this->rows("SELECT * FROM fila_aviso WHERE evento_id = '96BR' ORDER BY id"),
            count($this->history()),
        ];
        $before = $everything();
        try {
            $action();
        } catch (Refused $refused) {
            $this->assertSame($reason, $refused->reason);
            $this->assertSame($before, $everything(), 'a refused action changes nothing');
            return $refused;
        }
        $this->fail("expected to be refused: $reason");
    }
}
