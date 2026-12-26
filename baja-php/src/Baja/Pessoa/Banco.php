<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Plain SQL for the tables about people (BAJAAPP-119), on Propel's own
 * connection.
 *
 * WHY NOT THE CONNECTION DIRECTLY: when MySQL refuses a duplicate it quotes
 * the value ("Duplicate entry 'ana@example.org' for key..."), and the API
 * logs the message of an uncaught error. Here every error becomes a Recusado
 * with the SQLSTATE only, and the original is dropped on purpose, not even
 * kept as "previous".
 */
final class Banco
{
    /** How many times transacao() starts again after a deadlock, before giving up. */
    private const REPETICOES = 3;
    /** MySQL's own number for a deadlock. */
    private const IMPASSE = 1213;

    /** Inside the outermost transacao(), the one that can start again. */
    private bool $repetivel = false;
    /** MySQL ended that transaction because of a deadlock: nothing it wrote is there any more. */
    private bool $impasse = false;

    public function __construct(public readonly ConnectionInterface $con)
    {
    }

    public static function daAplicacao(): self
    {
        return new self(Propel::getWriteConnection('resultados'));
    }

    /** @return list<array<string, mixed>> */
    public function linhas(string $sql, #[\SensitiveParameter] array $valores = []): array
    {
        return $this->rodar($sql, $valores)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null the first row */
    public function linha(string $sql, #[\SensitiveParameter] array $valores = []): ?array
    {
        return $this->linhas($sql, $valores)[0] ?? null;
    }

    /** @return list<mixed> the first column of every row */
    public function coluna(string $sql, #[\SensitiveParameter] array $valores = []): array
    {
        return $this->rodar($sql, $valores)->fetchAll(PDO::FETCH_COLUMN);
    }

    /** The first column of the first row, or null when there is no row. */
    public function valor(string $sql, #[\SensitiveParameter] array $valores = []): mixed
    {
        return $this->coluna($sql, $valores)[0] ?? null;
    }

    /** @return int how many rows it changed */
    public function executar(string $sql, #[\SensitiveParameter] array $valores = []): int
    {
        return $this->rodar($sql, $valores)->rowCount();
    }

    /**
     * @param array<string, mixed> $valores column => value; column names come from the code, never from outside
     * @return int the new row's AUTO_INCREMENT id (0 for a table without one)
     */
    public function inserir(string $tabela, #[\SensitiveParameter] array $valores): int
    {
        $colunas = implode(', ', array_map(static fn(string $c) => "`$c`", array_keys($valores)));
        $marcas = implode(', ', array_fill(0, count($valores), '?'));
        $this->rodar("INSERT INTO `$tabela` ($colunas) VALUES ($marcas)", array_values($valores));
        return (int) $this->con->lastInsertId();
    }

    /**
     * All of $trabalho or none of it.
     *
     * IT MAY RUN MORE THAN ONCE. When two transactions each wait for a row the
     * other one holds (a deadlock: two people sending a form at the same
     * instant is enough), MySQL cancels one of them completely. Then
     * $trabalho starts again from the beginning, up to 3 times. So it must do
     * nothing outside the database: no e-mail (the queue is a table), no
     * file, no adding to a variable of whoever called.
     *
     * Only the outermost one starts again: one inside another cannot, because
     * what was written before it is gone too. The same when a command opened
     * the transaction itself, to undo everything in a simulation.
     *
     * $concorrida is for what many people do at the same instant, as sending
     * a form. "DELETE the old answers" that finds none normally locks the
     * empty place where they would be, and that is where everybody else's
     * new rows go. With it (READ COMMITTED) only rows that exist are locked,
     * so people do not stop each other. The price: two reads in $trabalho may
     * see different moments. Not for work that needs one picture of
     * everything, as running a selection.
     */
    public function transacao(callable $trabalho, bool $concorrida = false): mixed
    {
        if ($this->con->inTransaction()) {
            return $this->umaVez($trabalho);
        }
        for ($repeticoes = 0; ; $repeticoes++) {
            [$this->repetivel, $this->impasse] = [true, false];
            try {
                if ($concorrida) {
                    $this->con->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'); // Only the next one.
                }
                return $this->umaVez($trabalho);
            } catch (Throwable $e) {
                $this->encerrar();
                if ($repeticoes === self::REPETICOES || !($this->impasse || self::numeroDoErro($e) === self::IMPASSE)) {
                    throw $e;
                }
            } finally {
                [$this->repetivel, $this->impasse] = [false, false];
            }
            usleep(random_int(5_000, 40_000) * ($repeticoes + 1)); // So that the same two do not meet again.
        }
    }

    private function umaVez(callable $trabalho): mixed
    {
        $this->con->beginTransaction();
        try {
            $resultado = $trabalho();
            $this->exigirViva(); // Somebody inside may have caught the error and gone on.
            $this->con->commit();
            return $resultado;
        } catch (Throwable $e) {
            $this->con->rollBack();
            throw $e;
        }
    }

    /**
     * After a deadlock, Propel may still count a transaction that MySQL has
     * already ended, and rollBack() then does nothing. Left like that, the
     * next beginTransaction() would not begin one, and every write after it
     * would stay even if something failed.
     */
    private function encerrar(): void
    {
        while ($this->con instanceof ConnectionWrapper && $this->con->isInTransaction()) {
            if (!$this->con->inTransaction()) {
                $this->con->exec('START TRANSACTION');
            }
            $this->con->rollBack();
        }
    }

    /** @throws Recusado once MySQL ended the transaction: from then on each write would stay by itself, half of the work */
    private function exigirViva(): void
    {
        if ($this->impasse) {
            throw new Recusado(Recusado::BANCO, 'O banco cancelou a operação, porque outra mexia nos mesmos dados.');
        }
    }

    /** MySQL's number for the error behind this one, if there is one. */
    private static function numeroDoErro(Throwable $e): ?int
    {
        for ($causa = $e; $causa !== null; $causa = $causa->getPrevious()) {
            if ($causa instanceof \PDOException && isset($causa->errorInfo[1])) {
                return (int) $causa->errorInfo[1];
            }
        }
        return null;
    }

    /** "?, ?, ?" for an IN (...) list. */
    public static function marcas(array $valores): string
    {
        return implode(', ', array_fill(0, count($valores), '?'));
    }

    private function rodar(string $sql, #[\SensitiveParameter] array $valores): mixed
    {
        $this->exigirViva();
        $sqlstate = null;
        try {
            $comando = $this->con->prepare($sql);
            foreach (array_values($valores) as $i => $valor) {
                $comando->bindValue($i + 1, is_bool($valor) ? (int) $valor : $valor, match (true) {
                    $valor === null => PDO::PARAM_NULL,
                    is_int($valor), is_bool($valor) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                });
            }
            $comando->execute();
            return $comando;
        } catch (Throwable $e) {
            $this->impasse = $this->repetivel && self::numeroDoErro($e) === self::IMPASSE;
            for ($causa = $e; $causa !== null; $causa = $causa->getPrevious()) {
                if ($causa instanceof \PDOException) {
                    $sqlstate = (string) ($causa->errorInfo[0] ?? $causa->getCode());
                }
            }
        }
        preg_match('/(?:INTO|FROM|UPDATE)\s+`?(\w+)/i', $sql, $tabela);
        throw new Recusado(Recusado::BANCO, sprintf('O banco recusou a operação em %s (SQLSTATE %s).', $tabela[1] ?? '?', $sqlstate ?? 'desconhecido'));
    }
}
