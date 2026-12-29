<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Contagem\Engine\Settings;
use Baja\Contagem\Review\ManualScoreFields;
use Baja\Formula\SafeEngine;
use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\Model\ProvaQuery;
use Baja\Model\ResultadoQuery;
use Baja\Notas\RollingEntries;
use Baja\Notas\ScoreSheet;
use Baja\Repeat\ExpandedInputs;
use Baja\Repeat\InputGroups;
use Baja\Results\ResultsConfig;
use Baja\ResultsCheck\FormulaSlot;
use Baja\ResultsCheck\UnknownVariables;
use Throwable;

/**
 * Who uses each name a prova gives: its fields ($T_1), and the names of its
 * formulas ($ACE, and $ACEmax for a total). The prova editor shows it before
 * a name is changed or removed, because whoever used the old name gets an
 * empty value from then on.
 *
 * A field and a formula may have the same name: the field T, and "T": "$T" in
 * min_max. Then $T is one thing in min_max and another in pontos. Who gives
 * the value in each place is decided where the config check decides what is
 * known there (UnknownVariables), not here.
 */
final class NameUses
{
    private const TOTALS = ['max', 'min', 'com', 'count', 'sum', 'avg'];

    /** @var list<array{path: list<string>, names: list<string>, stage: list<string>}> what gives names */
    private array $givers = [];

    /**
     * @param array<int, Input> $entries the prova's scores as they are stored
     */
    private function __construct(private readonly Prova $prova, private readonly array $entries)
    {
        $params = $prova->getParams();
        foreach (is_array($params->inputs ?? null) ? $params->inputs : [] as $index => $item) {
            $path = ['inputs', (string) $index];
            if (!InputGroups::isGroup($item)) {
                $this->field($item, $path, null);
                continue;
            }
            $times = is_int($item->repetir ?? null) ? min(max($item->repetir, 0), InputGroups::MOST_REPETITIONS) : 0;
            $first = count($this->givers);
            foreach (is_array($item->inputs ?? null) ? $item->inputs : [] as $inner => $field) {
                $this->field($field, [...$path, 'inputs', (string) $inner], $times);
            }
            // The group itself: whatever its fields give.
            $names = array_merge(...array_column(array_slice($this->givers, $first), 'names'));
            $this->givers[] = ['path' => $path, 'names' => $names, 'stage' => ['inputs']];
        }
        foreach (['vars', 'min_max', 'posicoes', 'pontos'] as $group) {
            foreach (array_keys((array) ($params->$group ?? [])) as $name) {
                $name = (string) $name;
                $totals = $group === 'min_max' ? array_map(static fn(string $total): string => $name . $total, self::TOTALS) : [];
                $this->givers[] = ['path' => [$group, $name], 'names' => [$name, ...$totals], 'stage' => [$group, $name]];
            }
        }
    }

    /** @param list<string> $path @param ?int $times of its group; null outside one */
    private function field(mixed $field, array $path, ?int $times): void
    {
        $code = is_object($field) && is_scalar($field->code ?? null) ? (string) $field->code : '';
        if ($code === '') {
            $names = [];
        } elseif ($times === null) {
            $names = [$code];
        } else {
            $names = [...array_map(static fn(int $number): string => $code . '_' . $number, $times > 0 ? range(1, $times) : []), $code . ExpandedInputs::LIST_SUFFIX];
        }
        $this->givers[] = ['path' => $path, 'names' => $names, 'stage' => ['inputs']];
    }

    /**
     * @param array<int, Input> $entries
     * @return list<array<string, mixed>> schema ConfigUse of docs/app-api.yaml: one for each field, repeated group and formula
     */
    public static function of(Prova $prova, array $entries): array
    {
        $uses = new self($prova, $entries);
        $inside = UnknownVariables::readsInProva($prova, $entries);
        $outside = [...$uses->resultados(), ...$uses->brackets(), ...$uses->counting()];
        return array_map(static function (array $giver) use ($uses, $inside, $outside): array {
            $isField = $giver['stage'] === ['inputs'];
            $formulas = [];
            foreach ($inside as $formula) {
                $names = self::given($giver, $formula['reads']);
                if ($names !== []) {
                    $formulas[] = ['path' => array_map('strval', $formula['path']), 'names' => $names];
                }
            }
            $elsewhere = [];
            foreach ($outside as $place) {
                $names = self::given($giver, $place['reads']);
                if ($names === []) {
                    continue;
                }
                $key = $place['kind'] . $place['id'];
                $elsewhere[$key] ??= ['kind' => $place['kind'], 'id' => $place['id'], 'name' => $place['name'], 'places' => []];
                $elsewhere[$key]['places'][] = ['where' => $place['where'], 'names' => $names];
            }
            return ['path' => $giver['path'], 'formulas' => $formulas, 'elsewhere' => array_values($elsewhere)] + ($isField ? $uses->scores($giver['names']) : ['cars' => 0, 'scores' => (object) []]);
        }, $uses->givers);
    }

    /**
     * @param array{names: list<string>, stage: list<string>} $giver
     * @param array<string, list<string>> $reads
     * @return list<string> the names it gives, of those that are read
     */
    private static function given(array $giver, array $reads): array
    {
        return array_values(array_filter($giver['names'], static fn(string $name): bool => ($reads[$name] ?? null) === $giver['stage']));
    }

    /** @param list<string> $names @return array{cars: int, scores: object} the cars with a value in any of them, and in each */
    private function scores(array $names): array
    {
        $cars = 0;
        $scores = [];
        foreach ($this->entries as $entry) {
            $data = json_decode((string) json_encode($entry->getDados() ?? []), true) ?? [];
            $forms = $this->prova->isRolling() ? RollingEntries::of($data) : [$data];
            $filled = array_filter($names, static fn(string $name): bool => array_filter($forms, static fn(array $form): bool => ScoreSheet::text($form[$name] ?? null) !== null) !== []);
            $cars += $filled === [] ? 0 : 1;
            foreach ($filled as $name) {
                $scores[$name] = ($scores[$name] ?? 0) + 1;
            }
        }
        return ['cars' => $cars, 'scores' => (object) $scores];
    }

    /**
     * What each name is, for whoever reads the prova from outside: its points
     * come over its formulas, and those over its fields. The totals stay inside.
     *
     * @return array<string, list<string>> name => stage
     */
    private function seenFromOutside(): array
    {
        $seen = [];
        foreach ($this->givers as $giver) {
            $names = $giver['stage'][0] === 'inputs'
                ? array_filter($giver['names'], static fn(string $name): bool => !str_ends_with($name, ExpandedInputs::LIST_SUFFIX))
                : [$giver['path'][1]];
            foreach ($names as $name) {
                // In a rolling prova the fields of each entry come last (Results\Build\TeamEntries).
                if (!$this->prova->isRolling() || ($seen[$name] ?? null) !== ['inputs']) {
                    $seen[$name] = $giver['stage'];
                }
            }
        }
        return $seen;
    }

    /** The results pages that read this prova. @return list<array<string, mixed>> */
    private function resultados(): array
    {
        $places = [];
        $seen = $this->seenFromOutside();
        foreach (ResultadoQuery::create()->filterByEventoId($this->prova->getEventoId())->orderByResultadoId()->find() as $resultado) {
            $colunas = $resultado->getColunas();
            if (!is_object($colunas) || !in_array((string) $this->prova->getProvaId(), array_map('strval', (array) $resultado->getInputs()), true)) {
                continue;
            }
            $place = static fn(string $where, array $reads): array => ['kind' => 'resultado', 'id' => (string) $resultado->getResultadoId(), 'name' => (string) $resultado->getNome(), 'where' => $where, 'reads' => $reads];
            $config = ResultsConfig::fromColunas($colunas);
            $columns = [];
            foreach (array_keys((array) ($colunas->colunas ?? null)) as $position => $index) {
                $columns[$index] = (string) $config->columns[$position]->key();
            }
            foreach (FormulaSlot::ofResultado($colunas) as $slot) {
                // A column to the left with the same name comes over the prova's.
                $isColumn = $slot->path[0] === 'colunas';
                $left = $isColumn ? array_slice($columns, 0, (int) array_search($slot->path[1], array_keys($columns), true)) : $columns;
                $where = $isColumn ? Messages::place(array_slice($slot->path, 0, 2), $colunas) : 'desempate';
                $places[] = $place($where, array_diff_key(array_intersect_key($seen, array_flip(self::variables($slot->formula))), array_flip($left)));
            }
            foreach (['classificação' => $config->rankingKey(), 'filtro' => $config->filter] as $where => $name) {
                if (is_string($name) && isset($seen[$name]) && ($where === 'filtro' || !in_array($name, $columns, true))) {
                    $places[] = $place($where, [$name => $seen[$name]]);
                }
            }
        }
        return $places;
    }

    /** The brackets of the event that choose or seed their cars with this prova. @return list<array<string, mixed>> */
    private function brackets(): array
    {
        $places = [];
        $seen = $this->seenFromOutside();
        foreach (ProvaQuery::create()->filterByEventoId($this->prova->getEventoId())->orderByProvaId()->find() as $prova) {
            $seeding = is_object($prova->getParams()) ? ($prova->getParams()->seeding ?? null) : null;
            if ($prova->getProvaId() === $this->prova->getProvaId() || !is_object($seeding)) {
                continue;
            }
            $able = $seeding->able ?? null;
            foreach (['quem participa' => $able, ...array_values((array) ($seeding->classification ?? []))] as $title => $criterion) {
                if (is_object($criterion) && in_array((string) $this->prova->getProvaId(), array_filter((array) ($criterion->inputs ?? []), is_string(...)), true)) {
                    $where = is_string($title) ? $title : 'critério "' . (is_scalar($criterion->title ?? null) ? $criterion->title : $title + 1) . '"';
                    $places[] = ['kind' => 'prova', 'id' => (string) $prova->getProvaId(), 'name' => (string) $prova->getNome(), 'where' => $where,
                        'reads' => array_intersect_key($seen, array_flip(self::variables($criterion->formula ?? null)))];
                }
            }
        }
        return $places;
    }

    /** The lap counting asks one of the fields which cars race. @return list<array<string, mixed>> */
    private function counting(): array
    {
        if (!ManualScoreFields::isLapsProva($this->prova)) {
            return [];
        }
        $field = Settings::fromArray($this->prova->getParams()->contagem ?? null)->campoClassificacao;
        return $field === null || $field === '' ? []
            : [['kind' => 'contagem', 'id' => (string) $this->prova->getProvaId(), 'name' => (string) $this->prova->getNome(), 'where' => 'campo de classificação', 'reads' => [$field => ['inputs']]]];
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
