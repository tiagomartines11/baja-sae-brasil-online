<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Formula\FailureEngine;
use Baja\Formula\FormulaOrder;
use Baja\Formula\SafeEngine;
use Baja\Formula\Syntax\FormulaSyntaxError;
use Baja\Formula\VariableName;
use Baja\Model\Input;
use Baja\Model\Prova;
use Baja\Posicoes\EventGraph;
use Baja\Posicoes\PosicoesRules;
use Baja\Repeat\InputGroups;
use Baja\Repeat\RepeatedColumns;
use Baja\ResultsCheck\Finding;
use Baja\ResultsCheck\FormulaSlot;
use Baja\ResultsCheck\ProvaCheck;
use Baja\ResultsCheck\ResultadoCheck;
use Baja\Site\MenuLink;

/**
 * Says what is wrong with a config: the one validator of the new editors.
 *
 * ERRORS stop a save: the JSON cannot be read, a formula cannot be read, a
 * field has no code, formulas need each other in a circle... WARNINGS are
 * probably mistakes, but the config works: a variable nobody gives, a column
 * empty for every car.
 *
 * It decides little by itself. The rules of repeated groups and columns, of
 * "posicoes", of the formulas and of what a variable can see are those that
 * the calculation and the config check already use.
 *
 * problems() compares with the stored config: what was wrong before is
 * marked, and does not stop a save (Problem::blocks()). Somebody fixing one
 * thing in an old config must not be forced to fix all of it.
 *
 * Every formula runs in SafeEngine, whichever engine the site uses: here the
 * text comes straight from a person.
 */
final class ConfigValidator
{
    private const PROVA_KEYS = ['type', 'inputs', 'vars', 'min_max', 'posicoes', 'pontos', 'contagem', 'contagem_salvo', 'seeding', 'tournament', 'status'];
    private const PROVA_TYPES = ['normal', 'rolling', 'laps', 'tournament'];
    private const FIELD_KEYS = ['code', 'name', 'type', 'pass', 'xor', 'sensitive', 'options', 'multiple', 'precision', 'negative'];
    private const FIELD_TYPES = ['number', 'time', 'enum', 'enum-assoc'];
    private const RESULTADO_KEYS = ['colunas', 'pos', 'pos_order', 'tiebreak', 'filter', 'authorized_users', 'type'];
    private const COLUMN_KEYS = ['header', 'val', 'val_spoilers', 'val_api', 'highlight', 'size', 'sort', 'hidden', 'repetir'];

    /** @var list<Problem> */
    private array $found = [];

    /** @param EventGraph $graph the event's configs as stored */
    private function __construct(private readonly Draft $draft, private readonly EventGraph $graph)
    {
    }

    /**
     * Everything to say about the draft, errors first, in the order of the text.
     *
     * @param ?Draft $stored the config it would replace, or was copied from; null for one written from nothing
     * @return list<Problem>
     */
    public static function problems(Draft $draft, ?Draft $stored): array
    {
        $graph = EventGraph::load($draft->eventId);
        $problems = (new self($draft, $graph))->check($stored);
        if ($stored !== null) {
            // The same problem twice before and three times now: one is new.
            $before = array_count_values(array_map(static fn(Problem $problem): string => $problem->key(), (new self($stored, $graph))->check($stored)));
            foreach ($problems as $index => $problem) {
                if (($before[$problem->key()] ?? 0) > 0) {
                    $before[$problem->key()]--;
                    $problems[$index] = $problem->known();
                }
            }
        }
        usort($problems, static fn(Problem $a, Problem $b): int => [!$a->blocks(), $a->severity, $a->line ?? 0] <=> [!$b->blocks(), $b->severity, $b->line ?? 0]);
        return $problems;
    }

    /** @return list<Problem> */
    private function check(?Draft $stored): array
    {
        $json = $this->draft->json;
        if ($json->error !== null) {
            $this->found[] = new Problem(Problem::ERROR, 'json', '', 'O JSON tem um erro de escrita na coluna ' . $json->error['column'] . ': ' . $json->error['message'] . '.', $json->error['line']);
            return $this->found;
        }
        foreach ($json->duplicates as $duplicate) {
            $this->found[] = new Problem(Problem::ERROR, 'duplicate', Messages::place($duplicate['path'], $json->value), 'Este nome aparece duas vezes no mesmo lugar. Só o último valeria.', $duplicate['line']);
        }
        match ($this->draft->kind) {
            ConfigKind::Prova => $this->prova($stored),
            ConfigKind::Resultado => $this->resultado(),
            ConfigKind::Menu => $this->menu(),
        };
        foreach (FormulaRules::reservedNames($this->draft->kind, $json->value) as [$path, $message]) {
            $this->error('name', $path, $message);
        }
        return $this->found;
    }

    // --- A prova ----------------------------------------------------------------

    private function prova(?Draft $stored): void
    {
        $params = $this->draft->json->value;
        if (!is_object($params)) {
            $this->error('shape', [], 'A configuração de uma prova deve ser um objeto: { ... }.');
            return;
        }
        $this->unknownKeys($params, self::PROVA_KEYS, []);
        if (isset($params->type) && $params->type !== '' && !in_array($params->type, self::PROVA_TYPES, true)) {
            $this->warning('shape', ['type'], 'Este tipo não existe. Os que existem são: ' . implode(', ', self::PROVA_TYPES) . '. Como está, a prova funciona como "rolling".');
        }
        $this->counting($params, $stored);
        $this->fields($params);
        $namesAreFine = true;
        foreach (['vars', 'min_max', 'pontos'] as $group) {
            $namesAreFine = $this->formulas($params, $group) && $namesAreFine;
        }
        foreach (FormulaRules::formulas(ConfigKind::Prova, $params) as $slot) {
            $this->formula($slot->formula, $slot->path);
        }
        foreach (InputGroups::errorsOfParams($params) as $message) {
            $this->error('repeated', ['inputs'], $message);
        }
        foreach (PosicoesRules::errorsForProva($this->graph, $this->draft->id, $params) as $message) {
            $this->error('positions', ['posicoes'], $message);
        }
        foreach (['vars', 'min_max', 'pontos', 'posicoes'] as $group) {
            if (isset($params->$group) && !is_object($params->$group)) {
                return;  // said above; the calculation cannot even start
            }
        }
        $this->calculated($params, $namesAreFine);
    }

    /**
     * The settings of the lap counting live in the same JSON, but have their
     * own page, which checks them against the race. Here they stay as stored.
     */
    private function counting(object $params, ?Draft $stored): void
    {
        $before = is_object($stored?->json->value) ? $stored->json->value : (object) [];
        foreach (['contagem', 'contagem_salvo'] as $key) {
            if (($params->$key ?? null) != ($before->$key ?? null)) {
                $this->error('counting', [$key], 'A configuração da contagem de voltas não muda por aqui: use a página da contagem. Deixe "' . $key . '" como estava.');
            }
        }
    }

    private function fields(object $params): void
    {
        $inputs = $params->inputs ?? [];
        if (!is_array($inputs)) {
            $this->error('shape', ['inputs'], '"inputs" deve ser uma lista: [ ... ].');
            return;
        }
        $codes = [];
        foreach ($inputs as $index => $field) {
            if (InputGroups::isGroup($field)) {
                foreach (is_array($field->inputs ?? null) ? $field->inputs : [] as $inner => $one) {
                    $this->field($one, ['inputs', $index, 'inputs', $inner]);
                }
                continue;
            }
            $code = $this->field($field, ['inputs', $index]);
            if ($code !== null && isset($codes[$code]) && !InputGroups::hasGroups($inputs)) {
                $this->error('field', ['inputs', $index], 'O código ' . $code . ' já é de outro campo.', 'campo ' . $code);
            }
            $codes[$code ?? ''] = true;
        }
    }

    /**
     * @param list<string|int> $path
     * @return ?string its code, when it has a good one
     */
    private function field(mixed $field, array $path): ?string
    {
        if (!is_object($field)) {
            $this->error('field', $path, 'Cada campo deve ser um objeto: {"code": ..., "name": ..., "type": ...}.');
            return null;
        }
        $code = is_string($field->code ?? null) ? $field->code : '';
        $where = $code === '' ? 'campo ' . ((int) end($path) + 1) : 'campo ' . $code;
        if (!VariableName::isValid($code)) {
            $this->error('field', $path, 'O campo precisa de um código ("code") com letras sem acento, números e _, sem começar com número.', $where);
            $code = null;
        }
        if (!is_string($field->name ?? null) || trim($field->name) === '') {
            $this->error('field', $path, 'O campo precisa de um nome ("name"), que o juiz vai ler.', $where);
        }
        $type = $field->type ?? null;
        if (!in_array($type, self::FIELD_TYPES, true)) {
            $this->warning('field', $path, 'O tipo (' . json_encode($type, JSON_UNESCAPED_UNICODE) . ') não é ' . implode(', ', self::FIELD_TYPES) . '. O campo funciona como "number".', $where);
        } elseif (str_starts_with($type, 'enum') && ((array) ($field->options ?? []) === [] || is_scalar($field->options))) {
            $this->error('field', $path, 'O campo é de escolha, mas não tem opções ("options").', $where);
        }
        $this->unknownKeys($field, self::FIELD_KEYS, $path, $where);
        return $code;
    }

    /** One of vars, min_max and pontos. @return bool whether the names can be used by the calculation */
    private function formulas(object $params, string $group): bool
    {
        $formulas = $params->$group ?? null;
        if ($formulas === null) {
            return true;
        }
        if (!is_object($formulas)) {
            // An empty list is what PHP writes for an empty object.
            if ($formulas !== []) {
                $this->error('shape', [$group], '"' . $group . '" deve ser um objeto: {"NOME": "fórmula"}.');
            }
            return $formulas === [];
        }
        $fine = true;
        foreach (array_keys((array) $formulas) as $name) {
            if (!VariableName::isValid((string) $name)) {
                $this->error('name', [$group, $name], 'O nome deve ter só letras sem acento, números e _, sem começar com número. Outras fórmulas usam ele com "$" na frente.');
                $fine = false;
            }
        }
        $order = $group === 'pontos' ? FormulaOrder::ofPontos((array) $formulas) : FormulaOrder::of((array) $formulas);
        foreach ($order->circles as $circle) {
            $this->error('circle', [$group, $circle[0]], 'Estas fórmulas precisam uma da outra, em círculo: ' . implode(', ', $circle) . '. Nenhuma pode ser calculada primeiro.', $group, array_map(static fn(string $name): array => [$group, $name], $circle));
        }
        return $fine;
    }

    /** What only shows when the prova is calculated, with the entries it has now. */
    private function calculated(object $params, bool $namesAreFine): void
    {
        $prova = new Prova();
        $prova->setEventoId($this->draft->eventId);
        $prova->setProvaId($this->draft->id);
        $prova->setParams($params);
        $prova->setTotals((object) []);
        $inputs = EventEntries::of($this->draft->eventId, [$this->draft->id])[$this->draft->id] ?? [];
        foreach ($inputs as $input) {
            $input->setProva($prova);
        }
        $failures = new FailureEngine(new SafeEngine());
        $findings = self::safely(function () use ($prova, $inputs, $namesAreFine): array {
            if ($namesAreFine && $inputs !== []) {
                foreach ($inputs as $input) {
                    $input->updateVars();
                }
                $prova->setTotals($prova->totalsOf($inputs));
            }
            return ProvaCheck::run($prova, $inputs)['findings'];
        }, $failures);
        $this->findings($findings, $failures);
        foreach (PosicoesRules::warningsForProva($this->graph->withProva($this->draft->id, $params), $this->draft->id) as $ignored) {
            $this->warning('spoiler', ['posicoes'], 'A prova usa a posição de um resultado que está escondido por spoilers, e os pontos dela aparecem em outro resultado sem spoilers. Eles revelariam a classificação.');
            break;
        }
    }

    // --- A resultado -------------------------------------------------------------

    private function resultado(): void
    {
        $colunas = $this->draft->json->value;
        if (!is_object($colunas)) {
            $this->error('shape', [], 'A configuração de um resultado deve ser um objeto: {"colunas": [ ... ]}.');
            return;
        }
        $known = EventEntries::provaIds($this->draft->eventId);
        foreach (array_diff($this->draft->provas, $known) as $missing) {
            $this->warning('inputs', [], 'A prova ' . $missing . ' não existe neste evento.', 'provas');
        }
        $this->unknownKeys($colunas, self::RESULTADO_KEYS, []);
        $isBracket = ($colunas->type ?? null) === 'tournament';  // it shows the bracket, not columns
        $mistakes = $isBracket ? [] : ResultadoShape::mistakes($colunas);
        foreach ($mistakes as [$path, $message]) {
            $this->error('shape', $path, $message);
        }
        if ($mistakes === []) {
            foreach (PosicoesRules::errorsForResultado($this->graph, $this->draft->id, $this->draft->provas, $colunas) as $message) {
                $this->error('positions', [], $message);
            }
        }
        if ($isBracket) {
            return;
        }
        foreach (is_array($colunas->colunas ?? null) ? $colunas->colunas : [] as $index => $column) {
            if (is_object($column)) {
                $this->unknownKeys($column, self::COLUMN_KEYS, ['colunas', $index]);
            }
        }
        foreach (RepeatedColumns::errors($colunas) as $message) {
            $this->error('repeated', ['colunas'], $message);
        }
        if ($mistakes !== []) {
            return;
        }
        foreach (FormulaSlot::ofResultado($colunas) as $slot) {
            $this->formula($slot->formula, $slot->path);
        }
        $entries = array_merge(...array_values(EventEntries::of($this->draft->eventId, $this->draft->provas)));
        $teams = array_map(EventEntries::teamInput(...), $entries);
        $declared = EventEntries::declared($this->draft->eventId, $this->draft->provas);
        $failures = new FailureEngine(new SafeEngine());
        $this->findings(self::safely(static fn(): array => ResultadoCheck::run($colunas, $teams, $declared)['findings'], $failures), $failures);
        $this->repeatedOnce($colunas);
    }

    /**
     * What was found in the lines of a repeated column, once, in the formula
     * as it is written (RepeatedProblem). The first line with it speaks for
     * the others: with "repetir" too high, the first one with nothing to read.
     */
    private function repeatedOnce(object $colunas): void
    {
        $kept = [];
        foreach ($this->found as $problem) {
            $path = $problem->paths[0] ?? [];
            $column = count($path) === 4 && $path[0] === 'colunas' ? $colunas->colunas[(int) $path[1]] : null;
            $written = RepeatedColumns::isRepeated($column) ? ($column->{$path[2]} ?? null) : null;
            if (!is_string($written)) {
                $kept[] = $problem;
                continue;
            }
            $inText = array_slice($path, 0, 3);
            $once = RepeatedProblem::inText($problem, $written, (int) $path[3] + 1, $inText, Messages::place($inText, $colunas));
            $kept[json_encode([$once->code, $inText, $once->marks === [] ? $once->message : $once->marks])] ??= $once;
        }
        $this->found = array_values($kept);
    }

    // --- The menu ------------------------------------------------------------------

    private function menu(): void
    {
        $menu = $this->draft->json->value;
        if ($menu === null) {
            return;  // no menu: the site shows only its fixed items
        }
        if (!is_array($menu)) {
            $this->error('shape', [], 'O menu deve ser uma lista: [ ... ].');
            return;
        }
        $resultados = EventEntries::resultadoIds($this->draft->eventId);
        $resultado = function (mixed $id, array $path) use ($resultados): void {
            if (!is_string($id) || $id === '') {
                $this->error('menu', $path, 'Este item deve ser o código de um resultado, entre aspas.');
            } elseif (!in_array($id, $resultados, true)) {
                $this->warning('menu', $path, 'O resultado ' . $id . ' não existe neste evento: o menu mostraria o código, e a página não abriria.');
            }
        };
        foreach ($menu as $index => $item) {
            if (!is_object($item)) {
                $resultado($item, [$index]);
                continue;
            }
            foreach ((array) $item as $label => $target) {
                $path = [$index, (string) $label];
                if (is_string($target)) {
                    $this->menuLink($target, $path);
                    continue;
                }
                if (!is_array($target) && !is_object($target)) {
                    $this->error('menu', $path, 'Depois do nome deve vir um link entre aspas, ou a lista do submenu.');
                    continue;
                }
                foreach ((array) $target as $key => $value) {
                    $inner = [...$path, $key];
                    if (is_string($value) && str_contains($value, 'php')) {
                        $this->menuLink($value, $inner);  // a link, as the site decides it
                        continue;
                    }
                    if (is_string($value) && preg_match('#^(https?:)?/|\.\w+$#', $value) === 1) {
                        $this->error('menu', $inner, 'Dentro de um submenu, só vira link o endereço que tem "php". Este seria tratado como um resultado, e não abriria.');
                        continue;
                    }
                    $resultado($value, $inner);
                }
            }
        }
    }

    /** @param list<string|int> $path */
    private function menuLink(string $address, array $path): void
    {
        if (!MenuLink::isAllowed($address)) {
            $this->error('menu', $path, 'O link deve começar com https:// ou http://, ou ser um endereço do próprio site, como mapa.php.');
        }
    }

    // --- Shared ----------------------------------------------------------------------

    /** @param list<string|int> $path */
    private function formula(mixed $formula, array $path): void
    {
        $error = FormulaRules::whyUnreadable($formula);
        if ($error !== null) {
            $this->error('formula', $path, Messages::syntax($error), marks: $error instanceof FormulaSyntaxError
                ? [Mark::of((string) $formula, $error->offset, $error->offset + $error->length)] : []);
        }
    }

    /** @param list<Finding> $findings */
    private function findings(array $findings, FailureEngine $failures): void
    {
        foreach ($findings as $finding) {
            // The errors these two find were said with the rule's own words.
            if (in_array($finding->problem, [Finding::REPEATED, Finding::POSITIONS], true)) {
                continue;
            }
            // A formula that cannot be read "fails" for every car: said already.
            if ($finding->problem === Finding::FORMULA_ERROR && FormulaRules::whyUnreadable($finding->formula) !== null) {
                continue;
            }
            // A circle is an error of its own, with every name in it.
            if (($finding->facts['reason'] ?? null) === 'circle') {
                continue;
            }
            $path = $finding->slot?->path ?? match ($finding->problem) {
                Finding::EMPTY_COLUMN => ['colunas', $finding->facts['column'], 'val'],
                Finding::RANKING => [$finding->facts['reason'] === 'order' ? 'pos_order' : 'pos'],
                default => [],
            };
            [$code, $message] = Messages::finding($finding);
            $this->warning($code, $path, $message, marks: self::marks($finding, $failures), suggestion: $finding->facts['closest'] ?? null);
        }
    }

    /**
     * Where in the formula it is: a name, everywhere it is written; or what failed.
     *
     * @return list<Mark>
     */
    private static function marks(Finding $finding, FailureEngine $failures): array
    {
        $formula = $finding->formula;
        if (!is_scalar($formula)) {
            return [];
        }
        if ($finding->problem === Finding::UNKNOWN_VARIABLE) {
            $name = (string) $finding->facts['variable'];
            return array_map(static fn(int $from): Mark => Mark::of((string) $formula, $from, $from + 1 + strlen($name)), SafeEngine::read($formula)->places[$name]);
        }
        $part = $finding->problem === Finding::FORMULA_ERROR ? $failures->partOf($formula, $finding->detail) : null;
        return $part === null ? [] : [Mark::of((string) $formula, ...$part)];
    }

    /**
     * @param list<string> $known
     * @param list<string|int> $path
     */
    private function unknownKeys(object $part, array $known, array $path, ?string $where = null): void
    {
        foreach (array_diff(array_map('strval', array_keys((array) $part)), $known) as $key) {
            $this->warning('unknown_key', [...$path, $key], 'O site não usa "' . $key . '". Confira se o nome está certo.', $where);
        }
    }

    /**
     * @param list<string|int> $path
     * @param list<list<string|int>> $paths when it is about several parts
     * @param list<Mark> $marks
     */
    private function error(string $code, array $path, string $message, ?string $where = null, array $paths = [], array $marks = []): void
    {
        $this->add(Problem::ERROR, $code, $path, $message, $where, $paths, $marks);
    }

    /** @param list<string|int> $path @param list<Mark> $marks */
    private function warning(string $code, array $path, string $message, ?string $where = null, array $marks = [], ?string $suggestion = null): void
    {
        $this->add(Problem::WARNING, $code, $path, $message, $where, marks: $marks, suggestion: $suggestion);
    }

    private function add(string $severity, string $code, array $path, string $message, ?string $where, array $paths = [], array $marks = [], ?string $suggestion = null): void
    {
        $json = $this->draft->json;
        $this->found[] = new Problem($severity, $code, $where ?? ($path === [] ? '' : Messages::place($path, $json->value)), $message, $path === [] ? null : $json->line($path),
            paths: array_map(static fn(array $part): array => array_map('strval', $part), $paths !== [] ? $paths : ($path === [] ? [] : [$path])), marks: $marks, suggestion: $suggestion);
    }

    /** Runs $work with SafeEngine as the formulas' engine. $listening: the same, inside one that takes notes. */
    public static function safely(callable $work, ?FailureEngine $listening = null): mixed
    {
        $before = Input::setFormulaEngine($listening ?? new SafeEngine());
        try {
            return $work();
        } finally {
            Input::setFormulaEngine($before);
        }
    }
}
