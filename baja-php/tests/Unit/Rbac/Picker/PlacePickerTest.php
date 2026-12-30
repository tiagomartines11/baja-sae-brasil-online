<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac\Picker;

use Baja\Rbac\Picker\PickerState;
use Baja\Rbac\Picker\PlacePicker;
use Baja\Rbac\Role\Role;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use PHPUnit\Framework\TestCase;

/**
 * The role page's step-by-step place picker (BAJAAPP-116), without a
 * database: PickerWorld describes the made-up programs and events.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * On the role page, the person giving a role first picks the role. The
 * role says how deep the "Onde" goes: a judge is given on provas, so the
 * person picks a program, then an event, then ticks provas; an event
 * manager stops at the event; a certificate manager at the program.
 *
 * Every list offers only places where the person may give roles
 * (role.grant there or above). The picker only OFFERS: what is finally
 * sent is checked again by RoleGranting, which these tests do not need.
 *
 * WHAT USED TO BE WRONG
 *
 * The form listed every place the person could give roles on as one long
 * list of checkboxes: about 900 for a platform admin, in one group per
 * event. Picking the role barely shortened it.
 */
final class PlacePickerTest extends TestCase
{
    use PickerWorld;

    /** The form's state: a role and rows, as the page reads them from the request. */
    private static function state(string $role, array $rows = [[]], array $nodes = [], ?string $roleSeen = null): PickerState
    {
        $input = ['role' => $role, 'nodes' => $nodes, 'linhas' => []];
        foreach ($rows as $number => $row) {
            $input['linhas'][$number] = $row + ['programa' => '', 'evento' => ''];
        }
        if ($roleSeen !== null) {
            $input['papel_visto'] = $roleSeen;
        }
        return PickerState::fromRequest($input);
    }

    /** rowView() for row 0 of $state. */
    private static function firstRow(PlacePicker $picker, ?Role $role, PickerState $state): array
    {
        return $picker->rowView($role, $state->rows[0], $state);
    }

    /** @return string[] the keys of the places the form asks for */
    private static function placeKeys(PlacePicker $picker, ?Role $role, PickerState $state): array
    {
        $views = [];
        foreach ($state->rows as $number => $row) {
            $views[$number] = $picker->rowView($role, $row, $state);
        }
        return array_map(fn(ScopeNode $node) => $node->key(), $picker->places($role, $views, $state));
    }

    // --- How deep the form goes -------------------------------------------------------------

    /** The role decides it: provas for a judge, the event for an event manager, and so on. */
    public function testTheRoleDecidesHowDeepTheFormGoes(): void
    {
        $this->assertSame(PlacePicker::DEPTH_NONE, PlacePicker::depth(null), 'no role chosen yet');
        $this->assertSame(PlacePicker::DEPTH_NONE, PlacePicker::depth(self::role('activity_leader', 'Líder', [ScopeType::ATIVIDADE])), 'given on a volunteer activity, which this form does not have');
        $this->assertSame(PlacePicker::DEPTH_ITEMS, PlacePicker::depth(self::judge()));
        $this->assertSame(PlacePicker::DEPTH_EVENTO, PlacePicker::depth(self::eventManager()));
        $this->assertSame(PlacePicker::DEPTH_PROGRAMA, PlacePicker::depth(self::certificateManager()));
        $this->assertSame(PlacePicker::DEPTH_PLATFORM, PlacePicker::depth(self::role('platform_admin', 'Admin', [ScopeType::PLATFORM])));
    }

    /** Before a role is chosen, no level is shown at all (the page says "escolha o papel primeiro"). */
    public function testNothingIsShownBeforeTheRole(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), null, self::state(''));

        $this->assertFalse($view['programa']['mostrar']);
        $this->assertFalse($view['evento']['mostrar']);
        $this->assertFalse($view['itens']['mostrar']);
    }

    /**
     * Once the role is chosen, every level it reaches is shown, empty until
     * the level above is chosen: the screen keeps their room, so nothing
     * jumps when a choice is made (the owner's rule: nothing moves without
     * the person doing something).
     */
    public function testEveryLevelTheRoleReachesIsShownBeforeItIsFilled(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge'));

        $this->assertTrue($view['programa']['mostrar']);
        $this->assertTrue($view['evento']['mostrar']);
        $this->assertSame([], $view['evento']['opcoes']);
        $this->assertSame('Escolha o programa.', $view['evento']['aviso']);
        $this->assertTrue($view['itens']['mostrar']);
        $this->assertSame('Escolha o evento.', $view['itens']['aviso']);

        $eventOnly = self::firstRow(self::pickerFor(['platform:']), self::eventManager(), self::state('event_manager'));
        $this->assertTrue($eventOnly['evento']['mostrar']);
        $this->assertFalse($eventOnly['itens']['mostrar'], 'an event manager has no provas level');
    }

    // --- Only what the person may give ---------------------------------------------------------

    /**
     * SITUATION: a program manager of Baja Sul gives a judge role.
     * EXPECTED: the only program is Baja Sul (not Baja SAE BRASIL above
     * it, nor Baja Sudeste beside it), chosen for them since it is the
     * only one; the events are Baja Sul's.
     */
    public function testAManagerOfOneRegionIsOfferedOnlyThatRegionAndItsEvents(): void
    {
        $picker = self::pickerFor(['programa:BAJA_SU']);
        $state = self::state('judge', [['anteriores' => '1']]);

        $view = self::firstRow($picker, self::judge(), $state);

        $this->assertSame(['BAJA_SU'], self::values($view['programa']));
        $this->assertSame('BAJA_SU', $view['programa']['escolhido'], 'a single option is chosen for you');
        $this->assertSame(['26SU', '25SU'], self::values($view['evento']), "Baja Sul's events, newest first (older ones shown here)");
    }

    /**
     * SITUATION: a platform admin gives a judge role.
     * EXPECTED: the programs as a tree: Baja SAE BRASIL, then its regions
     * indented under it, then AeroDesign; Fórmula Drone (inactive) last
     * and marked. Fórum AeroDesign has no events, so a judge has nothing
     * to be given there: it is not listed.
     */
    public function testAPlatformAdminGetsTheProgramTreeWithInactiveLast(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge'));

        $this->assertSame(['BAJA', 'BAJA_SU', 'BAJA_SE', 'AERO', 'DRONE'], self::values($view['programa']));
        $labels = array_column($view['programa']['opcoes'], 'rotulo');
        $this->assertSame('Baja SAE BRASIL', $labels[0]);
        $this->assertStringStartsWith("\u{00A0}", $labels[1], 'Baja Sul is indented under Baja SAE BRASIL');
        $this->assertSame('Baja Sul', trim($labels[1], "\u{00A0}"));
        $this->assertSame('Fórmula Drone (inativo)', $labels[4]);
        $this->assertNull($view['programa']['escolhido'], 'several programs: the person chooses');
    }

    /**
     * Choosing Baja SAE BRASIL lists its own events AND its regions'
     * (each labelled with its region), newest first, and by default only
     * the recent ones (EventWindow).
     */
    public function testAProgramListsItsEventsAndItsRegionsEvents(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge', [['programa' => 'BAJA']]));

        $this->assertSame(['27BR', '26SE', '26SU'], self::values($view['evento']), '26BR and 25SU are older: hidden');
        $this->assertTrue($view['evento']['anteriores'], 'so "mostrar eventos anteriores" is offered');
        $this->assertSame('26SU · Baja Sul · 20–22/11/2026', $view['evento']['opcoes'][2]['rotulo']);
        $this->assertSame('27BR · Baja SAE BRASIL · a definir', $view['evento']['opcoes'][0]['rotulo'], 'no dates: the free text');
    }

    /** "mostrar eventos anteriores" lists the rest too. */
    public function testOlderEventsAreListedOnRequest(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge', [['programa' => 'BAJA', 'anteriores' => '1']]));

        $this->assertSame(['27BR', '26SE', '26SU', '26BR', '25SU'], self::values($view['evento']));
    }

    /**
     * With no event chosen, the next one to start is chosen for you:
     * 26SE (10 December), not 27BR (no dates) nor 26SU (over).
     */
    public function testTheNearestUpcomingEventIsChosenByDefault(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge', [['programa' => 'BAJA']]));

        $this->assertSame('26SE', $view['evento']['escolhido']);
        $this->assertSame(['prova:26SE/END'], array_column($view['itens']['provas'], 'valor'), 'and its provas are listed at once');
    }

    /**
     * An older event chosen earlier (the form came back after a refusal)
     * stays chosen, and the older events are listed so that it can.
     */
    public function testAnOlderEventChosenEarlierStaysChosen(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge', [['programa' => 'BAJA', 'evento' => '26BR']]));

        $this->assertSame('26BR', $view['evento']['escolhido']);
        $this->assertTrue($view['evento']['mostrandoAnteriores']);
    }

    /**
     * SITUATION: a head judge holds role.grant on ONE prova, 26SU/TRA.
     * EXPECTED: Baja Sul, 26SU and Tração only. Not 26SU's other provas,
     * and not "o evento inteiro".
     */
    public function testAHeadJudgeIsOfferedOnlyTheirProva(): void
    {
        $picker = self::pickerFor(['prova:26SU/TRA']);

        $view = self::firstRow($picker, self::eventOrProva(), self::state('zz_evento_ou_prova', [['programa' => 'BAJA_SU', 'evento' => '26SU']]));

        $this->assertSame(['BAJA_SU'], self::values($view['programa']));
        $this->assertSame(['26SU'], self::values($view['evento']));
        $this->assertSame(['prova:26SU/TRA'], array_column($view['itens']['provas'], 'valor'));
        $this->assertNull($view['itens']['inteiro'], 'they may not give roles on the whole event');
    }

    /** Nowhere to give it: the row says so. */
    public function testSomeoneWithNothingToOfferIsTold(): void
    {
        $view = self::firstRow(self::pickerFor([]), self::judge(), self::state('judge'));

        $this->assertSame([], $view['programa']['opcoes']);
        $this->assertSame('Você não pode dar esse papel em nenhum lugar.', $view['aviso']);
    }

    // --- Provas and queues -------------------------------------------------------------------

    /** Provas by name; a judge (provas only) gets no queues and no "o evento inteiro". */
    public function testProvasAreListedByName(): void
    {
        $view = self::firstRow(self::pickerFor(['platform:']), self::judge(), self::state('judge', [['programa' => 'BAJA_SU', 'evento' => '26SU']]));

        $this->assertSame(['Aceleração e Velocidade Final (AVF)', 'Enduro (END)', 'Suspensão (SUS)', 'Tração (TRA)'], array_column($view['itens']['provas'], 'rotulo'));
        $this->assertSame([], $view['itens']['filas']);
        $this->assertNull($view['itens']['inteiro']);
    }

    /** A queue manager gets the event's queues. */
    public function testQueuesAreListedForAQueueRole(): void
    {
        $role = self::role('queue_manager', 'Gestor de fila', [ScopeType::FILA]);

        $view = self::firstRow(self::pickerFor(['platform:']), $role, self::state('queue_manager', [['programa' => 'BAJA_SU', 'evento' => '26SU']]));

        $this->assertSame(['fila:26SU/1'], array_column($view['itens']['filas'], 'valor'));
        $this->assertSame('ICTS (fila 1)', $view['itens']['filas'][0]['rotulo']);
    }

    /**
     * A role also allowed on the whole event gets "o evento inteiro" first.
     * Ticking it gives the role on the EVENT (one place), not on each prova.
     */
    public function testTheWholeEventIsOneChoiceAndOnePlace(): void
    {
        $picker = self::pickerFor(['platform:']);
        $state = self::state('zz_evento_ou_prova', [['programa' => 'BAJA_SU', 'evento' => '26SU']], ['evento:26SU']);

        $view = self::firstRow($picker, self::eventOrProva(), $state);

        $this->assertSame('evento:26SU', $view['itens']['inteiro']['valor']);
        $this->assertSame('o evento inteiro (todas as provas, inclusive as criadas depois)', $view['itens']['inteiro']['rotulo']);
        $this->assertTrue($view['itens']['inteiro']['marcado']);
        $this->assertSame(['evento:26SU'], self::placeKeys($picker, self::eventOrProva(), $state));
    }

    // --- What is sent ------------------------------------------------------------------------

    /** For an event manager, the event chosen IS the place. */
    public function testForAnEventRoleTheEventChosenIsThePlace(): void
    {
        $picker = self::pickerFor(['platform:']);
        $state = self::state('event_manager', [['programa' => 'BAJA', 'evento' => '27BR']]);

        $this->assertSame(['evento:27BR'], self::placeKeys($picker, self::eventManager(), $state));
    }

    /** The default event counts too: what the screen shows chosen is what is sent. */
    public function testTheDefaultEventIsSent(): void
    {
        $picker = self::pickerFor(['platform:']);

        $this->assertSame(['evento:26SE'], self::placeKeys($picker, self::eventManager(), self::state('event_manager', [['programa' => 'BAJA']])));
    }

    /** Two rows ("+ outro lugar"): the places of both, in order. */
    public function testEveryRowAddsItsPlaces(): void
    {
        $picker = self::pickerFor(['platform:']);
        $state = self::state('event_manager', [['programa' => 'BAJA', 'evento' => '27BR'], ['programa' => 'AERO', 'evento' => '26AR']]);

        $this->assertSame(['evento:27BR', 'evento:26AR'], self::placeKeys($picker, self::eventManager(), $state));
    }

    /** For a judge the places are the ticked provas, from any row; the same prova twice counts once. */
    public function testForAJudgeTheTickedProvasAreThePlaces(): void
    {
        $picker = self::pickerFor(['platform:']);
        $state = self::state('judge', [['programa' => 'BAJA_SU', 'evento' => '26SU'], ['programa' => 'BAJA', 'evento' => '27BR']],
            ['prova:26SU/END', 'prova:26SU/TRA', 'prova:27BR/END', 'prova:26SU/END']);

        $this->assertSame(['prova:26SU/END', 'prova:26SU/TRA', 'prova:27BR/END'], self::placeKeys($picker, self::judge(), $state));
    }

    /**
     * A certificate manager may be given on every top-level program at
     * once (what the certificate pages need): "todos os programas de topo"
     * gives one place per top program the person covers.
     */
    public function testAllTopProgramsIsOneChoice(): void
    {
        $picker = self::pickerFor(['platform:']);
        $view = self::firstRow($picker, self::certificateManager(), self::state('certificate_manager'));

        $this->assertSame(PlacePicker::ALL_TOP_PROGRAMS, self::values($view['programa'])[0]);
        $this->assertSame(
            ['programa:BAJA', 'programa:AERO', 'programa:DRONE'],
            self::placeKeys($picker, self::certificateManager(), self::state('certificate_manager', [['programa' => PlacePicker::ALL_TOP_PROGRAMS]]))
        );
    }

    /** A manager of one region gets no "todos os programas de topo": they cover none of the top ones. */
    public function testAllTopProgramsIsNotOfferedWithoutSeveralTopPrograms(): void
    {
        $view = self::firstRow(self::pickerFor(['programa:BAJA_SU']), self::certificateManager(), self::state('certificate_manager'));

        $this->assertSame(['BAJA_SU'], self::values($view['programa']));
    }

    /** A platform role: the platform, with nothing to choose. */
    public function testAPlatformRoleIsGivenOnThePlatform(): void
    {
        $role = self::role('platform_admin', 'Admin', [ScopeType::PLATFORM]);

        $this->assertSame(['platform:'], self::placeKeys(self::pickerFor(['platform:']), $role, self::state('platform_admin')));
    }

    /**
     * A place sent in nodes[] that no row shows (an older form, a script)
     * is still sent, to be judged by RoleGranting: never dropped quietly.
     */
    public function testATickedPlaceNoRowShowsIsStillSent(): void
    {
        $state = self::state('judge', [[]], ['prova:26AR/PRJ']);

        $this->assertSame(['prova:26AR/PRJ'], self::placeKeys(self::pickerFor(['platform:']), self::judge(), $state));
    }

    // --- A form sent before "continuar" ---------------------------------------------------------

    /**
     * Without JavaScript, someone changes the event from 26SU to 27BR and
     * presses "Dar papel" without "continuar": the provas ticked are still
     * 26SU's. The form said it showed 26SU (visto), the event now says
     * 27BR: stale, so the page asks to check and send again.
     */
    public function testAFormWhoseEventChangedBeforeContinuarIsStale(): void
    {
        $picker = self::pickerFor(['platform:']);
        $state = self::state('judge', [['programa' => 'BAJA', 'evento' => '27BR', 'visto' => 'BAJA/26SU']], ['prova:26SU/END'], 'judge');
        $views = [0 => $picker->rowView(self::judge(), $state->rows[0], $state)];

        $this->assertTrue(PlacePicker::isStale($state, $views));
    }

    /** The same when the role changed. */
    public function testAFormWhoseRoleChangedBeforeContinuarIsStale(): void
    {
        $state = self::state('judge', [[]], [], 'event_manager');

        $this->assertTrue(PlacePicker::isStale($state, []));
    }

    /** As shown: not stale. A form that sends no "visto" at all is not checked. */
    public function testAFormAsShownIsNotStale(): void
    {
        $picker = self::pickerFor(['platform:']);
        $shown = self::state('judge', [['programa' => 'BAJA_SU', 'evento' => '26SU', 'visto' => 'BAJA_SU/26SU']], ['prova:26SU/END'], 'judge');
        $old = self::state('judge', [[]], ['prova:26SU/END']);

        $this->assertFalse(PlacePicker::isStale($shown, [0 => $picker->rowView(self::judge(), $shown->rows[0], $shown)]));
        $this->assertFalse(PlacePicker::isStale($old, [0 => $picker->rowView(self::judge(), $old->rows[0], $old)]));
    }

    // --- The words -------------------------------------------------------------------------------

    /** The summary line above the button. */
    public function testTheSummaryLine(): void
    {
        $picker = self::pickerFor(['platform:']);
        $provas = [ScopeNode::prova('26SU', 'END'), ScopeNode::prova('26SU', 'TRA'), ScopeNode::prova('26SU', 'SUS')];

        $this->assertSame('Juiz em 3 lugares: 26SU · Enduro, Tração, Suspensão', $picker->summary(self::judge(), $provas));
        $this->assertSame('Gestor de evento em 26SU', $picker->summary(self::eventManager(), [ScopeNode::evento('26SU')]));
        $this->assertSame('Juiz em 26SU · Enduro', $picker->summary(self::judge(), [ScopeNode::prova('26SU', 'END')]));
        $this->assertSame(
            'Juiz em 2 lugares: 26SU · Enduro; 27BR · Enduro',
            $picker->summary(self::judge(), [ScopeNode::prova('26SU', 'END'), ScopeNode::prova('27BR', 'END')])
        );
        $this->assertSame('', $picker->summary(self::judge(), []), 'nothing chosen: no line');
    }

    /** A prova whose event is also chosen is not counted: the event reaches it. */
    public function testTheSummaryCountsAWholeEventOnce(): void
    {
        $picker = self::pickerFor(['platform:']);

        $this->assertSame(
            'Ajudante em 26SU (o evento inteiro)',
            $picker->summary(self::eventOrProva(), [ScopeNode::evento('26SU'), ScopeNode::prova('26SU', 'END')])
        );
    }

    /** The names in the page's messages, as they were before (the HTTP tests read them). */
    public function testPlaceLabelsForMessages(): void
    {
        $picker = self::pickerFor(['platform:']);

        $this->assertSame('26SU · prova END — Enduro', $picker->label(ScopeNode::prova('26SU', 'END')));
        $this->assertSame('26SU · fila 1 — ICTS', $picker->label(ScopeNode::fila('26SU', 1)));
        $this->assertSame('Evento 26SU — Evento 26SU', $picker->label(ScopeNode::evento('26SU')));
        $this->assertSame('Programa BAJA_SU — Baja Sul', $picker->label(ScopeNode::programa('BAJA_SU')));
        $this->assertSame('prova 99ZZ/XYZ', $picker->label(ScopeNode::prova('99ZZ', 'XYZ')), 'a place that does not exist: its plain name');
        $this->assertSame('prova garbage', $picker->label(new ScopeNode(ScopeType::PROVA, 'garbage')), 'a malformed id does not break the page');
    }
}
