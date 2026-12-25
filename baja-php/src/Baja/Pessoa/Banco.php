<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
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

    /** All of $trabalho or none of it. */
    public function transacao(callable $trabalho): mixed
    {
        $this->con->beginTransaction();
        try {
            $resultado = $trabalho();
            $this->con->commit();
            return $resultado;
        } catch (Throwable $e) {
            $this->con->rollBack();
            throw $e;
        }
    }

    /** "?, ?, ?" for an IN (...) list. */
    public static function marcas(array $valores): string
    {
        return implode(', ', array_fill(0, count($valores), '?'));
    }

    private function rodar(string $sql, #[\SensitiveParameter] array $valores): mixed
    {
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
