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
            $names = self::names($draft->eventId, $inputs);
            return [
                'table' => self::table($draft, $colunas, array_merge(...array_values($inputs)), $username),
                'names' => $names,
                'filters' => self::filters($draft->eventId, $inputs, $names),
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

    /**
     * The names "filter" can use. The results page looks at it after reading
     * each prova, and only at what the prova worked out (TeamEntries): a
     * typed value would hide every car, and a value of a later prova would
     * lose what the ones before it gave (BAJAAPP-44). So: what the first
     * prova works out, when no other gives the same name.
     *
     * @param array<string, list<TeamInput>> $inputs as in names()
     * @param list<array{name: string, help: string, provas: list<string>}> $names
     * @return list<string>
     */
    private static function filters(string $eventId, array $inputs, array $names): array
    {
        $first = array_key_first($inputs);
        if ($first === null) {
            return [];
        }
        $params = ProvaQuery::create()->filterByEventoId($eventId)->filterByProvaId((string) $first)->findOne()?->getParams();
        $kept = is_object($params) ? (array) ($params->vars ?? []) + (array) ($params->min_max ?? []) + (array) ($params->posicoes ?? []) + (array) ($params->pontos ?? []) : [];
        foreach ($inputs[$first] as $input) {
            $kept += (array) $input->vars + (array) $input->pontos;
            // What is beside a list of runs is the car's, not of a run.
            $kept += is_object($input->dados) && ($input->dados->entries ?? null) ? (array) $input->dados : [];
        }
        $usable = array_filter($names, static fn(array $one): bool => $one['provas'] === [(string) $first] && array_key_exists($one['name'], $kept));
        return array_column($usable, 'name');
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

    /**
     * The columns that the formulas of each column, and the tiebreak, can
     * read. Asked of a copy with a formula in every place, so that a box
     * still empty has its answer before the first letter is typed.
     *
     * @return list<array{path: list<string>, columns: list<string>}>
     */
    private static function formulas(object $colunas): array
    {
        $copy = (object) ['colunas' => [], 'tiebreak' => '1'];
        foreach ($colunas->colunas ?? [] as $column) {
            $copy->colunas[] = (object) ['header' => $column->header ?? null, 'val' => '1'];
        }
        return array_map(
            static fn(array $place): array => ['path' => array_map('strval', array_slice($place[0]->path, 0, 2)), 'columns' => array_map('strval', array_keys($place[1]))],
            UnknownVariables::placesOfResultado($copy),
        );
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
