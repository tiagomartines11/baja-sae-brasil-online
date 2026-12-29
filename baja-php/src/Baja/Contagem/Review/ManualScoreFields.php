<?php
declare(strict_types=1);

namespace Baja\Contagem\Review;

use Baja\Contagem\Access\ContagemAccess;
use Baja\Contagem\Service\ContagemService;
use Baja\Contagem\Service\ScorePublisher;
use Baja\Model\InputQuery;
use Baja\Model\Map\InputTableMap;
use Baja\Model\Prova;

/**
 * The fields of a laps prova that people type on the old entry page
 * (DESCLAS and the like), saved without disturbing the lap count.
 *
 * One row of `input` holds both kinds of field: VOLTAS, LAST and BEST,
 * written by the lap counting engine many times a minute, and the fields a
 * judge types. The entry page used to read the row, change it in memory and
 * write the whole of it back. Between that read and that write the engine
 * may publish a new lap, and the page then wrote the OLD lap count back
 * over it. Its "Deletar Nota" button deleted the row, laps and all.
 *
 * So every change is made while holding the count lock (the publisher holds
 * the same lock while it writes), the row is read again INSIDE the lock, and
 * only the manual fields are ever touched. The saving itself is in
 * Baja\Notas\ScoreSaver, like that of every other prova.
 */
final class ManualScoreFields
{
    /** What the lap counting writes, when it publishes. */
    public const LAP_FIELDS = ScorePublisher::ENGINE_FIELDS;

    /**
     * The fields of this prova that the lap counting engine writes and
     * people therefore must not: VOLTAS, LAST and BEST.
     *
     * None when the prova is not a laps prova, and none while publishing is
     * switched off ("desligada"): the engine then writes nothing to the
     * scoring system, the spreadsheet or a person is the one filling those
     * three in, and the entry page has to let them.
     *
     * @return string[]
     */
    public static function engineOwnedFields(Prova $prova): array
    {
        if ($prova->getType() != ContagemAccess::PROVA_TYPE) {
            return [];
        }
        return ContagemService::forProva($prova)->getSettings()->publishesToScoring() ? ScorePublisher::ENGINE_FIELDS : [];
    }

    /**
     * Runs one save of the fields people type (Baja\Notas\ScoreSaver)
     * holding the count lock, so that the count writes nothing meanwhile.
     *
     * When the value of the prova's classification field changes, the car
     * joins or leaves the race, so the whole race is recounted in the same
     * locked step: its passes start or stop counting at once, not at the
     * next upload.
     *
     * @template T
     * @param callable(): array{T, array<string, mixed>} $save its result, and the fields that changed
     * @return T
     * @throws \Baja\Contagem\Service\LockBusy when the count is busy for too long
     */
    public static function underCountLock(Prova $prova, callable $save): mixed
    {
        $service = ContagemService::forProva($prova);

        return $service->withLock(function () use ($service, $save): mixed {
            [$result, $changed] = $save();
            $classificationField = $service->carRoster()->classificationField();
            if ($classificationField !== null && array_key_exists($classificationField, $changed)) {
                // The row was changed with plain SQL; Propel must not answer from memory.
                InputTableMap::clearInstancePool();
                $service->recomputeAndPublish();
            }
            return $result;
        });
    }

    public static function isLapsProva(Prova $prova): bool
    {
        return $prova->getType() == ContagemAccess::PROVA_TYPE;
    }

    /**
     * May the spreadsheet (juiz/remote.php) write the race clock and the
     * lap totals of this prova? Always for a prova that is not lap-counted.
     * For a laps prova only while the count publishes nothing ("desligada"):
     * otherwise the lap counting owns those values and writes them itself
     * many times a minute.
     */
    public static function spreadsheetMayWrite(Prova $prova): bool
    {
        if (!self::isLapsProva($prova)) {
            return true;
        }
        // Read afresh: the mode may have been changed a moment ago.
        $prova->reload();
        return !ContagemService::forProva($prova)->getSettings()->publishesToScoring();
    }

    /**
     * The spreadsheet's "truncate" (juiz/remote.php) on a laps prova: start
     * its totals again from nothing.
     *
     * It used to delete every score row of the prova. Those rows also hold
     * the fields people type, among them the classification field, so every
     * car silently left the race, and nothing recounted. Here only VOLTAS,
     * LAST and BEST are emptied, the rows stay, and the race clock the
     * spreadsheet set is cleared as before. The classification is not
     * touched, so no recount is needed.
     *
     * Refused while the lap counting publishes: those three fields are then
     * the count's, and "Zerar corrida" is the way to empty them.
     *
     * @return bool false when refused; nothing was changed
     * @throws \Baja\Contagem\Service\LockBusy when the count is busy for too long
     */
    public static function truncateSpreadsheetFields(Prova $prova): bool
    {
        $service = ContagemService::forProva($prova);

        return $service->withLock(function () use ($prova, $service): bool {
            // Read under the lock: the mode may have been changed a moment ago.
            $prova->reload();
            if ($service->getSettings()->publishesToScoring()) {
                return false;
            }
            InputTableMap::clearInstancePool();
            $rows = InputQuery::create()
                ->filterByEventoId($prova->getEventoId())
                ->filterByProvaId($prova->getProvaId())
                ->find();
            foreach ($rows as $row) {
                $row->setDados(array_merge((array) $row->getDados(), array_fill_keys(ScorePublisher::ENGINE_FIELDS, null)));
                $row->save();
            }
            $prova->setTempo(null);
            $prova->setTotals(null);
            $prova->save();
            $prova->refreshVarsAndPontos();
            return true;
        });
    }
}
