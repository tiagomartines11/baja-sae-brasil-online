<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Formula\SafeEngine;
use Baja\Model\EventoQuery;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\Resultado;
use Baja\Repeat\RepeatedColumns;
use Baja\Results\EventStatus;
use Baja\Results\ResultsBuilder;
use Baja\Results\ResultsConfig;
use Baja\Results\TeamInput;
use Baja\ResultsCheck\FormulaSlot;
use Baja\ResultsCheck\UnknownVariables;
use Throwable;

/**
 * What the resultado editor shows next to a config that is being written: the
 * table as the site would draw it, the names each formula can use, and who
 * uses each column.
 *
 * Nothing is stored, and nothing is decided here: the table is the results
 * page's own (ResultsBuilder, ResultadoEndpoint::shape()), what a name is
 * comes from the config check (UnknownVariables), and who is let past the
 * spoilers is the rule of "what changes" (WhatChanges::viewer()).
 */
final class ResultadoPreview
{
    private const OF_THE_TEAM = [
        'NUM' => 'O número do carro', 'EQUIPE' => 'O nome da equipe', 'ESCOLA' => 'A escola', 'ESTADO' => 'O estado, como SP',
        'DESCLASSIFICADO' => '1 se a equipe foi desclassificada', 'TEAM_ID' => 'O número do carro, no banco de dados',
    ];

    /**
     * @param Draft   $draft    a resultado's config, as it is being typed
     * @param ?string $username who is asking
     * @param list<array<string, mixed>> $awards AwardUses::of()
     * @return ?array<string, mixed> schema ConfigResultadoPreview of docs/app-api.yaml; null
     *         when the text cannot be read, or is a bracket's. What is wrong is the validator's to say
     */
    public static function of(Draft $draft, ?string $username, array $awards): ?array
    {
        $colunas = $draft->json->value;
        if (!is_object($colunas) || ($colunas->type ?? null) === 'tournament' || ResultadoShape::mistakes($colunas) !== []) {
            return null;
        }
        return ConfigValidator::safely(static function () use ($draft, $colunas, $username, $awards): array {
            // The results page reads the scores in this order, whatever the order of the provas in the config.
            $provaIds = array_values(array_unique($draft->provas));
            sort($provaIds, SORT_STRING);
            $inputs = array_map(
                static fn(array $entries): array => array_map(EventEntries::teamInput(...), $entries),
                EventEntries::of($draft->eventId, $provaIds),
            );
            return [
                'table' => self::table($draft, $colunas, array_merge(...array_values($inputs)), $username),
                'names' => self::names($draft->eventId, $inputs),
                'formulas' => self::formulas($colunas),
                'uses' => self::uses($colunas),
                'awards' => $awards,
            ];
        });
    }

    /** @param list<TeamInput> $inputs @return array<string, mixed> as the results API */
    private static function table(Draft $draft, object $colunas, array $inputs, ?string $username): array
    {
        $event = EventoQuery::create()->findPk($draft->eventId);
        $resultado = new Resultado();
        $resultado->setEventoId($draft->eventId);
        $resultado->setResultadoId($draft->id);
        $resultado->setNome($draft->name);
        $resultado->setInputs($draft->provas);
        $config = ResultsConfig::fromColunas($colunas);
        $table = ResultsBuilder::build($config, $inputs, WhatChanges::viewer($config, EventStatus::of($event), $username));
        return ResultadoEndpoint::shape($event, $resultado, $config, $table, true);
    }

    /**
     * What every formula can read, before any column.
     *
     * @param array<string, list<TeamInput>> $inputs by prova, in the order they are read
     * @return list<array{name: string, help: string, provas: list<string>}> "provas": who gives it, the one that counts last; none for the team's own
     */
    private static function names(string $eventId, array $inputs): array
    {
        $from = [];
        $help = self::OF_THE_TEAM;
        $provas = [];
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->filterByProvaId(array_keys($inputs))->find() as $prova) {
            $provas[(string) $prova->getProvaId()] = $prova;
        }
        foreach ($inputs as $provaId => $entries) {
            $prova = $provas[$provaId] ?? null;
            $given = UnknownVariables::givenToResultado($entries, $prova === null ? [] : UnknownVariables::declaredBy($prova));
            foreach (array_keys(array_diff_key($given, self::OF_THE_TEAM)) as $name) {
                $from[$name][] = (string) $provaId;
            }
            foreach ($prova === null ? [] : self::fieldNames($prova) as $code => $fieldName) {
                $help[$code] = $fieldName;
            }
        }
        $names = array_map(static fn(string $name): array => ['name' => $name, 'help' => $help[$name], 'provas' => []], array_keys(self::OF_THE_TEAM));
        foreach ($from as $name => $givers) {
            $names[] = ['name' => (string) $name, 'help' => $help[$name] ?? '', 'provas' => $givers];
        }
        return $names;
    }

    /** @return array<string, string> code => what the judge reads */
    private static function fieldNames(Prova $prova): array
    {
        $names = [];
        try {
            foreach ($prova->getExpandedInputs()->inputs as $field) {
                if (is_object($field) && is_scalar($field->code ?? null) && is_scalar($field->name ?? null)) {
                    $names[(string) $field->code] = (string) $field->name;
                }
            }
        } catch (Throwable) {
            return [];  // only a help is missing
        }
        return $names;
    }

    /** @return list<array{path: list<string>, columns: list<string>}> the columns each formula can read; one entry for a repeated one */
    private static function formulas(object $colunas): array
    {
        $formulas = [];
        foreach (UnknownVariables::placesOfResultado($colunas) as [$slot, $columns]) {
            $path = self::written($colunas, $slot);
            $formulas[implode('/', $path)] ??= ['path' => $path, 'columns' => array_map('strval', array_keys($columns))];
        }
        return array_values($formulas);
    }

    /**
     * Who reads each column, inside this resultado.
     *
     * @return list<array{path: list<string>, formulas: list<array{path: list<string>, names: list<string>}>, ranking: bool}>
     */
    private static function uses(object $colunas): array
    {
        $config = ResultsConfig::fromColunas($colunas);
        $readers = [];
        foreach (UnknownVariables::placesOfResultado($colunas) as [$slot, $columns]) {
            foreach (array_intersect_key($columns, array_flip(self::variables($slot->formula))) as $name => $index) {
                $path = self::written($colunas, $slot);
                $readers[$index][implode('/', $path)] ??= ['path' => $path, 'names' => [(string) $name]];
            }
        }
        $uses = [];
        foreach (array_keys($colunas->colunas) as $index) {
            $uses[] = [
                'path' => ['colunas', (string) $index],
                'formulas' => array_values($readers[$index] ?? []),
                'ranking' => $config->rankingKey() !== null && (string) $config->columns[$index]->key() === (string) $config->rankingKey(),
            ];
        }
        return $uses;
    }

    /**
     * Where a formula is in the text: the lines of a repeated column are one there.
     *
     * @return list<string>
     */
    public static function written(object $colunas, FormulaSlot $slot): array
    {
        $path = $slot->path;
        if (count($path) === 4 && RepeatedColumns::isRepeated($colunas->colunas[$path[1]] ?? null) && !is_array($colunas->colunas[$path[1]]->{$path[2]} ?? null)) {
            array_pop($path);
        }
        return array_map('strval', $path);
    }

    /** @return list<string> none for a formula that cannot be read */
    private static function variables(mixed $formula): array
    {
        try {
            return SafeEngine::read($formula)->variables;
        } catch (Throwable) {
            return [];
        }
    }
}
