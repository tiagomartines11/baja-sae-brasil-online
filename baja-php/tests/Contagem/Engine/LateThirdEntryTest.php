<?php
declare(strict_types=1);

namespace Baja\Tests\Contagem\Engine;

use Baja\Contagem\Engine\Data\Entry;
use Baja\Contagem\Engine\Data\Flag;
use Baja\Contagem\Engine\Settings;
use Baja\Tests\Contagem\Engine\Support\EngineTestCase;
use Baja\Tests\Contagem\Engine\Support\RaceScenario;

/**
 * The third counter who typed a pass a few seconds late (LateThirdEntries).
 *
 * Two counters type car 12 at 03:00 and the third at 03:06. The two make the
 * pass count. The third entry joins it as a witness ("atrasado"): the
 * counter saw the car and is not blamed for a miss, and nothing else in the
 * race changes because of it.
 *
 * Do not confuse it with LateEntryTest, which is about TWO entries far apart
 * with nobody else to say which is right. That one needs a reviewer.
 */
final class LateThirdEntryTest extends EngineTestCase
{
    /** Three counters; car 12 made its first crossing (pass zero) at 00:20. */
    private function race(): RaceScenario
    {
        $race = RaceScenario::withCounters(3);
        $race->start('00:00');
        $race->firstCrossing([12]);
        return $race;
    }

    /**
     * SITUATION: counters 1 and 2 type car 12 at 03:00, counter 3 at 03:06.
     *
     * EXPECTED: one lap, timed by the two. Counter 3's entry is in the pass,
     * marked late, and is not one of the entries that time it. No alert, no
     * miss, and its six seconds do not become a typing habit.
     */
    public function testALateThirdEntryCountsAsSeenAndChangesNothingElse(): void
    {
        $race = $this->race();
        $onTime = $race->pass(12, '03:00', [1, 2]);
        $late = $race->entry(3, 12, '03:06');

        $result = $race->run('04:00');

        $this->assertLapCounts([12 => 1], $result);
        $this->assertNoOpenFlags($result);
        $pass = $result->groupOfEntry($late);
        $this->assertSame($result->groupOfEntry($onTime[1]), $pass);
        $this->assertTrue($pass->isLate($late));
        $this->assertSame(array_values($onTime), $pass->entryIds(), 'It does not time the pass.');
        $this->assertSame(RaceScenario::ms('03:00'), $pass->tsMs);
        $this->assertSame(0, $result->sourceStats[3]->faltas);
        $this->assertSame(0, $result->sourceStats[3]->desvioMedianoMs);
        $this->assertSame(2, $this->sourceCount($result, 12, 3), 'Pass zero and this one.');
    }

    /**
     * SITUATION: the same, with the third entry at different delays, and
     * with the setting changed.
     *
     * EXPECTED: up to `entrada_tardia_ms` after the others (7.5 s) it joins;
     * one millisecond more and it is a lone entry with its alert, as before.
     * Zero switches the rule off. The lap counts the same in every case.
     */
    public function testHowLateItMayBeIsASettingAndZeroSwitchesItOff(): void
    {
        foreach ([['03:07.5', 7500, true], ['03:07.501', 7500, false], ['03:07.501', 9000, true], ['03:06', 0, false]] as [$at, $setting, $joins]) {
            $race = $this->race();
            $race->settings->entradaTardiaMs = $setting;
            $race->pass(12, '03:00', [1, 2]);
            $late = $race->entry(3, 12, $at);

            $result = $race->run('04:00');

            $context = "Third entry at $at, entrada_tardia_ms = $setting.";
            $this->assertLapCounts([12 => 1], $result, $context);
            $this->assertSame($joins, $result->groupOfEntry($late)->isLate($late), $context);
            $this->assertCount($joins ? 0 : 1, $this->openFlags($result, Flag::DISPERSAO_ALTA), $context);
        }
    }

    /**
     * SITUATION: the third counter's entry comes six seconds BEFORE the other two.
     *
     * EXPECTED: it is not a late entry (nobody types a car that has not come
     * yet), so it keeps its alert.
     */
    public function testAnEntryTypedBeforeTheOthersIsNotALateOne(): void
    {
        $race = $this->race();
        $early = $race->entry(3, 12, '02:54');
        $race->pass(12, '03:00', [1, 2]);

        $result = $race->run('04:00');

        $this->assertLapCounts([12 => 1], $result);
        $this->assertFalse($result->groupOfEntry($early)->isLate($early));
        $this->assertCount(1, $result->openFlags());
    }

    /**
     * SITUATION: two counters agree on car 12 while the pit log has it
     * inside the box, so the pass is HELD. A third entry comes 6 s later.
     *
     * EXPECTED: it does not join a pass that is in doubt. The pass stays
     * held and nothing counts.
     */
    public function testALateEntryNeverJoinsAHeldPass(): void
    {
        $race = $this->race();
        $race->pitIn(12, '02:00');
        $onTime = $race->pass(12, '03:00', [1, 2]);
        $late = $race->entry(3, 12, '03:06');

        $result = $race->run('04:00');

        $this->assertLapCounts([12 => 0], $result);
        $this->assertTrue($result->groupOfEntry($onTime[1])->retida);
        $this->assertSame([], $result->groupOfEntry($onTime[1])->atrasados);
        $this->assertFalse($result->groupOfEntry($late)->isLate($late));
    }

    /**
     * SITUATION: only counter 1 has car 12 at 03:00, and counter 3 at 03:06.
     *
     * EXPECTED: there is no agreed pass to join. Two entries six seconds
     * apart are a doubtful pass, held for a reviewer, exactly as before: a
     * late entry never makes a pass count.
     */
    public function testALateEntryNeverMakesAPassCount(): void
    {
        $race = $this->race();
        $race->entry(1, 12, '03:00');
        $race->entry(3, 12, '03:06');

        $result = $race->run('04:00');

        $this->assertLapCounts([12 => 0], $result);
        $this->assertSingleOpenFlag($result, Flag::DISPERSAO_ALTA);
    }

    /**
     * SITUATION: the late third entry, in every publish mode. In "todas" any
     * entry is a pass by itself, so the late one used to add a lap.
     *
     * EXPECTED: one lap in every mode, also when the primary source is the
     * late one: it did see the pass.
     */
    public function testInEveryPublishModeTheCrossingIsOneLap(): void
    {
        foreach (Settings::MODOS_PUBLICACAO as $mode) {
            $race = $this->race();
            $race->settings->modoPublicacao = $mode;
            $race->settings->fontePrincipalId = 3;
            $race->pass(12, '03:00', [1, 2]);
            $race->entry(3, 12, '03:06');

            $result = $race->run('04:00');

            $this->assertLapCounts([12 => 1], $result, "Mode $mode.");
            $this->assertSame(1, $race->countCars('04:00', [12])->lapCount(12), "Mode $mode, quick count.");
            $this->assertNoOpenFlags($result, "Mode $mode.");
        }
    }

    /**
     * SITUATION: a reviewer confirmed the third entry as a pass of its own;
     * in a second race its time is only estimated.
     *
     * EXPECTED: neither joins. A reviewer's word stands, and an estimated
     * time says nothing about how late it was typed.
     */
    public function testAConfirmedEntryAndOneOfEstimatedTimeStayWhereTheyWere(): void
    {
        $confirmed = $this->race();
        $confirmed->pass(12, '03:00', [1, 2]);
        $id = $confirmed->entry(3, 12, '03:06');
        $confirmed->confirm($id);
        $this->assertFalse($confirmed->run('04:00')->groupOfEntry($id)->isLate($id));

        $estimated = $this->race();
        $estimated->pass(12, '03:00', [1, 2]);
        $id = $estimated->entryWithTimeQuality(3, 12, '03:06', Entry::TEMPO_ESTIMADO);
        $this->assertFalse($estimated->run('04:00')->groupOfEntry($id)->isLate($id));
    }

    /**
     * SITUATION: four counters; 1 and 2 are on time, 3 and 4 both late, at
     * 03:05.5 and 03:07.
     *
     * EXPECTED: two late counters AGREE with each other, so they are a pass
     * of their own, held for being too close to the one before. That may be
     * a second car with the number typed wrong twice, so a reviewer decides,
     * as before. The rule is for one late entry alone.
     */
    public function testTwoLateCountersWhoAgreeAreStillAskedAbout(): void
    {
        $race = RaceScenario::withCounters(4);
        $race->start('00:00');
        $race->firstCrossing([12]);
        $race->pass(12, '03:00', [1, 2]);
        $third = $race->entry(3, 12, '03:05.5');
        $fourth = $race->entry(4, 12, '03:07');

        $result = $race->run('04:00');

        $this->assertLapCounts([12 => 1], $result);
        $pass = $result->groupOfEntry($third);
        $this->assertSame([$third, $fourth], $pass->entryIds());
        $this->assertTrue($pass->retida);
        $this->assertCount(1, $result->openFlags());
    }

    /**
     * SITUATION: car 12 at 03:00 and car 21 at 03:06, both typed by counters
     * 1 and 2. Counter 3 has nothing for 21, and a 12 at 03:06: a late 12,
     * or a 21 typed wrong?
     *
     * EXPECTED: both cars' laps count whatever the answer. One alert names
     * both cars and has no suggestion. "Está correto" closes it and adds no
     * lap; moving the entry to car 21 closes it too, and then the misses
     * are the other way round.
     */
    public function testALateEntryThatMayBeAnotherCarStillAsks(): void
    {
        $race = $this->race();
        $race->firstCrossing([21], '00:40');
        $onTime = $race->pass(12, '03:00', [1, 2]);
        $race->pass(21, '03:06', [1, 2]);
        $late = $race->entry(3, 12, '03:06');

        $result = $race->run('04:00');

        $this->assertLapCounts([12 => 1, 21 => 1], $result);
        $flag = $this->assertSingleOpenFlag($result, Flag::TROCA_PROVAVEL);
        $this->assertSame([12, 21], $flag->carros);
        $this->assertSame([$onTime[1], $onTime[2], $late], $flag->passagemIds);
        $this->assertSame(3, $flag->fonteId);
        $this->assertNull($flag->sugestao);
        $this->assertNull($flag->contagemEmDuvida);
        $this->assertSame(Flag::EFEITO_NENHUM, $flag->efeitoDeConfirmar);

        $decision = $race->confirm($onTime[1]);
        $kept = $race->run('04:00');
        $this->assertNoOpenFlags($kept);
        $this->assertLapCounts([12 => 1, 21 => 1], $kept);
        $race->undo($decision);

        $race->reassign($late, 21);
        $moved = $race->run('04:00');
        $this->assertNoOpenFlags($moved);
        $this->assertLapCounts([12 => 1, 21 => 1], $moved);
        $this->assertArrayHasKey('perdidas', $moved->cars[12]->contaPorFonte[3]);
        $this->assertSame(['vistas' => 2], $moved->cars[21]->contaPorFonte[3]);
    }

    /**
     * SITUATION: the same, but counter 3's phone has not uploaded past car
     * 21's pass yet.
     *
     * EXPECTED: no alert: its 21 may still arrive.
     */
    public function testTheQuestionWaitsForTheCountersUpload(): void
    {
        $race = $this->race();
        $race->firstCrossing([21], '00:40');
        $race->pass(12, '03:00', [1, 2]);
        $race->entry(3, 12, '03:06');
        $race->pass(21, '03:08', [1, 2]);
        $race->syncedThrough(3, '03:07');

        $this->assertNoOpenFlags($race->run('03:20'));
    }
}
