<?php
declare(strict_types=1);

namespace Baja\Notas;

use Propel\Runtime\Propel;

/**
 * The saves already accepted from the app, by the id the phone gave each one
 * (table nota_envio; BAJAAPP-136, docs/notas.md).
 *
 * On a bad connection the save may arrive and its answer may not. The phone
 * cannot tell this from a save that never arrived, so it sends it again.
 * Without the id, a rolling prova would get the same penalty twice.
 *
 * The line is written in the transaction that stores the score: either both
 * exist or neither. Only accepted saves are kept: sending a refused one again
 * is a new try.
 */
final class SentSaves
{
    /** A phone may send again when it is next opened: long enough for one forgotten in a bag after an event. */
    public const KEEP_DAYS = 30;

    public const ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * What this save was answered the first time; null when it is new. An id
     * used for something else (another person, prova or car) is refused:
     * answering "saved" would hide that this score was not.
     */
    public static function answered(string $id, string $user, string $eventId, string $provaId, int $car): ?SaveOutcome
    {
        $row = self::execute('SELECT user, evento_id, prova_id, equipe_id, resultado, versao FROM nota_envio WHERE envio_id = ?', [$id])
            ->fetchAll(\PDO::FETCH_NUM)[0] ?? null;
        if ($row === null) {
            return null;
        }
        if ([(string) $row[0], (string) $row[1], (string) $row[2], (int) $row[3]] !== [$user, $eventId, $provaId, $car]) {
            return SaveOutcome::invalid(['' => 'Este envio já foi usado para outra nota. Salve de novo.']);
        }
        return $row[4] === SaveOutcome::SAVED ? SaveOutcome::saved((int) $row[5]) : SaveOutcome::unchanged((int) $row[5]);
    }

    /**
     * In the transaction of the save, after it.
     *
     * @throws RowMoved when the same save arrived twice at the same instant
     *                  and the other one was first: ScoreRows::step() then
     *                  starts again, and answered() finds it
     */
    public static function remember(string $id, string $user, string $eventId, string $provaId, int $car, SaveOutcome $outcome): void
    {
        try {
            self::execute(
                'INSERT INTO nota_envio (envio_id, user, evento_id, prova_id, equipe_id, resultado, versao) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $user, $eventId, $provaId, $car, $outcome->status, $outcome->version]
            );
        } catch (\Throwable $error) {
            throw ScoreRows::isDuplicateKey($error) ? new RowMoved() : $error;
        }
    }

    /** Deletes the lines that are too old to matter, a few at a time. @return int how many */
    public static function forgetOld(): int
    {
        return self::execute('DELETE FROM nota_envio WHERE criado_em < NOW() - INTERVAL ' . self::KEEP_DAYS . ' DAY LIMIT 1000', [])->rowCount();
    }

    private static function execute(string $sql, array $params)
    {
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
