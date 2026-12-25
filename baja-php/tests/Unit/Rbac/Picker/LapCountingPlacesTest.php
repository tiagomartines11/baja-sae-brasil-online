<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac\Picker;

use Baja\Rbac\Picker\PickerState;
use Baja\Rbac\Picker\PlacePicker;
use Baja\Rbac\Role\Role;
use PHPUnit\Framework\TestCase;

/**
 * The lap-counting roles in the place picker (BAJAAPP-116, found on
 * staging): a lap counter is offered only on provas WITH lap counting.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * Most provas are judged: a judge types scores (AVF, Tração, Suspensão).
 * Only some have lap counting, the Enduro usually: people stand by the
 * track and count each car's laps. A prova's "type" says which: "laps"
 * for lap counting, "normal" for a judged one.
 *
 * The lap counter and the pit logger are roles that only do lap counting.
 * Given on AVF, they would open nothing: AVF has no laps to count. So the
 * picker leaves such provas out for these roles. Every other role (a
 * judge, say) still sees every prova.
 *
 * PickerWorld describes the made-up events: in 26SU, Enduro (END) has lap
 * counting; AVF, Suspensão and Tração do not.
 *
 * WHAT USED TO BE WRONG
 *
 * A head judge holding only AVF picked "Contador de voltas" and was
 * offered AVF, as if a lap counter could work there.
 */
final class LapCountingPlacesTest extends TestCase
{
    use PickerWorld;

    /** The form after picking the role, the program and the event, as the page reads it. */
    private static function stateFor(string $role, string $programa, string $evento): PickerState
    {
        return PickerState::fromRequest(['role' => $role, 'nodes' => [], 'linhas' => [['programa' => $programa, 'evento' => $evento]]]);
    }

    /** The row the page would show for $role, after choosing 26SU in Baja Sul. */
    private static function row26SU(PlacePicker $picker, Role $role): array
    {
        $state = self::stateFor($role->code, 'BAJA_SU', '26SU');
        return $picker->rowView($role, $state->rows[0], $state);
    }

    /**
     * SITUATION: a platform admin (may give roles anywhere) gives
     * "Contador de voltas" on 26SU.
     * EXPECTED: only the Enduro is offered. AVF, Suspensão and Tração are
     * judged provas, with no laps to count.
     */
    public function testALapCounterIsOfferedOnlyTheProvasWithLapCounting(): void
    {
        $view = self::row26SU(self::pickerFor(['platform:']), self::lapCounter());

        $this->assertSame(['Enduro (END)'], array_column($view['itens']['provas'], 'rotulo'));
    }

    /**
     * SITUATION: the same, but giving "Juiz" (a judge).
     * EXPECTED: every prova, as before: only the lap-counting roles are
     * limited.
     */
    public function testAJudgeIsStillOfferedEveryProva(): void
    {
        $view = self::row26SU(self::pickerFor(['platform:']), self::judge());

        $this->assertCount(4, $view['itens']['provas'], 'AVF, Enduro, Suspensão and Tração');
    }

    /**
     * SITUATION: the staging case. A head judge may give roles on AVF of
     * 26SU only, and picks "Contador de voltas".
     * EXPECTED: there is nowhere to give it. The program list is empty and
     * the page says so, instead of offering AVF.
     */
    public function testAHeadJudgeOfAJudgedProvaHasNowhereToGiveALapCounter(): void
    {
        $picker = self::pickerFor(['prova:26SU/AVF']);
        $state = self::stateFor('lap_counter', '', '');
        $view = $picker->rowView(self::lapCounter(), $state->rows[0], $state);

        $this->assertSame([], $view['programa']['opcoes']);
        $this->assertSame('Você não pode dar esse papel em nenhum lugar.', $view['aviso']);
    }

    /**
     * SITUATION: the same head judge picks "Juiz" instead.
     * EXPECTED: AVF is offered, as before: a judge does fit AVF.
     */
    public function testTheSameHeadJudgeCanStillGiveAJudgeOnAvf(): void
    {
        $view = self::row26SU(self::pickerFor(['prova:26SU/AVF']), self::judge());

        $this->assertSame(['prova:26SU/AVF'], array_column($view['itens']['provas'], 'valor'));
    }

    /**
     * SITUATION: an event whose only lap-counted prova the person cannot
     * reach. They may give roles on 26SU's Tração and AVF, both judged.
     * EXPECTED: 26SU is not listed for a lap counter at all, because nothing
     * in it fits; it IS listed for a judge.
     */
    public function testAnEventWithNothingThatFitsIsNotListed(): void
    {
        $picker = self::pickerFor(['prova:26SU/TRA', 'prova:26SU/AVF']);
        $state = self::stateFor('lap_counter', 'BAJA_SU', '');

        $forCounter = $picker->rowView(self::lapCounter(), $state->rows[0], $state);
        $forJudge = $picker->rowView(self::judge(), $state->rows[0], $state);

        $this->assertSame([], $forCounter['programa']['opcoes'], 'nothing for a lap counter');
        $this->assertSame(['26SU'], array_column($forJudge['evento']['opcoes'], 'valor'), 'a judge still gets 26SU');
    }

    /**
     * SITUATION: an event manager of 26SU (role.grant on the whole event)
     * gives a lap counter there; a platform admin looks at AeroDesign,
     * whose only event (26AR) has just one judged prova (Projeto).
     * EXPECTED: the manager gets the Enduro. 26AR is not among the events
     * at all: nothing in it fits a lap counter.
     */
    public function testAnEventWithoutLapCountingIsNotAmongTheEvents(): void
    {
        $view = self::row26SU(self::pickerFor(['evento:26SU']), self::lapCounter());
        $this->assertSame(['prova:26SU/END'], array_column($view['itens']['provas'], 'valor'));

        $state = self::stateFor('lap_counter', 'AERO', '');
        $aero = self::pickerFor(['platform:'])->rowView(self::lapCounter(), $state->rows[0], $state);
        $this->assertNotContains('AERO', array_column($aero['programa']['opcoes'], 'valor'), 'AeroDesign has nothing for a lap counter');
    }
}
