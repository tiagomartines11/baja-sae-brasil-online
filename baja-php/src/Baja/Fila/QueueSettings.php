<?php
declare(strict_types=1);

namespace Baja\Fila;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\NodeLifecycle;
use Baja\Rbac\SystemClock;
use DateTimeImmutable;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The settings of an event's queues: creating, changing and deleting them.
 *
 * Values are checked by validate(), whose messages go to the form. As with
 * the numbers, a change is refused when somebody else saved in between.
 */
final class QueueSettings
{
    /** fila.fila_id has four digits. */
    private const LAST_ID = 9999;
    private const LONGEST_WAIT = 36_000;

    public function __construct(
        private ConnectionInterface $con,
        private Clock $clock = new SystemClock(),
    ) {
    }

    public static function forRequest(): self
    {
        return new self(Propel::getWriteConnection('resultados'));
    }

    /** What the form starts with for a new queue. @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'name' => '',
            'mode' => Schedule::WORDS[Schedule::CLOSED],
            'opens_at' => null,
            'closes_at' => null,
            'allows_swap' => true,
            'allows_multiple' => false,
            'calls_while_waiting' => true,
            'wait_seconds' => 120,
        ];
    }

    /** @return ?array<string, mixed> the settings, and "seen", to send back with a change */
    public function read(string $eventoId, int $filaId): ?array
    {
        $queue = Queue::find($this->con, $eventoId, $filaId);
        return $queue === null ? null : self::describe($queue);
    }

    /** @return list<array<string, mixed>> */
    public function all(string $eventoId): array
    {
        $statement = $this->con->prepare('SELECT f.*, (SELECT COUNT(*) FROM senha s WHERE s.evento_id = f.evento_id AND s.fila_id = f.fila_id) AS senhas FROM fila f WHERE evento_id = ? ORDER BY fila_id');
        $statement->execute([$eventoId]);
        return array_map(static fn(array $row): array => ['id' => (int) $row['fila_id']]
            + self::describe(Queue::fromRow($row, '', false, false)) + ['numbers_given' => (int) $row['senhas']], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $values as defaults()
     * @return array<string, string> what is wrong, by field, in Portuguese; empty when nothing is
     */
    public static function validate(array $values): array
    {
        $wrong = [];
        $name = $values['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            $wrong['name'] = 'Dê um nome à fila.';
        } elseif (mb_strlen(trim($name)) > 45) {
            $wrong['name'] = 'Use no máximo 45 letras.';
        } elseif (!self::fitsColumn($name)) {
            $wrong['name'] = 'Use só letras, números e pontuação, sem emojis.';
        }

        $mode = array_search($values['mode'] ?? null, Schedule::WORDS, true);
        if ($mode === false) {
            $wrong['mode'] = 'Escolha quando a fila abre.';
        }
        $times = [];
        foreach (['opens_at', 'closes_at'] as $field) {
            $times[$field] = self::time($values[$field] ?? null);
            if ($times[$field] === null && ($values[$field] ?? null) !== null) {
                $wrong[$field] = 'Data ou hora inválida.';
            }
        }
        if ($mode === Schedule::OPENS_LATER && !isset($wrong['opens_at'])) {
            if ($times['opens_at'] === null) {
                $wrong['opens_at'] = 'Diga quando a fila abre.';
            } elseif ($times['closes_at'] !== null && $times['closes_at'] <= $times['opens_at']) {
                $wrong['closes_at'] = 'O fechamento tem que ser depois da abertura.';
            }
        }
        if ($mode === Schedule::CLOSES_LATER && $times['closes_at'] === null && !isset($wrong['closes_at'])) {
            $wrong['closes_at'] = 'Diga quando a fila fecha.';
        }

        foreach (['allows_swap', 'allows_multiple', 'calls_while_waiting'] as $field) {
            if (!is_bool($values[$field] ?? null)) {
                $wrong[$field] = 'Escolha sim ou não.';
            }
        }
        $wait = $values['wait_seconds'] ?? null;
        if ($wait !== null && (!is_int($wait) || $wait < 10 || $wait > self::LONGEST_WAIT)) {
            $wrong['wait_seconds'] = 'Use de 10 a ' . self::LONGEST_WAIT . ' segundos, ou deixe vazio para não ter limite.';
        }
        return $wrong;
    }

    /**
     * @param array<string, mixed> $values that validate() accepted
     * @return int the new queue's id in its event
     */
    public function create(string $eventoId, array $values, Actor $actor): int
    {
        $this->con->beginTransaction();
        try {
            // Two queues created together wait for each other here.
            $this->run('SELECT evento_id FROM evento WHERE evento_id = ? FOR UPDATE', [$eventoId]);
            QueueChange::holdEventOf($eventoId);
            // Above every id ever used, also by a deleted queue: a team's
            // access code names the queue by its id, and must not open another one.
            $id = 1 + (int) $this->run(
                'SELECT GREATEST(
                    COALESCE((SELECT MAX(fila_id) FROM fila WHERE evento_id = ?), 0),
                    COALESCE((SELECT MAX(fila_id) FROM senha WHERE evento_id = ?), 0),
                    COALESCE((SELECT MAX(fila_id) FROM fila_historico WHERE evento_id = ?), 0))',
                [$eventoId, $eventoId, $eventoId]
            )->fetchAll(PDO::FETCH_COLUMN)[0];
            if ($id > self::LAST_ID) {
                throw new Refused(Refused::NOT_ALLOWED, 'Este evento não aceita mais filas.');
            }
            $columns = self::columns($values);
            $this->run(
                'INSERT INTO fila (evento_id, fila_id, ' . implode(', ', array_keys($columns)) . ') VALUES (?, ?' . str_repeat(', ?', count($columns)) . ')',
                [$eventoId, $id, ...array_values($columns)]
            );
            $this->record($eventoId, $id, $actor, History::CREATED, $columns);
            $this->con->commit();
            return $id;
        } catch (\Throwable $error) {
            $this->con->rollBack();
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $values that validate() accepted
     * @param string $seen from the settings the person changed
     * @throws Refused
     */
    public function update(string $eventoId, int $filaId, array $values, string $seen, Actor $actor): void
    {
        QueueChange::run($this->con, $this->clock, $eventoId, $filaId, static function (QueueChange $change) use ($values, $seen, $actor): void {
            $change->holdEvent();
            if (self::describe($change->queue)['seen'] !== $seen) {
                throw new Refused(Refused::CHANGED, 'Outra pessoa mudou esta fila enquanto você editava. Confira e salve de novo.');
            }
            $columns = self::columns($values);
            $before = $change->sql('SELECT * FROM fila WHERE evento_id = ? AND fila_id = ?', [$change->queue->eventoId, $change->queue->id])->fetchAll(PDO::FETCH_ASSOC)[0];
            $changed = [];
            foreach ($columns as $column => $value) {
                if ((string) $before[$column] !== (string) $value) {
                    $changed[$column] = [$before[$column], $value];
                }
            }
            if ($changed === []) {
                return;
            }
            $change->sql(
                'UPDATE fila SET ' . implode(', ', array_map(static fn(string $column): string => "$column = ?", array_keys($columns))) . ' WHERE evento_id = ? AND fila_id = ?',
                [...array_values($columns), $change->queue->eventoId, $change->queue->id]
            );
            $change->record($actor, History::CONFIGURED, null, null, null, null, $changed);
        });
    }

    /**
     * Only a queue that never gave a number: the numbers are the record of who
     * was attended. The access of its managers goes with it. One that the
     * volunteers use is not deleted either (Baja\Voluntario\EmUso says why).
     *
     * @throws Refused
     */
    public function delete(string $eventoId, int $filaId, Actor $actor, NodeLifecycle $lifecycle): void
    {
        try {
            $lifecycle->deleteFila((int) $actor->userId, $eventoId, $filaId, function () use ($eventoId, $filaId, $actor): void {
                Queue::lock($this->con, $eventoId, $filaId) ?? throw Refused::noSuchQueue();
                QueueChange::holdEventOf($eventoId);
                // A locking read sees numbers given while this waited.
                if ($this->run('SELECT senha FROM senha WHERE evento_id = ? AND fila_id = ? LIMIT 1 FOR UPDATE', [$eventoId, $filaId])->fetchAll() !== []) {
                    throw new Refused(Refused::HAS_NUMBERS, 'Esta fila já deu senhas e não pode ser apagada. Feche-a.');
                }
                $this->record($eventoId, $filaId, $actor, History::DELETED, []);
                $this->run('DELETE FROM fila WHERE evento_id = ? AND fila_id = ?', [$eventoId, $filaId]);
            });
        } catch (Recusado $inUse) {
            throw new Refused(Refused::IN_USE, $inUse->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private static function describe(Queue $queue): array
    {
        $time = static fn(?DateTimeImmutable $time): ?string => $time?->format('Y-m-d\TH:i');
        $values = [
            'name' => $queue->name,
            'mode' => Schedule::WORDS[$queue->schedule->mode] ?? Schedule::WORDS[Schedule::CLOSED],
            'opens_at' => $time($queue->schedule->opens),
            'closes_at' => $time($queue->schedule->closes),
            'allows_swap' => $queue->allowsSwap,
            'allows_multiple' => $queue->allowsMultiple,
            'calls_while_waiting' => $queue->callsWhileWaiting,
            'wait_seconds' => $queue->waitSeconds,
        ];
        return $values + ['seen' => hash('xxh128', json_encode($values, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))];
    }

    /** @param array<string, mixed> $values @return array<string, mixed> columns of `fila` */
    private static function columns(array $values): array
    {
        $time = static fn(mixed $value): ?string => self::time($value)?->format('Y-m-d H:i:s');
        return [
            'nome' => trim($values['name']),
            'status' => (int) array_search($values['mode'], Schedule::WORDS, true),
            'abertura_programada' => $time($values['opens_at'] ?? null),
            'fechamento_programado' => $time($values['closes_at'] ?? null),
            'permite_troca' => (int) $values['allows_swap'],
            'permite_multiplas' => (int) $values['allows_multiple'],
            'permite_chamada_espera' => (int) $values['calls_while_waiting'],
            'tempo_espera' => $values['wait_seconds'] ?? null,
        ];
    }

    /** "2027-03-31T08:00", as a form's date and time field sends it, on the site's clock. */
    private static function time(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        return $time !== false && $time->format('Y-m-d\TH:i') === $value ? $time : null;
    }

    /** The column is latin1, which for MySQL is Windows-1252. */
    public static function fitsColumn(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && mb_convert_encoding(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') === $text;
    }

    /** @param array<string, mixed> $details */
    private function record(string $eventoId, int $filaId, Actor $actor, string $action, array $details): void
    {
        $this->run(
            'INSERT INTO fila_historico (evento_id, fila_id, quando, user_id, usuario, acao, detalhes) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$eventoId, $filaId, QueueChange::milliseconds($this->clock->now()), $actor->userId, $actor->name, $action,
                $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
        );
    }

    /** @param list<mixed> $values */
    private function run(string $sql, array $values): \PDOStatement|\Propel\Runtime\Connection\StatementInterface
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
}
