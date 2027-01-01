<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Model\Evento;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\Resultado;
use Baja\ResultadoOficial\ItemKind;
use Baja\ResultadoOficial\Reader;
use Baja\ResultadoOficial\SavedResult;
use Baja\Results\Column;
use Baja\Results\EventStatus;
use Baja\Results\ResultRow;
use Baja\Results\ResultsBuilder;
use Baja\Results\ResultsConfig;
use Baja\Results\ResultTable;
use Baja\Results\ViewerContext;

/**
 * GET resultados/resultado.php?evt=26BR&id=26BR_GER[&display=1]
 *
 * One resultado's table, exactly as the public results page computes it:
 * ResultsBuilder with ViewerContext::publicView(). This class decides
 * nothing about spoilers or ranking. It only writes the builder's table as
 * JSON, so whatever the builder hides from the public is hidden here too.
 *
 * Rows come in position order (ResultTable::$rows): ranked rows best first,
 * then the rows with no position. The page lists them in another order
 * (R10), which only matters for drawing it.
 */
final class ResultadoEndpoint
{
    public const PARAMS = [
        'evt' => [Query::EVENTO, true],
        'id' => [Query::RESULTADO, true],
        'display' => [Query::FLAG, false],
    ];

    /** A start longer ago than this is not the start of a prova still going on. */
    private const LONGEST_PROVA_MS = 24 * 3600 * 1000;

    /**
     * @param array<string, string> $params
     * @param ?bool $saved whether to look for the saved result, instead of the switch (PublicCheck)
     */
    public static function handle(array $params, ?bool $saved = null): Response
    {
        $evento = Lookup::evento($params['evt']);
        $official = SavedResult::of($evento, ItemKind::Table, $params['id'], $saved);
        $response = $official === null
            ? self::forEvento($evento, $params)
            : new Response(Reader::table($official->item, isset($params['display'])), CachePolicy::forEvent($evento));
        return $response->with('official', SavedResult::official($official));
    }

    /**
     * The table, calculated, for an event already loaded. The spoiler test passes one
     * whose flags it changed in memory, as the snapshot tool does.
     *
     * @param array<string, string> $params
     * @param array<string, list<\Baja\Model\Input>> $workedOut points to show instead of the stored ones, see TeamInput::forResultado()
     */
    public static function forEvento(Evento $evento, array $params, array $workedOut = []): Response
    {
        $resultado = Lookup::resultado($evento, $params['id']);
        $config = ResultsConfig::fromColunas($resultado->getColunas());
        // Loose, as resultados/prova.php compares it.
        if ($config->type == 'tournament') {
            throw new ApiError(404, ApiError::WRONG_TYPE, 'Este resultado é um torneio: use torneio.php.');
        }

        $table = ResultsBuilder::buildFor($resultado, $config, self::publicViewer($evento), $workedOut);
        $body = self::shape($evento, $resultado, $config, $table, isset($params['display']), self::onlyProva($evento, $resultado), (int)(microtime(true) * 1000));
        return new Response($body, CachePolicy::forEvent($evento));
    }

    /**
     * The prova a resultado is made of, when it is made of exactly one. Null
     * for the overall standings, and when the prova named does not exist in
     * this event (deleted, or mistyped).
     */
    private static function onlyProva(Evento $evento, Resultado $resultado): ?Prova
    {
        $inputs = array_values((array)$resultado->getInputs());
        return count($inputs) === 1
            ? ProvaQuery::create()->filterByEventoId($evento->getEventoId())->findOneByProvaId((string)$inputs[0])
            : null;
    }

    /** Who the API shows results to: the public, always. */
    public static function publicViewer(Evento $evento): ViewerContext
    {
        return ViewerContext::publicView(EventStatus::of($evento));
    }

    /**
     * The JSON body for a table the builder made. No database.
     *
     * @param ?Prova $onlyProva the prova the resultado is made of, when it is only one
     * @param int $nowMs the time now, for the prova's elapsed time
     * @return array<string, mixed>
     */
    public static function shape(Evento $evento, Resultado $resultado, ResultsConfig $config, ResultTable $table, bool $withDisplay, ?Prova $onlyProva = null, int $nowMs = 0): array
    {
        $rankingKey = $config->rankingKey();

        $columns = [];
        foreach ($table->columns as $column) {
            $columns[] = [
                'header' => $column->header,
                'kind' => $column->kind(),
                'ranking' => $rankingKey !== null && (string)$column->key() === (string)$rankingKey,
            ];
        }

        $rows = [];
        foreach ($table->rows as $row) {
            $rows[] = [
                'position' => $row->position,
                'team' => self::team($row),
                'cells' => self::cells($row, $table->columns, $withDisplay),
            ];
        }

        return [
            'event_id' => $evento->getEventoId(),
            'resultado_id' => $resultado->getResultadoId(),
            'name' => $resultado->getNome(),
            'provas' => array_values((array)$resultado->getInputs()),
            // Why values or positions may be missing: while true, columns
            // with a spoiler value show it instead (often "?" or
            // "SPOILERS"), and positions follow what is shown.
            'spoilers_active' => $table->spoilersHidden,
            'prova_state' => $onlyProva === null ? null : self::provaState($evento, $onlyProva, $nowMs),
            'ranking' => $rankingKey === null ? null : ['by' => $rankingKey, 'order' => $config->direction()],
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    /**
     * Where the judges are with the prova: what the old results page wrote
     * under the table.
     *
     * @return array<string, mixed>
     */
    private static function provaState(Evento $evento, Prova $prova, int $nowMs): array
    {
        $status = EventoEndpoint::provaStatus($prova);
        $startSeconds = $prova->getTempo();
        $elapsedMs = null;
        if ($startSeconds && $status === 'partial' && !$evento->getFinalizado()) {
            $sinceStart = $nowMs - (int)$startSeconds * 1000;
            // A cloned event keeps the start of last year's race, and no
            // prova lasts a day: that is not this prova's time.
            $elapsedMs = $sinceStart >= 0 && $sinceStart < self::LONGEST_PROVA_MS ? $sinceStart : null;
        }
        // Null in provas from before the column was filled in (05NE to 17SU).
        $changed = $prova->getModificado();
        return [
            'prova_id' => $prova->getProvaId(),
            'status' => $status,
            'elapsed_ms' => $elapsedMs,
            'updated_at_ms' => $changed instanceof \DateTimeInterface ? $changed->getTimestamp() * 1000 : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function team(ResultRow $row): array
    {
        return [
            'number' => $row->team->number,
            'name' => $row->team->name,
            'school' => $row->team->school,
            'state' => $row->team->state,
            'disqualified' => $row->team->isDisqualified(),
        ];
    }

    /**
     * One cell per column, in the columns' order. Two columns with the same
     * header share one cell, as on the page (ResultRow::$cells).
     *
     * @param list<Column> $columns
     * @return list<array<string, mixed>>
     */
    private static function cells(ResultRow $row, array $columns, bool $withDisplay): array
    {
        $cells = [];
        foreach ($columns as $column) {
            $cell = $row->cell($column->key());
            $cells[] = $withDisplay
                ? ['raw' => $cell?->raw, 'display' => $cell?->display]
                : ['raw' => $cell?->raw];
        }
        return $cells;
    }
}
