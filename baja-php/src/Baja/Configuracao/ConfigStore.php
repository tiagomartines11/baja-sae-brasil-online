<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Evento\EventLock;
use Baja\Model\Map\EventoTableMap;
use Baja\Model\Map\ProvaTableMap;
use Baja\Model\Map\ResultadoTableMap;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Reads and writes a config as TEXT.
 *
 * Going through PHP values, as the old pages do, can change what is written:
 * 2.0 becomes 2, for example. Here the text goes to MySQL as it is. (MySQL
 * then keeps the keys of each object in its own order, as it always did.)
 */
final class ConfigStore
{
    /** @param bool $lock keep anybody else from changing it until the transaction ends */
    public static function read(ConfigKind $kind, string $eventId, string $id, bool $lock = false): ?StoredConfig
    {
        $columns = [
            $kind === ConfigKind::Menu ? "'' AS nome" : 'nome',
            $kind === ConfigKind::Resultado ? 'inputs' : "'' AS inputs",
            'CAST(' . $kind->textColumn() . ' AS CHAR) AS text',
            $kind->backupColumn() === null ? "'' AS backups" : 'CAST(' . $kind->backupColumn() . ' AS CHAR) AS backups',
        ];
        $statement = self::connection()->prepare(
            'SELECT ' . implode(', ', $columns) . ' FROM ' . $kind->table() . ' WHERE ' . self::where($kind) . ($lock ? ' FOR UPDATE' : '')
        );
        $statement->execute(self::key($kind, $eventId, $id));
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if ($row === false) {
            return null;
        }
        $text = (string) $row['text'];
        return new StoredConfig(
            new Draft($kind, $eventId, $id, (string) $row['nome'], self::provas((string) $row['inputs']), $text === 'null' ? '' : $text),
            (string) $row['backups'],
        );
    }

    /** Writes the draft over the stored config, which must exist. */
    public static function write(Draft $draft, ?string $backups): void
    {
        $kind = $draft->kind;
        $values = [$kind->textColumn() => self::json($draft)];
        if ($kind !== ConfigKind::Menu) {
            $values['nome'] = $draft->name;
        }
        if ($kind === ConfigKind::Resultado) {
            $values['inputs'] = self::inputs($draft->provas);
        }
        if ($backups !== null && $kind->backupColumn() !== null) {
            $values[$kind->backupColumn()] = $backups;
        }
        EventLock::hold($draft->eventId);
        $sets = array_map(static fn(string $column): string => "$column = :$column", array_keys($values));
        self::connection()
            ->prepare('UPDATE ' . $kind->table() . ' SET ' . implode(', ', $sets) . ' WHERE ' . self::where($kind))
            ->execute($values + self::key($kind, $draft->eventId, $draft->id));
        self::forget();
    }

    /** Stores a new prova or resultado. The table refuses an id that is taken (an exception). */
    public static function create(Draft $draft): void
    {
        EventLock::hold($draft->eventId);
        $values = ['evento_id' => $draft->eventId, $draft->kind->idColumn() => $draft->id, 'nome' => $draft->name, $draft->kind->textColumn() => self::json($draft)];
        if ($draft->kind === ConfigKind::Resultado) {
            $values['inputs'] = self::inputs($draft->provas);
        }
        self::connection()
            ->prepare('INSERT INTO ' . $draft->kind->table() . ' (' . implode(', ', array_keys($values)) . ') VALUES (:' . implode(', :', array_keys($values)) . ')')
            ->execute($values);
        self::forget();
    }

    /** Stores only the backups. */
    public static function writeBackups(ConfigKind $kind, string $eventId, string $id, string $backups): void
    {
        EventLock::hold($eventId);
        self::connection()
            ->prepare('UPDATE ' . $kind->table() . ' SET ' . $kind->backupColumn() . ' = :backups WHERE ' . self::where($kind))
            ->execute(['backups' => $backups] + self::key($kind, $eventId, $id));
        self::forget();
    }

    public static function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection('resultados');
    }

    /** Propel keeps the objects it read. After a write around it, they are old. */
    private static function forget(): void
    {
        ProvaTableMap::clearInstancePool();
        ResultadoTableMap::clearInstancePool();
        EventoTableMap::clearInstancePool();
    }

    private static function where(ConfigKind $kind): string
    {
        return 'evento_id = :key_event' . ($kind === ConfigKind::Menu ? '' : ' AND ' . $kind->idColumn() . ' = :key_id');
    }

    /** @return array<string, string> */
    private static function key(ConfigKind $kind, string $eventId, string $id): array
    {
        return ['key_event' => $eventId] + ($kind === ConfigKind::Menu ? [] : ['key_id' => $id]);
    }

    /** A blank menu is stored as null, as the old page does. */
    private static function json(Draft $draft): string
    {
        return $draft->json->isBlank() ? 'null' : $draft->json->text;
    }

    /** @return list<string> from Propel's own format for a list: "| END | TRA |" */
    private static function provas(string $inputs): array
    {
        $inputs = trim($inputs, "| \t");
        return $inputs === '' ? [] : array_map('trim', explode(' | ', $inputs));
    }

    /** @param list<string> $provas */
    private static function inputs(array $provas): ?string
    {
        return $provas === [] ? null : '| ' . implode(' | ', $provas) . ' |';
    }
}
