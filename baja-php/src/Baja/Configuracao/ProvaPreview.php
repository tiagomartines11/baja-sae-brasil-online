<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Contagem\Review\ManualScoreFields;
use Baja\Formula\VariableName;
use Baja\Model\Equipe;
use Baja\Model\EquipeQuery;
use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\Notas\RollingEntries;
use Baja\Notas\ScoreSaver;
use Baja\Notas\ScoreSheet;
use Baja\Posicoes\PositionStage;
use Baja\ResultsCheck\UnknownVariables;
use Throwable;

/**
 * What the prova editor shows next to a config that is being written: the
 * form the judge would get, the names each formula can use, who uses each
 * name, and one car's calculation, step by step, with the numbers it has or
 * others to try.
 *
 * Nothing is stored, and nothing is decided here: the form is the score
 * screens' own (ScoreSheet), numbers to try become values as in a judge's
 * save (ScoreSaver), and the calculation is the car's own (CarSteps). The
 * other cars are worked out too, because the totals ($Tmin) need them.
 */
final class ProvaPreview
{
    /**
     * @param Draft $draft a prova's config, as it is being typed
     * @param ?int  $car   the car to work out; null for the first one that has a score
     * @param ?array<string, string|list<string>> $typed numbers to try, as the judge's form
     *              would send them; null for what the car has. In a rolling prova, one more entry
     * @return ?array<string, mixed> schema ConfigPreview of docs/app-api.yaml; null when the
     *              text cannot be read, or is a bracket's
     */
    public static function of(Draft $draft, ?int $car, ?array $typed): ?array
    {
        $params = $draft->json->value;
        if (!is_object($params) || ($params->type ?? null) === 'tournament' || !self::hasTheRightShape($params)) {
            return null;
        }
        return ConfigValidator::safely(static function () use ($draft, $params, $car, $typed): array {
            $prova = new Prova();
            $prova->setEventoId($draft->eventId);
            $prova->setProvaId($draft->id);
            $prova->setParams($params);
            $prova->setTotals((object) []);
            $entries = [];
            foreach (EventEntries::of($draft->eventId, [$draft->id])[$draft->id] ?? [] as $entry) {
                $entry->setProva($prova);
                $entries[(int) $entry->getEquipeId()] = $entry;
            }
            $teams = [];
            foreach (EquipeQuery::create()->filterByEventoId($draft->eventId)->orderByEquipeId()->find() as $team) {
                if ($team->getPresente() || isset($entries[(int) $team->getEquipeId()])) {
                    $teams[(int) $team->getEquipeId()] = $team;
                }
            }
            $chosen = $teams[$car ?? array_key_first($entries) ?? array_key_first($teams)] ?? null;
            $form = self::form($prova);
            $formulas = self::formulas($prova, $entries);
            $uses = NameUses::of($prova, $entries);
            [$shown, $results] = $chosen === null || $form === null ? [null, []] : self::car($prova, $form['kind'], $entries, $chosen, $typed);
            return [
                'form' => $form,
                'formulas' => array_map(static fn(array $formula): array => $formula + ['results' => $results[implode('/', $formula['path'])] ?? null], $formulas),
                'uses' => $uses,
                'cars' => array_values(array_map(static fn(Equipe $team): array => [
                    'number' => (int) $team->getEquipeId(),
                    'team' => (string) $team->getEquipe(),
                    'has_score' => isset($entries[(int) $team->getEquipeId()]),
                ], $teams)),
                'car' => $shown,
            ];
        });
    }

    /** Whether the calculation can start. What is wrong is the validator's to say. */
    private static function hasTheRightShape(object $params): bool
    {
        foreach (['vars', 'min_max', 'pontos', 'posicoes'] as $group) {
            $formulas = $params->$group ?? [];
            if (!is_object($formulas) && $formulas !== []) {
                return false;
            }
            foreach (array_keys((array) $formulas) as $name) {
                if (!VariableName::isValid((string) $name)) {
                    return false;
                }
            }
        }
        return is_array($params->inputs ?? []);
    }

    /** @return ?array<string, mixed> null while a field still lacks something the form needs */
    private static function form(Prova $prova): ?array
    {
        try {
            foreach ($prova->getExpandedInputs()->inputs as $field) {
                $isChoice = str_starts_with((string) ($field->type ?? ''), 'enum');
                if (!isset($field->code, $field->name, $field->type) || ($isChoice && !is_array($field->options ?? null) && !is_object($field->options ?? null))) {
                    return null;
                }
            }
            return ScoreSheet::form($prova, ManualScoreFields::engineOwnedFields($prova));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<int, Input> $entries @return list<array{path: list<string>, names: list<string>}> */
    private static function formulas(Prova $prova, array $entries): array
    {
        return array_map(
            static fn(array $formula): array => ['path' => array_map('strval', $formula['path']), 'names' => $formula['names']],
            UnknownVariables::namesInProva($prova, $entries),
        );
    }

    /**
     * @param array<int, Input> $entries by car
     * @param ?array<string, string|list<string>> $typed
     * @return array{array<string, mixed>, array<string, array<string, mixed>>} the car, and what each formula gives (FormulaResults)
     */
    private static function car(Prova $prova, string $kind, array $entries, Equipe $team, ?array $typed): array
    {
        $number = (int) $team->getEquipeId();
        $fields = $prova->getParamsInputs();
        $hasScore = isset($entries[$number]);
        if ($typed !== null) {
            $entries[$number] ??= self::newEntry($prova, $team);
            $stored = json_decode((string) json_encode($entries[$number]->getDados() ?? []), true) ?? [];
            $values = ScoreSaver::values($fields, $typed, ManualScoreFields::engineOwnedFields($prova));
            $entries[$number]->setDados($kind === ScoreSheet::ROLLING
                ? RollingEntries::add($stored, [...$values, RollingEntries::TIME => time()])
                : ScoreSaver::after($prova, $stored, $values));
        }
        $entry = $entries[$number] ?? null;
        $shown = ScoreSheet::stored($kind, $fields, ['dados' => $entry === null ? null : json_encode($entry->getDados()), 'versao' => 0]);
        $steps = self::steps($prova, $entries, $number);
        $own = $steps[$number] ?? [];
        return [[
            'number' => $number,
            'has_score' => $hasScore,
            'disqualified' => (bool) $team->getDesclassificado(),
            'values' => $shown['values'],
            'entries' => $shown['entries'],
            'given' => self::given($own),
            'steps' => array_map(static fn(array $step): array => [
                'group' => $step['group'],
                'name' => $step['name'],
                'formula' => is_scalar($step['formula']) ? (string) $step['formula'] : '',
                'values' => self::pairs($step['values']),
                'result' => $step['result'],
                'failed' => $step['failed'],
            ], $own),
        ], FormulaResults::of($prova, $entries, $steps)];
    }

    private static function newEntry(Prova $prova, Equipe $team): Input
    {
        $entry = new Input();
        $entry->setEquipe($team);
        $entry->setProva($prova);
        $entry->setDados((object) []);
        return $entry;
    }

    /**
     * Prova::workOutPoints(), in memory, listening to every car.
     *
     * @param array<int, Input> $entries by car
     * @return array<int, list<array<string, mixed>>> CarSteps' of each car; the numbers read, only for the chosen one
     */
    private static function steps(Prova $prova, array $entries, int $chosen): array
    {
        $steps = [];
        foreach ($entries as $number => $entry) {
            $steps[$number] = CarSteps::vars($entry, $number === $chosen);
        }
        $prova->setTotals($prova->totalsOf($entries));
        PositionStage::apply($prova, $entries);
        foreach ($entries as $number => $entry) {
            $steps[$number] = [...$steps[$number], ...CarSteps::points($entry, $number === $chosen)];
        }
        return $steps;
    }

    /**
     * What there was before the first formula of each group ran.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<array{group: string, values: list<array{name: string, value: mixed}>}>
     */
    private static function given(array $steps): array
    {
        $given = [];
        foreach ($steps as $step) {
            // A rolling prova's own list of entries is no value to show.
            $given[$step['group']] ??= ['group' => $step['group'], 'values' => self::pairs(array_diff_key($step['given'], ['entries' => true]))];
        }
        return array_values($given);
    }

    /** @param array<string, mixed> $values @return list<array{name: string, value: mixed}> */
    private static function pairs(array $values): array
    {
        return array_map(static fn(string|int $name, mixed $value): array => ['name' => (string) $name, 'value' => $value], array_keys($values), $values);
    }
}
