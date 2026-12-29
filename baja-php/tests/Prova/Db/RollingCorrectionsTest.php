<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Model\ProvaQuery;
use Baja\Notas\RollingEntries;
use Baja\Notas\SaveOutcome;
use Baja\Notas\ScoreRows;
use Baja\Notas\ScoreSaver;
use Baja\Tests\Prova\Db\Support\JudgeWorld;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;

/**
 * Correcting and removing one entry of a rolling prova (BAJAAPP-136).
 *
 * In ROL every save ADDS a penalty to the car's list. A judge who typed 50
 * instead of 5 needs a way to put that right without touching the others.
 * Adding never conflicts, but correcting and removing do: if anybody changed
 * the car's list since the judge opened it, nothing happens and the judge is
 * shown what is there now.
 *
 * These tests call the service the new app's API uses. The made-up event is
 * explained in Support/JudgeWorld.
 */
final class RollingCorrectionsTest extends JudgeWorldTestCase
{
    protected const EVENT = '10SE';
    private const CAR = 7;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['5', '50', '10'] as $points) {
            $this->saveRolling('ROL', self::CAR, ['PTS' => $points, 'MOT' => 'Excesso']);
        }
    }

    private function saver(?string $judge = null): ScoreSaver
    {
        return new ScoreSaver(ProvaQuery::create()->filterByEventoId(self::EVENT)->findOneByProvaId('ROL'), $judge ?? $this->world->judge);
    }

    /** @return array{int, list<string>} the version and the entries' ids, as a screen shows them */
    private function open(): array
    {
        $row = ScoreRows::read(self::EVENT, 'ROL', self::CAR);
        return [$row->version, array_keys(RollingEntries::of($row->values))];
    }

    /** @return list<mixed> the points of each entry, as stored */
    private function points(): array
    {
        return array_column($this->world->stored('ROL', self::CAR)['entries'] ?? [], 'PTS');
    }

    private function lastLogLine(): array
    {
        $lines = $this->world->logLines('ROL');
        return end($lines);
    }

    /** 50 becomes 5. The others stay, and the entry keeps its place and its time. The log has before and after. */
    public function testCorrectingOneEntry(): void
    {
        [$version, $ids] = $this->open();
        $before = $this->world->stored('ROL', self::CAR)['entries'][1];

        $outcome = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $ids[1], ['PTS' => '5', 'MOT' => 'Bandeira'], $version));

        $this->assertSame(SaveOutcome::SAVED, $outcome->status);
        $this->assertSame($version + 1, $outcome->version);
        $this->assertSame($version + 1, $this->world->version('ROL', self::CAR), 'it counts as a save of the car');
        $this->assertEquals([5, 5, 10], $this->points());
        $after = $this->world->stored('ROL', self::CAR)['entries'][1];
        $this->assertSame($before['ts'], $after['ts']);
        $line = $this->lastLogLine();
        $this->assertSame($this->world->judge, $line['user']);
        $this->assertSame(self::CAR, $line['car']);
        $this->assertSame('lançamento', $line['data']['CORRIGIDO']);
        $this->assertEquals([$before, $after], [$line['data']['antes'], $line['data']['depois']]);
        $this->assertTrue($this->world->isOutdated('ROL'), 'the points are asked for');
    }

    /** The entry goes, the others stay, and the log keeps what it was. */
    public function testRemovingOneEntry(): void
    {
        [$version, $ids] = $this->open();

        $outcome = JudgeWorld::asInARequest(fn() => $this->saver()->removeEntry(self::CAR, $ids[1], $version));

        $this->assertSame(SaveOutcome::SAVED, $outcome->status);
        $this->assertEquals([5, 10], $this->points());
        $line = $this->lastLogLine();
        $this->assertSame('lançamento', $line['data']['REMOVIDO']);
        $this->assertEquals(50, $line['data']['antes']['PTS']);
        $this->assertTrue($this->world->isOutdated('ROL'));
    }

    /**
     * With the last entry gone, the car has no row at all, as before its
     * first penalty: a row with an empty list would count as one entry. Its
     * version goes on, so a screen opened before cannot match later.
     */
    public function testRemovingTheLastEntryRemovesTheScore(): void
    {
        for ($left = 3; $left > 0; $left--) {
            [$version, $ids] = $this->open();
            $this->assertCount($left, $ids);
            JudgeWorld::asInARequest(fn() => $this->saver()->removeEntry(self::CAR, $ids[0], $version));
        }

        $this->assertNull($this->world->stored('ROL', self::CAR));
        [$newVersion, $ids] = $this->open();
        $this->assertSame([], $ids);
        $this->assertGreaterThan($version, $newVersion);
    }

    /**
     * Ana has the list open. Bruno removes the first entry, so the one Ana
     * is correcting is now in another place. Hers is refused and nothing
     * changes. She is told who, when and both values, and given the entry's
     * new id: with it and the new version, her second try is accepted.
     */
    public function testACorrectionOnAnOlderListIsRefused(): void
    {
        [$version, $ids] = $this->open();
        JudgeWorld::asInARequest(fn() => $this->saver($this->world->otherJudge)->removeEntry(self::CAR, $ids[0], $version));

        $refused = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $ids[1], ['PTS' => '5', 'MOT' => 'Excesso'], $version));

        $this->assertSame(SaveOutcome::CONFLICT, $refused->status);
        $this->assertEquals([50, 10], $this->points(), 'nothing changed');
        $this->assertSame($this->world->otherJudge, $refused->conflict->by);
        $this->assertFalse($refused->conflict->deleted);
        $this->assertEquals(['PTS' => ['typed' => 5.0, 'stored' => 50]], $refused->conflict->fields);
        $this->assertArrayHasKey('RECUSADA', $this->lastLogLine()['data']);

        $again = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $refused->conflict->entry, ['PTS' => '5', 'MOT' => 'Excesso'], $refused->conflict->version));
        $this->assertSame(SaveOutcome::SAVED, $again->status);
        $this->assertEquals([5, 10], $this->points());
    }

    /** Bruno corrected the very entry Ana is correcting: she is shown his value beside hers. */
    public function testCorrectingAnEntrySomebodyCorrected(): void
    {
        [$version, $ids] = $this->open();
        JudgeWorld::asInARequest(fn() => $this->saver($this->world->otherJudge)->correctEntry(self::CAR, $ids[1], ['PTS' => '40', 'MOT' => 'Excesso'], $version));

        $refused = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $ids[1], ['PTS' => '5', 'MOT' => 'Excesso'], $version));

        $this->assertSame(SaveOutcome::CONFLICT, $refused->status);
        $this->assertFalse($refused->conflict->deleted);
        $this->assertEquals(['PTS' => ['typed' => 5.0, 'stored' => 40.0]], $refused->conflict->fields);
        $this->assertEquals([5, 40, 10], $this->points());

        $again = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $refused->conflict->entry, ['PTS' => '5', 'MOT' => 'Excesso'], $refused->conflict->version));
        $this->assertSame(SaveOutcome::SAVED, $again->status);
        $this->assertEquals([5, 5, 10], $this->points());
    }

    /** Bruno removed the very entry Ana is correcting: she is told that it is gone. */
    public function testCorrectingAnEntrySomebodyRemoved(): void
    {
        [$version, $ids] = $this->open();
        JudgeWorld::asInARequest(fn() => $this->saver($this->world->otherJudge)->removeEntry(self::CAR, $ids[1], $version));

        $refused = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $ids[1], ['PTS' => '5', 'MOT' => 'Excesso'], $version));

        $this->assertSame(SaveOutcome::CONFLICT, $refused->status);
        $this->assertTrue($refused->conflict->deleted);
        $this->assertNull($refused->conflict->entry);
        $this->assertEquals([5, 10], $this->points());
    }

    /** Two people press "Remover" on the same entry. One entry goes, not two. */
    public function testRemovingTheSameEntryTwiceRemovesOne(): void
    {
        [$version, $ids] = $this->open();
        JudgeWorld::asInARequest(fn() => $this->saver($this->world->otherJudge)->removeEntry(self::CAR, $ids[1], $version));

        $second = JudgeWorld::asInARequest(fn() => $this->saver()->removeEntry(self::CAR, $ids[1], $version));

        $this->assertSame(SaveOutcome::CONFLICT, $second->status);
        $this->assertTrue($second->conflict->deleted);
        $this->assertEquals([5, 10], $this->points());
    }

    /**
     * The spreadsheet writes scores without raising the version, because it
     * is not a person's save. Here it changed the entry the judge has open.
     * The version still matches, but the content does not: refused.
     */
    public function testAnEntryRewrittenWithoutANewVersionIsNotTouched(): void
    {
        [$version, $ids] = $this->open();
        $this->world->execute("UPDATE input SET dados = JSON_SET(dados, '$.entries[1].PTS', 51) WHERE evento_id = ? AND prova_id = 'ROL' AND equipe_id = ?", [self::EVENT, self::CAR]);
        $this->assertSame($version, $this->world->version('ROL', self::CAR));

        $refused = JudgeWorld::asInARequest(fn() => $this->saver()->removeEntry(self::CAR, $ids[1], $version));

        $this->assertSame(SaveOutcome::CONFLICT, $refused->status);
        $this->assertEquals([5, 51, 10], $this->points());
    }

    /** A value the form does not allow is refused before anything else, as when adding. */
    public function testAWrongValueIsRefused(): void
    {
        [$version, $ids] = $this->open();

        $outcome = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $ids[1], ['PTS' => '-5', 'MOT' => 'Excesso'], $version));

        $this->assertSame(SaveOutcome::INVALID, $outcome->status);
        $this->assertArrayHasKey('PTS', $outcome->errors);
        $this->assertEquals([5, 50, 10], $this->points());
    }

    /** "Salvar" without having changed anything: no new version and no line in the log. */
    public function testCorrectingToTheSameValuesDoesNothing(): void
    {
        [$version, $ids] = $this->open();
        $lines = count($this->world->logLines('ROL'));

        $outcome = JudgeWorld::asInARequest(fn() => $this->saver()->correctEntry(self::CAR, $ids[1], ['PTS' => '50', 'MOT' => 'Excesso'], $version));

        $this->assertSame(SaveOutcome::UNCHANGED, $outcome->status);
        $this->assertSame($version, $this->world->version('ROL', self::CAR));
        $this->assertCount($lines, $this->world->logLines('ROL'));
    }
}
