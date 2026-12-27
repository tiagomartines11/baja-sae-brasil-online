<?php
declare(strict_types=1);

namespace Baja\Rbac\Picker;

use Baja\Rbac\GrantableNodes;
use Baja\Rbac\Role\Role;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Closure;

/**
 * The "Onde" of the role page's form, step by step (BAJAAPP-116): first
 * the role, then the program, then the event, then the provas and queues,
 * each level listing only what the person giving the role may give it on.
 *
 * HOW DEEP IT GOES is the role's business (its allowed place types):
 *
 *   platform only        nothing to choose: the platform
 *   programa             a program (or "todos os programas de topo")
 *   evento               a program, then one of its events
 *   prova and/or fila    a program, an event, then its provas / queues
 *
 * A type the role also allows ABOVE its deepest one becomes a "whole"
 * choice at the level below it: "o evento inteiro" among the provas,
 * "o programa inteiro" among the events, "Plataforma (tudo)" among the
 * programs.
 *
 * WHAT IS OFFERED: only places where $mayGrantOn says yes, which on the
 * page is GrantableNodes' rule (role.grant on the place or above it), and
 * only provas the role fits: a lap-counting role (lap counter, pit logger)
 * only on provas with lap counting (Role::fitsProvaOfType). A
 * program is listed when the person may give roles on it, or when one of
 * its OWN events (not a sub-program's) has something on offer; so a
 * manager of Baja Sul sees Baja Sul, not Baja SAE BRASIL above it. An
 * event is listed when something in it is on offer. A level with a single
 * option has it chosen (the page shows it as text).
 *
 * WHAT IS SENT: places() turns the rows into places; the page gives them
 * all to RoleGranting::grantOnMany in one go. This class only offers.
 * RoleGranting judges every place again, so nothing here is a security
 * check: a crafted request gets the core's refusals, not a quiet skip.
 *
 * The words are Portuguese because they are the page's.
 */
final class PlacePicker
{
    /** The deepest level a role reaches (depth()). */
    public const DEPTH_NONE = 'nenhum';
    public const DEPTH_PLATFORM = 'plataforma';
    public const DEPTH_PROGRAMA = 'programa';
    public const DEPTH_EVENTO = 'evento';
    public const DEPTH_ITEMS = 'provas';

    /** Special values of the program select. */
    public const PLATFORM = 'platform';
    public const ALL_TOP_PROGRAMS = 'topo';

    /** Special value of the event select: the whole program. */
    public const WHOLE_PROGRAM = 'programa';

    /** @var array<string, bool> node key => answer, so each place is asked once */
    private array $asked = [];

    /**
     * @param Closure(ScopeNode): bool $mayGrantOn may the person giving the role give roles here?
     */
    public function __construct(
        private PlaceCatalog $catalog,
        private Closure $mayGrantOn,
        private EventWindow $window,
    ) {
    }

    /** How far the form goes for this role; DEPTH_NONE until one is chosen. */
    public static function depth(?Role $role): string
    {
        if ($role === null) {
            return self::DEPTH_NONE;
        }
        return match (true) {
            $role->isAllowedAt(ScopeType::PROVA) || $role->isAllowedAt(ScopeType::FILA) => self::DEPTH_ITEMS,
            $role->isAllowedAt(ScopeType::EVENTO) => self::DEPTH_EVENTO,
            $role->isAllowedAt(ScopeType::PROGRAMA) => self::DEPTH_PROGRAMA,
            $role->isAllowedAt(ScopeType::PLATFORM) => self::DEPTH_PLATFORM,
            default => self::DEPTH_NONE,
        };
    }

    /**
     * One row of the form as it should be shown: each level's options and
     * choice, with the defaults filled in (a single option, the event in
     * progress or next). The page prints it; ?lugares=1 sends it to the
     * script, which fills the same elements.
     *
     * @param array{programa: string, evento: string, anteriores: bool} $row
     * @return array{
     *     aviso: ?string,
     *     programa: array{mostrar: bool, opcoes: array<int, array{valor: string, rotulo: string}>, escolhido: ?string},
     *     evento: array{mostrar: bool, opcoes: array<int, array{valor: string, rotulo: string}>, escolhido: ?string, anteriores: bool, mostrandoAnteriores: bool, aviso: ?string},
     *     itens: array{mostrar: bool, inteiro: ?array{valor: string, rotulo: string, marcado: bool}, provas: array<int, array{valor: string, rotulo: string, marcado: bool}>, filas: array<int, array{valor: string, rotulo: string, marcado: bool}>, aviso: ?string},
     *     visto: string
     * }
     */
    public function rowView(?Role $role, array $row, PickerState $state): array
    {
        $depth = self::depth($role);
        $view = [
            'aviso' => null,
            'programa' => ['mostrar' => false, 'opcoes' => [], 'escolhido' => null],
            'evento' => ['mostrar' => false, 'opcoes' => [], 'escolhido' => null, 'anteriores' => false, 'mostrandoAnteriores' => $row['anteriores'], 'aviso' => null],
            'itens' => ['mostrar' => false, 'inteiro' => null, 'provas' => [], 'filas' => [], 'aviso' => null],
            'visto' => '',
        ];
        if ($role === null || $depth === self::DEPTH_NONE || $depth === self::DEPTH_PLATFORM) {
            return $view;
        }

        // The program.
        $programas = $this->programOptions($role);
        $view['programa'] = ['mostrar' => true, 'opcoes' => $programas, 'escolhido' => self::choose($programas, $row['programa'])];
        if ($programas === []) {
            $view['aviso'] = 'Você não pode dar esse papel em nenhum lugar.';
        }
        $programa = $view['programa']['escolhido'];
        $view['visto'] = (string) $programa;
        if ($depth === self::DEPTH_PROGRAMA || $programa === self::PLATFORM) {
            return $view;
        }

        // The levels below are shown as soon as the role reaches them, even
        // empty, so that they do not appear (and push the rest down) when a
        // choice above is made: only what is inside them changes.
        $view['evento']['mostrar'] = true;
        $view['itens']['mostrar'] = $depth === self::DEPTH_ITEMS;
        $view['itens']['aviso'] = 'Escolha o evento.';
        if ($programa === null) {
            $view['evento']['aviso'] = 'Escolha o programa.';
            return $view;
        }

        // The event.
        [$eventos, $older] = $this->eventOptions($role, $programa, $row['anteriores']);
        $escolhido = self::choose($eventos, $row['evento']);
        if ($escolhido === null && $row['evento'] !== '' && !$row['anteriores'] && isset($this->catalog->eventos[$row['evento']])) {
            // An older event chosen before (the form came back after a
            // refusal): list the older ones again, so it stays chosen.
            [$eventos, $older] = $this->eventOptions($role, $programa, true);
            $escolhido = self::choose($eventos, $row['evento']);
            $view['evento']['mostrandoAnteriores'] = $escolhido !== null;
        }
        $escolhido ??= $this->defaultEvent($eventos);
        $view['evento']['opcoes'] = $eventos;
        $view['evento']['escolhido'] = $escolhido;
        $view['evento']['anteriores'] = $older;
        if ($eventos === []) {
            $view['evento']['aviso'] = $older ? 'Nenhum evento recente.' : 'Nenhum evento.';
        }
        $view['visto'] = $programa . '/' . (string) $escolhido;
        if ($escolhido === self::WHOLE_PROGRAM) {
            $view['itens']['mostrar'] = false;
        }
        if ($depth === self::DEPTH_EVENTO || $escolhido === null || $escolhido === self::WHOLE_PROGRAM) {
            return $view;
        }

        // The provas and queues.
        $view['itens'] = ['mostrar' => true, 'aviso' => null] + $this->itemOptions($role, $escolhido, $state);
        if ($view['itens']['inteiro'] === null && $view['itens']['provas'] === [] && $view['itens']['filas'] === []) {
            $view['itens']['aviso'] = 'Nada neste evento.';
        }
        return $view;
    }

    /**
     * Was the form sent with a choice whose next level was never shown?
     * Without JavaScript, someone may change the event and press "Dar
     * papel" at once: the provas ticked are still the OLD event's. Giving
     * them would not be what the screen says, so the page asks for
     * "continuar" instead. The same when the role changed.
     *
     * Forms that do not send papel_visto / linhas[i][visto] (older ones,
     * scripts) are not checked: RoleGranting still judges each place.
     *
     * @param array<int, array{visto: string}> $views by row number, from rowView()
     */
    public static function isStale(PickerState $state, array $views): bool
    {
        if ($state->roleSeen !== null && $state->roleSeen !== $state->roleCode) {
            return true;
        }
        foreach ($state->rows as $number => $row) {
            if ($row['visto'] !== null && $row['visto'] !== ($views[$number]['visto'] ?? '')) {
                return true;
            }
        }
        return false;
    }

    /**
     * The places the form asks for: what each row's selects chose at the
     * role's depth, plus every ticked place (nodes[]). Duplicates once.
     *
     * @param array<int, array> $views by row number, from rowView()
     * @return ScopeNode[] in the order of the form
     */
    public function places(?Role $role, array $views, PickerState $state): array
    {
        $places = [];
        $add = function (?ScopeNode $node) use (&$places): void {
            if ($node !== null) {
                $places[$node->key()] ??= $node;
            }
        };
        $depth = self::depth($role);

        if ($depth === self::DEPTH_PLATFORM) {
            $add(ScopeNode::platform());
        } elseif ($depth !== self::DEPTH_NONE) {
            foreach ($views as $view) {
                $programa = $view['programa']['escolhido'];
                $evento = $view['evento']['escolhido'];
                if ($programa === self::PLATFORM) {
                    $add(ScopeNode::platform());
                } elseif ($programa === self::ALL_TOP_PROGRAMS) {
                    foreach ($this->topProgramsOnOffer() as $top) {
                        $add(ScopeNode::programa($top));
                    }
                } elseif ($programa !== null && $depth === self::DEPTH_PROGRAMA) {
                    $add(ScopeNode::programa($programa));
                } elseif ($programa !== null && $evento === self::WHOLE_PROGRAM) {
                    $add(ScopeNode::programa($programa));
                } elseif ($evento !== null && $depth === self::DEPTH_EVENTO) {
                    $add(ScopeNode::evento($evento));
                }
            }
        }

        // The ticked provas, queues and "o evento inteiro". Also what an
        // older form or a script sends as nodes[] alone: RoleGranting
        // judges it like the rest.
        foreach ($state->nodes as $key) {
            $parts = explode(':', $key, 2);
            $add(count($parts) === 2 ? ScopeNode::fromStored($parts[0], $parts[1]) : null);
        }
        return array_values($places);
    }

    /**
     * "Juiz em 3 lugares: 26SU · Enduro, Tração, Suspensão", or "Gestor
     * de evento em 26SU": the line above the button. Empty when there is
     * nothing to give yet.
     *
     * A prova or queue whose event is also chosen is not counted: the event
     * reaches it (RoleGranting leaves it out too).
     *
     * @param ScopeNode[] $places
     */
    public function summary(?Role $role, array $places): string
    {
        if ($role === null || $places === []) {
            return '';
        }
        $wholeEvents = [];
        foreach ($places as $node) {
            if ($node->type === ScopeType::EVENTO) {
                $wholeEvents[$node->id] = true;
            }
        }
        $isItem = fn(ScopeNode $node) => ($node->type === ScopeType::PROVA || $node->type === ScopeType::FILA) && self::parts($node) !== null;

        $count = 0;
        $parts = [];
        $itemsByEvent = [];
        foreach ($places as $node) {
            if ($isItem($node) && isset($wholeEvents[self::parts($node)[0]])) {
                continue;
            }
            $count++;
            if (($node->type === ScopeType::PROVA || $node->type === ScopeType::FILA) && !$isItem($node)) {
                $parts[] = ['texto', GrantableNodes::describe($node)];
                continue;
            }
            switch ($node->type) {
                case ScopeType::PROVA:
                case ScopeType::FILA:
                    $evento = self::parts($node)[0];
                    if (!isset($itemsByEvent[$evento])) {
                        $itemsByEvent[$evento] = [];
                        $parts[] = ['evento', $evento];
                    }
                    $itemsByEvent[$evento][] = $this->shortName($node);
                    break;
                case ScopeType::EVENTO:
                    $parts[] = ['texto', $node->id . (self::depth($role) === self::DEPTH_ITEMS ? ' (o evento inteiro)' : '')];
                    break;
                case ScopeType::PROGRAMA:
                    $parts[] = ['texto', 'programa ' . ($this->catalog->programas[$node->id]['nome'] ?? $node->id)];
                    break;
                case ScopeType::PLATFORM:
                    $parts[] = ['texto', 'plataforma (tudo)'];
                    break;
                case ScopeType::ATIVIDADE:
                    $parts[] = ['texto', GrantableNodes::describe($node)];
                    break;
            }
        }

        $texts = array_map(
            fn(array $part) => $part[0] === 'evento' ? $part[1] . ' · ' . implode(', ', $itemsByEvent[$part[1]]) : $part[1],
            $parts
        );
        return $count === 1
            ? $role->name . ' em ' . $texts[0]
            : $role->name . ' em ' . $count . ' lugares: ' . implode('; ', $texts);
    }

    /**
     * A place's name in the page's messages (a refused place, one left
     * out): "Evento 26SU — 23ª Competição...", "26SU · prova END — Enduro",
     * "26SU · fila 1 — ICTS", as GrantableNodes::forUser named them.
     */
    public function label(ScopeNode $node): string
    {
        [$evento, $local] = self::parts($node) ?? [null, null];
        if (($node->type === ScopeType::PROVA || $node->type === ScopeType::FILA) && $evento === null) {
            return GrantableNodes::describe($node);
        }
        return match ($node->type) {
            ScopeType::PLATFORM => 'Plataforma (tudo)',
            ScopeType::PROGRAMA => isset($this->catalog->programas[$node->id])
                ? 'Programa ' . $node->id . ' — ' . $this->catalog->programas[$node->id]['nome'] : GrantableNodes::describe($node),
            ScopeType::EVENTO => isset($this->catalog->eventos[$node->id])
                ? 'Evento ' . $node->id . ' — ' . $this->catalog->eventos[$node->id]['nome'] : GrantableNodes::describe($node),
            ScopeType::PROVA => ($nome = $this->provaName((string) $evento, (string) $local)) !== null
                ? $evento . ' · prova ' . strtoupper((string) $local) . ' — ' . $nome : GrantableNodes::describe($node),
            ScopeType::FILA => ($nome = $this->filaName((string) $evento, (string) $local)) !== null
                ? $evento . ' · fila ' . $local . ' — ' . $nome : GrantableNodes::describe($node),
            ScopeType::ATIVIDADE => GrantableNodes::describe($node),
        };
    }

    // ------------------------------------------------------------------
    // The levels
    // ------------------------------------------------------------------

    /** @return array<int, array{valor: string, rotulo: string}> */
    private function programOptions(Role $role): array
    {
        $depth = self::depth($role);
        $options = [];
        if ($role->isAllowedAt(ScopeType::PLATFORM) && $this->may(ScopeNode::platform())) {
            $options[] = ['valor' => self::PLATFORM, 'rotulo' => 'Plataforma (tudo)'];
        }

        $offered = [];
        foreach ($this->catalog->programasInTreeOrder() as $id) {
            $grantsHere = $this->may(ScopeNode::programa($id));
            $listed = $depth === self::DEPTH_PROGRAMA
                ? $grantsHere
                : ($grantsHere && $role->isAllowedAt(ScopeType::PROGRAMA)) || $this->hasOwnEventOnOffer($role, $id);
            if ($listed) {
                $offered[$id] = true;
            }
        }

        if ($depth === self::DEPTH_PROGRAMA && count($this->topProgramsOnOffer()) > 1) {
            $options[] = ['valor' => self::ALL_TOP_PROGRAMS, 'rotulo' => 'Todos os programas de topo (' . implode(', ', $this->topProgramsOnOffer()) . ')'];
        }

        foreach (array_keys($offered) as $id) {
            $programa = $this->catalog->programas[$id];
            // Indented under the programs above it that are listed too.
            $depthInList = count(array_filter($this->catalog->programasAbove($id), fn(string $above) => isset($offered[$above])));
            $options[] = [
                'valor' => $id,
                'rotulo' => str_repeat("\u{00A0}\u{00A0}\u{00A0}\u{00A0}", $depthInList) . $programa['nome'] . ($programa['ativo'] ? '' : ' (inativo)'),
            ];
        }
        return $options;
    }

    /**
     * The events of $programa and of the programs under it that have
     * something on offer for this role, newest first; only the recent ones
     * (EventWindow) unless $older. Also says whether older ones exist.
     *
     * @return array{0: array<int, array{valor: string, rotulo: string}>, 1: bool}
     */
    private function eventOptions(Role $role, string $programa, bool $older): array
    {
        if (!isset($this->catalog->programas[$programa])) {
            return [[], false];
        }
        $inside = array_flip($this->catalog->programaAndBelow($programa));
        $candidates = array_values(array_filter(
            $this->catalog->eventos,
            fn(array $evento) => isset($inside[$evento['programa']]) && $this->eventHasSomethingOnOffer($role, $evento['id'])
        ));

        $options = [];
        if ($role->isAllowedAt(ScopeType::PROGRAMA) && $this->may(ScopeNode::programa($programa))) {
            $options[] = ['valor' => self::WHOLE_PROGRAM, 'rotulo' => 'o programa inteiro (todos os eventos, inclusive os criados depois)'];
        }
        $hidden = false;
        foreach (EventWindow::newestFirst($candidates) as $evento) {
            if (!$older && !$this->window->isShownByDefault($evento)) {
                $hidden = true;
                continue;
            }
            $options[] = ['valor' => $evento['id'], 'rotulo' => $this->eventLabel($evento)];
        }
        return [$options, $hidden];
    }

    /** "26SU · Baja Sul · 20–22/11/2026" */
    private function eventLabel(array $evento): string
    {
        $parts = [$evento['id'], $this->catalog->programas[$evento['programa']]['nome'] ?? $evento['programa']];
        $dates = EventWindow::datesLabel($evento);
        if ($dates !== '') {
            $parts[] = $dates;
        }
        return implode(' · ', $parts);
    }

    /** @param array<int, array{valor: string}> $options */
    private function defaultEvent(array $options): ?string
    {
        if (count($options) === 1) {
            return $options[0]['valor'];
        }
        $eventos = [];
        foreach ($options as $option) {
            if (isset($this->catalog->eventos[$option['valor']])) {
                $eventos[] = $this->catalog->eventos[$option['valor']];
            }
        }
        return $this->window->defaultChoice($eventos);
    }

    /**
     * @return array{inteiro: ?array{valor: string, rotulo: string, marcado: bool}, provas: array<int, array{valor: string, rotulo: string, marcado: bool}>, filas: array<int, array{valor: string, rotulo: string, marcado: bool}>}
     */
    private function itemOptions(Role $role, string $evento, PickerState $state): array
    {
        $item = fn(ScopeNode $node, string $rotulo) => ['valor' => $node->key(), 'rotulo' => $rotulo, 'marcado' => $state->isTicked($node->key())];

        $inteiro = null;
        if ($role->isAllowedAt(ScopeType::EVENTO) && $this->may(ScopeNode::evento($evento))) {
            $what = match (true) {
                $role->isAllowedAt(ScopeType::PROVA) && $role->isAllowedAt(ScopeType::FILA) => 'todas as provas e filas, inclusive as criadas depois',
                $role->isAllowedAt(ScopeType::FILA) => 'todas as filas, inclusive as criadas depois',
                default => 'todas as provas, inclusive as criadas depois',
            };
            $inteiro = $item(ScopeNode::evento($evento), "o evento inteiro ($what)");
        }

        $provas = [];
        if ($role->isAllowedAt(ScopeType::PROVA)) {
            foreach ($this->catalog->provas[$evento] ?? [] as $prova) {
                $node = ScopeNode::prova($evento, $prova['id']);
                if ($role->fitsProvaOfType($prova['tipo']) && $this->may($node)) {
                    $provas[] = $item($node, $prova['nome'] . ' (' . strtoupper($prova['id']) . ')');
                }
            }
        }
        $filas = [];
        if ($role->isAllowedAt(ScopeType::FILA)) {
            foreach ($this->catalog->filas[$evento] ?? [] as $fila) {
                $node = ScopeNode::fila($evento, $fila['id']);
                if ($this->may($node)) {
                    $filas[] = $item($node, $fila['nome'] . ' (fila ' . $fila['id'] . ')');
                }
            }
        }
        return ['inteiro' => $inteiro, 'provas' => $provas, 'filas' => $filas];
    }

    // ------------------------------------------------------------------

    /** Top-level programs the person may give roles on, in tree order. @return string[] */
    private function topProgramsOnOffer(): array
    {
        return array_values(array_filter(
            $this->catalog->programasInTreeOrder(),
            fn(string $id) => $this->catalog->programas[$id]['parent'] === null && $this->may(ScopeNode::programa($id))
        ));
    }

    /** Does one of this program's OWN events (not a sub-program's) have something on offer? */
    private function hasOwnEventOnOffer(Role $role, string $programa): bool
    {
        foreach ($this->catalog->eventos as $evento) {
            if ($evento['programa'] === $programa && $this->eventHasSomethingOnOffer($role, $evento['id'])) {
                return true;
            }
        }
        return false;
    }

    /** May the role be given on this event, or on one of its provas or queues, by this person? */
    private function eventHasSomethingOnOffer(Role $role, string $evento): bool
    {
        // role.grant on the event reaches everything in it.
        $onEvent = $this->may(ScopeNode::evento($evento));
        if ($role->isAllowedAt(ScopeType::EVENTO) && $onEvent) {
            return true;
        }
        if ($role->isAllowedAt(ScopeType::PROVA)) {
            foreach ($this->catalog->provas[$evento] ?? [] as $prova) {
                if ($role->fitsProvaOfType($prova['tipo']) && ($onEvent || $this->may(ScopeNode::prova($evento, $prova['id'])))) {
                    return true;
                }
            }
        }
        if ($role->isAllowedAt(ScopeType::FILA)) {
            foreach ($this->catalog->filas[$evento] ?? [] as $fila) {
                if ($onEvent || $this->may(ScopeNode::fila($evento, $fila['id']))) {
                    return true;
                }
            }
        }
        return false;
    }

    private function may(ScopeNode $node): bool
    {
        return $this->asked[$node->key()] ??= (bool) ($this->mayGrantOn)($node);
    }

    /** The chosen value when it is among the options; the only option when there is one; null otherwise. */
    private static function choose(array $options, string $wanted): ?string
    {
        foreach ($options as $option) {
            if ($option['valor'] === $wanted) {
                return $wanted;
            }
        }
        return count($options) === 1 ? $options[0]['valor'] : null;
    }

    /** "Enduro" for a prova, "ICTS" for a queue: the summary line's short names. */
    private function shortName(ScopeNode $node): string
    {
        [$evento, $local] = self::parts($node) ?? ['', ''];
        $nome = $node->type === ScopeType::PROVA ? $this->provaName((string) $evento, (string) $local) : $this->filaName((string) $evento, (string) $local);
        return $nome ?? ($node->type === ScopeType::PROVA ? strtoupper((string) $local) : 'fila ' . $local);
    }

    /**
     * [event, prova or queue] of a prova or queue node; null for any other
     * node, or for an id that is not "<event>/<id>" (a crafted request).
     *
     * @return array{0: string, 1: string}|null
     */
    private static function parts(ScopeNode $node): ?array
    {
        if ($node->type !== ScopeType::PROVA && $node->type !== ScopeType::FILA) {
            return null;
        }
        try {
            return $node->eventAndLocalId();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function provaName(string $evento, string $prova): ?string
    {
        foreach ($this->catalog->provas[$evento] ?? [] as $p) {
            if ($p['id'] === $prova) {
                return $p['nome'];
            }
        }
        return null;
    }

    private function filaName(string $evento, string $fila): ?string
    {
        foreach ($this->catalog->filas[$evento] ?? [] as $f) {
            if ((string) $f['id'] === $fila) {
                return $f['nome'];
            }
        }
        return null;
    }
}
