<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Notas\JudgePhones;
use Baja\Posicoes\EventGraph;
use Baja\Results\EventStatus;
use Baja\Results\ResultRow;
use Baja\Results\ResultsBuilder;
use Baja\Results\ResultsConfig;
use Baja\Results\ResultTable;
use Baja\Results\ViewerContext;

/**
 * What a save would change in the event's points and results, with the scores
 * it has now. Nothing is stored.
 *
 * It does in memory what the save sets in motion: the prova is worked out
 * with the new config, then the provas that take positions from it
 * ("posicoes"), in order, and then the tables of every resultado that shows
 * one of them are built twice, before and after, by the same builder as the
 * results pages. "Before" is what is published now.
 *
 * Measured with 60 cars, on the overall result of four events: about 0.1 s,
 * 0.2 s at most.
 */
final class WhatChanges
{
    private readonly EventCalculation $calculation;

    /** @var array<string, list<\Baja\Results\TeamInput>> the same as stored, before anything */
    private array $before = [];

    private function __construct(private readonly Draft $draft)
    {
        $this->calculation = new EventCalculation($draft->eventId);
        foreach ($this->calculation->entries() as $provaId => $entries) {
            $this->before[$provaId] = array_map(EventEntries::teamInput(...), $entries);
        }
    }

    /**
     * @param Draft $draft a prova or a resultado that exists, with no error in its JSON
     * @param ?string $username who is asking: spoilers are hidden from them as on the results pages
     * @param callable(string): bool $maySeePoints whether they may see the points of a prova
     * @return array<string, mixed> schema ConfigChanges of docs/app-api.yaml
     */
    public static function of(Draft $draft, ?string $username, callable $maySeePoints): array
    {
        return ConfigValidator::safely(static fn(): array => (new self($draft))->compare($username, $maySeePoints));
    }

    /** @return array<string, mixed> */
    private function compare(?string $username, callable $maySeePoints): array
    {
        ['eventId' => $eventId, 'id' => $id] = ['eventId' => $this->draft->eventId, 'id' => $this->draft->id];
        $graph = EventGraph::load($eventId);
        $resultadosBefore = $this->calculation->resultados();
        if ($this->draft->kind === ConfigKind::Prova) {
            $graph = $graph->withProva($id, $this->draft->json->value);
            $provas = [$id, ...$graph->recalculationOrder([$id])];
            $shown = [];
        } else {
            $graph = $graph->withResultado($id, $this->draft->provas, $this->draft->json->value);
            $provas = $graph->recalculationOrder([], $graph->provasReading($id));
            $shown = [$id];
            $this->calculation->replaceResultado($id, ['provas' => $this->draft->provas, 'colunas' => $this->draft->json->value, 'nome' => $this->draft->name]);
        }
        foreach (array_unique($provas) as $provaId) {
            $this->workOut((string) $provaId);
            array_push($shown, ...$graph->resultadosOf((string) $provaId));
        }

        $changedProvas = [];
        foreach (array_unique($provas) as $provaId) {
            $cars = $maySeePoints((string) $provaId) ? $this->pointsChanged((string) $provaId) : [];
            if ($cars !== []) {
                $changedProvas[] = ['id' => (string) $provaId, 'name' => $this->provaName((string) $provaId), 'cars' => $cars];
            }
        }
        $status = EventStatus::of(EventoQuery::create()->findPk($eventId));
        $tables = [];
        $same = [];
        foreach (array_unique($shown) as $resultadoId) {
            $now = $resultadosBefore[$resultadoId];
            $next = $this->calculation->resultados()[$resultadoId];
            $cars = self::rowsChanged(
                self::table($now, $this->before, $status, $username),
                self::table($next, array_map(static fn(array $entries): array => array_map(EventEntries::teamInput(...), $entries), $this->calculation->entries()), $status, $username),
            );
            if ($cars === []) {
                $same[] = ['id' => $resultadoId, 'name' => $next['nome']];
            } else {
                $tables[] = ['id' => $resultadoId, 'name' => $next['nome'], 'cars' => $cars];
            }
        }
        return ['provas' => $changedProvas, 'resultados' => $tables, 'unchanged' => $same, 'unsent' => $this->unsent()];
    }

    /** Prova::workOutPoints(), in memory, with the config being tried. */
    private function workOut(string $provaId): void
    {
        $prova = ProvaQuery::create()->filterByEventoId($this->draft->eventId)->findOneByProvaId($provaId);
        if ($this->draft->kind === ConfigKind::Prova && $provaId === $this->draft->id) {
            $prova = $prova->copy();
            $prova->setProvaId($provaId);
            $prova->setParams($this->draft->json->value);
        }
        $this->calculation->workOut($prova);
    }

    /** @return list<array<string, mixed>> the cars with another value in "pontos" */
    private function pointsChanged(string $provaId): array
    {
        $stored = [];
        foreach ($this->before[$provaId] as $entry) {
            $stored[(int) $entry->teamId] = (array) $entry->pontos;
        }
        $cars = [];
        foreach ($this->calculation->entries()[$provaId] as $entry) {
            $car = (int) $entry->getEquipeId();
            $changes = self::different($stored[$car] ?? [], (array) $entry->getPontos());
            if ($changes !== []) {
                $cars[] = ['car' => $car, 'team' => (string) $entry->getEquipe()->getEquipe(), 'values' => $changes];
            }
        }
        return $cars;
    }

    /**
     * @param array{provas: list<string>, colunas: mixed, nome: string} $resultado
     * @param array<string, list<\Baja\Results\TeamInput>> $entries by prova
     */
    private static function table(array $resultado, array $entries, EventStatus $status, ?string $username): ?ResultTable
    {
        $config = ResultsConfig::fromColunas($resultado['colunas']);
        if ($config->type === 'tournament') {
            return null;
        }
        // As resultados/prova.php: whoever is not let past the spoilers gets the public page.
        $viewer = ViewerContext::authorized($status, $username, false);
        if ($viewer->hidesSpoilers($config->authorizedUsers)) {
            $viewer = ViewerContext::publicView($status);
        }
        $inputs = array_merge(...array_map(static fn(string $provaId): array => $entries[$provaId] ?? [], $resultado['provas']));
        return ResultsBuilder::build($config, $inputs, $viewer);
    }

    /** @return list<array<string, mixed>> the cars whose line in the table is another */
    private static function rowsChanged(?ResultTable $now, ?ResultTable $next): array
    {
        $lines = static function (?ResultTable $table): array {
            $lines = [];
            foreach ($table?->rows ?? [] as $row) {
                /** @var ResultRow $row */
                $cells = [];
                foreach ($row->cells() as $header => $cell) {
                    $cells[(string) $header] = $cell->display;
                }
                // A car with several runs has several lines, in the order of its runs.
                $lines[$row->team->teamId][] = ['row' => $row, 'cells' => $cells];
            }
            return $lines;
        };
        [$before, $after] = [$lines($now), $lines($next)];
        $cars = [];
        foreach ($after + $before as $car => $ignored) {
            for ($run = 0; $run < max(count($before[$car] ?? []), count($after[$car] ?? [])); $run++) {
                $old = $before[$car][$run] ?? null;
                $new = $after[$car][$run] ?? null;
                $values = self::different($old['cells'] ?? [], $new['cells'] ?? []);
                $positions = [$old === null ? null : $old['row']->position, $new === null ? null : $new['row']->position];
                if ($values !== [] || $positions[0] !== $positions[1]) {
                    $cars[] = [
                        'car' => (int) $car,
                        'team' => (string) ($new ?? $old)['row']->team->name,
                        'position' => ['before' => $positions[0], 'after' => $positions[1]],
                        'values' => $values,
                    ];
                }
            }
        }
        return $cars;
    }

    /** @return list<array{name: string, before: ?string, after: ?string}> */
    private static function different(array $before, array $after): array
    {
        $changes = [];
        foreach (array_keys($after + $before) as $name) {
            [$old, $new] = [self::text($before[$name] ?? null), self::text($after[$name] ?? null)];
            if ($old !== $new) {
                $changes[] = ['name' => (string) $name, 'before' => $old, 'after' => $new];
            }
        }
        return $changes;
    }

    /**
     * A value as a person reads it. Two numbers that differ only in the last
     * of their 17 digits are the same: MySQL does not always give back the
     * digits PHP worked out.
     */
    private static function text(mixed $value): ?string
    {
        if (is_float($value)) {
            return (string) json_encode(round($value, 9));
        }
        if ($value === null || is_scalar($value)) {
            $text = trim(strip_tags((string) $value));
            return $text === '' ? null : $text;
        }
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Saves of this prova still waiting on judges' phones. Whatever they hold
     * was typed in today's form.
     *
     * @return ?int null when it cannot be known now
     */
    private function unsent(): ?int
    {
        if ($this->draft->kind !== ConfigKind::Prova) {
            return 0;
        }
        $phones = JudgePhones::of($this->draft->eventId, $this->draft->id, null);
        return $phones === null ? null : array_sum(array_column($phones, 'waiting'));
    }

    private function provaName(string $provaId): string
    {
        return $provaId === $this->draft->id ? $this->draft->name
            : (string) ProvaQuery::create()->filterByEventoId($this->draft->eventId)->findOneByProvaId($provaId)?->getNome();
    }
}
