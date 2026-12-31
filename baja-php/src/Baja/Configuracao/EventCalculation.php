<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Model\EquipeQuery;
use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\ResultadoQuery;
use Baja\Posicoes\DerivedEntries;
use Baja\Posicoes\EventGraph;
use Baja\Posicoes\ExternalPositions;
use Baja\Posicoes\PositionStage;
use Baja\Results\ResultsBuilder;
use Baja\Results\ResultsConfig;
use Baja\Results\ViewerContext;

/**
 * An event's points, worked out in memory: Prova::workOutPoints() without
 * storing anything. For whoever only asks "what would it give?": the config
 * editor (WhatChanges) and the check of the official results
 * (Baja\ResultadoOficial).
 */
final class EventCalculation
{
    /** @var array<string, list<Input>> every entry of the event, by prova; worked out as workOut() is called */
    private array $entries;

    /** @var array<string, array{provas: list<string>, colunas: mixed, nome: string}> */
    private array $resultados = [];

    public function __construct(public readonly string $eventId)
    {
        $this->entries = EventEntries::of($eventId, EventEntries::provaIds($eventId));
        foreach (ResultadoQuery::create()->filterByEventoId($eventId)->orderByResultadoId()->find() as $resultado) {
            $this->resultados[(string) $resultado->getResultadoId()] = [
                'provas' => array_map('strval', (array) $resultado->getInputs()),
                'colunas' => $resultado->getColunas(),
                'nome' => (string) $resultado->getNome(),
            ];
        }
    }

    /** Every prova of the event, each after those whose positions it reads. */
    public static function ofAll(string $eventId): self
    {
        $calculation = new self($eventId);
        foreach (EventGraph::load($eventId)->recalculationOrder([], EventEntries::provaIds($eventId)) as $provaId) {
            $calculation->workOut(ProvaQuery::create()->filterByEventoId($eventId)->findOneByProvaId($provaId));
        }
        return $calculation;
    }

    /** @return array<string, list<Input>> by prova */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return array<string, array{provas: list<string>, colunas: mixed, nome: string}> by id */
    public function resultados(): array
    {
        return $this->resultados;
    }

    /** @param array{provas: list<string>, colunas: mixed, nome: string} $resultado */
    public function replaceResultado(string $id, array $resultado): void
    {
        $this->resultados[$id] = $resultado;
    }

    public function workOut(Prova $prova): void
    {
        $this->addDerived($prova);
        $entries = $this->entries[(string) $prova->getProvaId()];
        foreach ($entries as $entry) {
            $entry->setProva($prova);
            $entry->updateVars();
        }
        $prova->setTotals($prova->totalsOf($entries));
        PositionStage::apply($prova, $entries, $this->positions(...));
        foreach ($entries as $entry) {
            $entry->updatePontos();
        }
    }

    /** DerivedEntries::create(), in memory: a prova made only of positions gets an entry for every car present. */
    private function addDerived(Prova $prova): void
    {
        if (!DerivedEntries::isDerived($prova)) {
            return;
        }
        $provaId = (string) $prova->getProvaId();
        $have = array_map(static fn(Input $entry): int => (int) $entry->getEquipeId(), $this->entries[$provaId]);
        foreach (EquipeQuery::create()->filterByPresente(true)->findByEventoId($this->eventId) as $team) {
            if (!in_array((int) $team->getEquipeId(), $have, true)) {
                $entry = new Input();
                $entry->setEquipe($team);
                $entry->setProvaId($provaId);
                $entry->setDados((object) []);
                $this->entries[$provaId][] = $entry;
            }
        }
    }

    /**
     * The ranking of another resultado, with the points worked out so far.
     *
     * @return array<int|string, int>
     */
    private function positions(string $resultadoId): array
    {
        $resultado = $this->resultados[$resultadoId] ?? null;
        $config = $resultado === null ? null : ResultsConfig::fromColunas($resultado['colunas']);
        if ($config === null || $config->type === 'tournament' || $config->rankingKey() === null) {
            return [];
        }
        $inputs = array_map(EventEntries::teamInput(...), array_merge(...array_map(fn(string $provaId): array => $this->entries[$provaId] ?? [], $resultado['provas'])));
        return ExternalPositions::ofTable(ResultsBuilder::build($config, $inputs, ViewerContext::premiacao()));
    }
}
