<?php
declare(strict_types=1);

namespace Baja\Evento;

use Baja\Contagem\Service\SnapshotStore;
use Baja\Model\Evento;
use Baja\Model\ProvaQuery;
use Baja\Pessoa\Recusado;
use Baja\Rbac\NodeLifecycle;
use Baja\ResultadoOficial\OfficialResults;
use PDO;
use Propel\Runtime\Propel;

/**
 * The only way to delete an event (BAJAAPP-160, docs/evento.md, "Evento de
 * teste"): a test event on its page, with everything in it, also after it
 * ended; any other only with scripts/apagar-evento.php, on the server.
 *
 * Two tables without a key to the event stay as they are, on purpose:
 * evento_arquivamento (where its results were archived) and, for an event that
 * is not a test, contagem_arquivo (what "Zerar corrida" put away).
 */
final class EventDeletion
{
    public const ONLY_TESTS = 'Só um evento de teste pode ser apagado aqui. Se este evento precisa mesmo sair, fale com a equipe técnica.';

    /**
     * From the event's page. The page has checked that the person may.
     *
     * @throws NotATestEvent
     * @throws Recusado when the volunteers use it
     */
    public static function ofTest(Evento $event, int $authorId): void
    {
        if (!$event->isTeste()) {
            throw new NotATestEvent(self::ONLY_TESTS);
        }
        self::delete($event, $authorId);
    }

    /**
     * Any event: for scripts/apagar-evento.php only.
     *
     * @throws Recusado when the volunteers use it
     */
    public static function ofAny(Evento $event, int $authorId): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new \LogicException('Only from the command line.');
        }
        self::delete($event, $authorId);
    }

    /**
     * What goes with it: table => rows. Tables with none are left out.
     *
     * @return array<string, int>
     */
    public static function contents(string $eventId): array
    {
        $con = Propel::getWriteConnection('resultados');
        $tables = $con->query(
            "SELECT DISTINCT c.TABLE_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME)
              WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'evento_id' AND t.TABLE_TYPE = 'BASE TABLE'
                AND c.TABLE_NAME NOT IN ('evento', 'evento_arquivamento', 'contagem_arquivo') ORDER BY c.TABLE_NAME"
        )->fetchAll(PDO::FETCH_COLUMN);
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = self::count("SELECT COUNT(*) FROM `$table` WHERE evento_id = ?", $eventId);
        }
        $rows['contagem_passagem'] = self::count('SELECT COUNT(*) FROM contagem_passagem JOIN contagem_fonte USING (fonte_id) WHERE evento_id = ?', $eventId);
        return array_filter($rows);
    }

    private static function count(string $sql, string $eventId): int
    {
        $statement = Propel::getWriteConnection('resultados')->prepare($sql);
        $statement->execute([$eventId]);
        return (int) $statement->fetchColumn();
    }

    private static function delete(Evento $event, int $authorId): void
    {
        $eventId = (string) $event->getEventoId();
        $provas = ProvaQuery::create()->filterByEventoId($eventId)->find();
        NodeLifecycle::forRequest()->deleteEvento($authorId, $eventId, static function () use ($event, $eventId): void {
            $con = Propel::getWriteConnection('resultados');
            // Waits for whoever is writing to the event; who comes after finds it gone.
            $con->prepare('SELECT 1 FROM evento WHERE evento_id = ? FOR UPDATE')->execute([$eventId]);
            // Plain SQL: the classes of these tables refuse in an event that ended.
            // The lap count first: the database refuses to delete a prova that has
            // these. The rest of it goes with them, or with the prova.
            $con->prepare('DELETE FROM contagem_ocorrencia WHERE evento_id = ?')->execute([$eventId]);
            $con->prepare('DELETE FROM contagem_decisao WHERE evento_id = ?')->execute([$eventId]);
            $con->prepare('DELETE FROM contagem_fonte WHERE evento_id = ?')->execute([$eventId]);
            if ($event->isTeste()) {
                $con->prepare('DELETE FROM contagem_arquivo WHERE evento_id = ?')->execute([$eventId]);
            }
            // The database refuses to delete an event that has these.
            OfficialResults::forApp()->deleteAll($eventId);
            $event->allowDeletion()->delete();
        });
        // Or a new event with this code would open with the laps of this one.
        foreach ($provas as $prova) {
            if ($prova->getType() === 'laps') {
                (new SnapshotStore($prova))->clear();
            }
        }
    }
}
