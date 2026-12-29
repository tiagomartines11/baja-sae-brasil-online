<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Tests\Support\WritableTestDatabase;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;

/**
 * What happens when a judge saves a score on the pages used today
 * (juiz/entry.php and juiz/rolling_entry.php): what is stored, the points,
 * the line in the log, the phone notification, and where the browser goes.
 *
 * WHY THIS EXISTS
 *
 * The rules of a save used to live inside those pages. They moved into
 * classes that the new app uses too (BAJAAPP-136). These tests were written
 * BEFORE the move, and passed on the old code: they are the proof that
 * whoever uses the old pages sees no difference.
 *
 * The made-up event and its provas are explained in Support/JudgeWorld.
 */
final class JudgeSavesTest extends JudgeWorldTestCase
{
    protected const EVENT = '04SE';

    /** How many phone notifications the saves so far put in the queue. Nothing sends them in a test. */
    private function notifications(): int
    {
        return (int) WritableTestDatabase::separatePdo()->query("SELECT COUNT(*) FROM push_mensagem WHERE evento_id = '04SE'")->fetchColumn();
    }

    // --- A normal prova --------------------------------------------------------

    /**
     * The first score of a car. Every kind of field is stored in its own
     * form: a number as a number, a list joined with commas, an empty field
     * as null. The log says who saved what. "Salvar" goes back to the list.
     */
    public function testAFirstSaveStoresEveryKindOfField(): void
    {
        $saved = $this->saveEntry('NOR', 7, ['PRES' => 'SIM', 'T' => '12.50', 'PEN' => '-3', 'HORA' => '10:30', 'ITENS' => ['A', 'C'], 'NOTA' => '10']);

        $this->assertSame([302, 'dashboard.php?p=NOR'], [$saved['status'], $saved['location']]);
        $expected = ['PRES' => 'SIM', 'T' => 12.5, 'PEN' => -3, 'HORA' => '10:30', 'ITENS' => 'A,C', 'NOTA' => '10'];
        $this->assertEqualsCanonicalizing($expected, $this->world->stored('NOR', 7));
        $this->assertEquals([['user' => $this->world->judge, 'car' => 7, 'data' => $expected]], $this->world->logLines('NOR'));
        // The only car has the lowest time: 100 points, minus the penalty of 3.
        $this->assertEquals([7 => 97], $this->world->points('NOR'));
    }

    /**
     * Car 1 did 10 s and has 100 points. Then car 2 does 8 s. Car 2 now has
     * the best time, so car 1 drops to 80 points although nobody touched it.
     */
    public function testASaveUpdatesThePointsOfTheOtherCars(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10'));
        $this->assertEquals([1 => 100], $this->world->points('NOR'));

        $this->saveEntry('NOR', 2, self::normalFields('8'));

        $this->assertEquals([1 => 80, 2 => 100], $this->world->points('NOR'));
    }

    /** Correcting one field: the log holds only what changed, with the new value. */
    public function testTheLogHoldsOnlyWhatChanged(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10.25'));
        $this->saveEntry('NOR', 1, self::normalFields('10.25', ['PEN' => '-2.0', 'HORA' => '11:00']));

        $second = $this->world->logLines('NOR')[1]['data'];
        $this->assertArrayNotHasKey('T', $second);
        $this->assertArrayNotHasKey('PRES', $second);
        $this->assertSame('11:00', $second['HORA']);
        $this->assertEquals(-2, $second['PEN']);
        $this->assertEquals([1 => 98], $this->world->points('NOR'));
    }

    /**
     * Salvar with nothing changed: no second line in the log and no
     * notification.
     */
    public function testSavingTheSameValuesAgainDoesNothing(): void
    {
        $fields = self::normalFields('10.25', ['PEN' => '-1.5', 'ITENS' => ['B', 'C']]);
        $this->saveEntry('NOR', 1, $fields);
        $before = $this->notifications();
        $again = $this->saveEntry('NOR', 1, $fields);

        $this->assertSame([302, 'dashboard.php?p=NOR'], [$again['status'], $again['location']]);
        $this->assertCount(1, $this->world->logLines('NOR'));
        $this->assertSame($before, $this->notifications());
    }

    /**
     * The teams get a notification with the points, unless the judge changed
     * a field marked "sensitive" (here, the time T): that one is announced
     * later, by hand.
     */
    public function testANotificationIsSentOnlyWhenNoSensitiveFieldChanged(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10.25'));
        $this->assertSame(0, $this->notifications());
        $this->saveEntry('NOR', 1, self::normalFields('10.25', ['PEN' => '-2']));
        $this->assertSame(1, $this->notifications());
    }

    /**
     * A PECULIARITY OF TODAY'S CODE, kept as it is and reported to the
     * maintainers. The time is a whole number, 10. It is stored as the
     * integer 10 and compared with the decimal 10.0 that the form gives, and
     * PHP says those are not identical. So when only the penalty changes, the
     * time is also written to the log and, because it is "sensitive", the
     * teams are not notified. With 10.25 (the test above) neither happens.
     */
    public function testAWholeNumberCountsAsChangedWhenAnotherFieldChanges(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10'));
        $this->saveEntry('NOR', 1, self::normalFields('10', ['PEN' => '-2']));

        $this->assertEquals(['T' => 10, 'PEN' => -2], $this->world->logLines('NOR')[1]['data']);
        $this->assertSame(0, $this->notifications());
    }

    /** "Salvar e Avançar" opens the next number. */
    public function testSalvarEAvancarOpensTheNextCar(): void
    {
        $saved = $this->saveEntry('NOR', 1, self::normalFields('10'), 'Salvar e Avançar');

        $this->assertSame('entry.php?p=NOR&t=2', $saved['location']);
    }

    /**
     * A value the form does not allow (a positive penalty). Nothing is
     * saved, and the form comes back with the reason and with everything
     * the judge typed, so nothing has to be typed twice.
     */
    public function testARefusedValueSavesNothingAndKeepsWhatWasTyped(): void
    {
        $refused = $this->saveEntry('NOR', 1, self::normalFields('10.25', ['PEN' => '5']));

        $this->assertSame(422, $refused['status']);
        $this->assertStringContainsString('Nada foi salvo', $refused['body']);
        $this->assertMatchesRegularExpression('/name="T"[^>]*value="10.25"|value="10.25"[^>]*name="T"/', $refused['body']);
        $this->assertNull($this->world->stored('NOR', 1));
        $this->assertSame([], $this->world->logLines('NOR'));
    }

    /** "Deletar Nota" removes the car's score and leaves a line in the log. */
    public function testDeletingRemovesTheScore(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10'));
        $deleted = $this->deleteEntry('NOR', 1);

        $this->assertSame([302, 'dashboard.php?p=NOR'], [$deleted['status'], $deleted['location']]);
        $this->assertNull($this->world->stored('NOR', 1));
        $this->assertSame(['DELETED' => '---'], $this->world->logLines('NOR')[1]['data']);
    }

    /**
     * WHAT WENT WRONG: "Deletar Nota" removed the score and left the points
     * of everybody else as they were. Car 2 did 8 s, the best time, so car 1
     * (10 s) has 80 points. Car 2 is deleted: car 1 now has the best time,
     * but kept its 80 points until the next save in the prova.
     */
    public function testDeletingTheBestScoreUpdatesTheOtherCars(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10'));
        $this->saveEntry('NOR', 2, self::normalFields('8'));
        $this->assertEquals([1 => 80, 2 => 100], $this->world->points('NOR'));

        $this->deleteEntry('NOR', 2);

        $this->assertEquals([1 => 100], $this->world->points('NOR'));
    }

    // --- A rolling prova -------------------------------------------------------

    /**
     * Each save adds an entry, with the time it was saved ("ts"). The log
     * holds the entry as stored.
     */
    public function testEachRollingSaveAddsAnEntry(): void
    {
        $first = $this->saveRolling('ROL', 3, ['PTS' => '5', 'MOT' => 'Excesso'], 'Salvar e Avançar');
        $second = $this->saveRolling('ROL', 3, ['PTS' => '10', 'MOT' => 'Bandeira']);

        $this->assertSame('rolling_entry.php?p=ROL', $first['location']);
        $this->assertSame('dashboard.php?p=ROL', $second['location']);
        $entries = $this->world->stored('ROL', 3)['entries'];
        $this->assertEquals([['Excesso', 5], ['Bandeira', 10]], array_map(fn(array $entry) => [$entry['MOT'], $entry['PTS']], $entries));
        $this->assertEqualsWithDelta(time(), $entries[1]['ts'], 60);
        $this->assertEquals($entries, array_column($this->world->logLines('ROL'), 'data'));
    }

    /** A car that is not present cannot be chosen, and nothing typed is lost. */
    public function testARollingEntryForAnAbsentCarIsRefused(): void
    {
        $refused = $this->saveRolling('ROL', 9, ['PTS' => '5', 'MOT' => 'Excesso']);

        $this->assertSame(422, $refused['status']);
        $this->assertStringContainsString('value="5"', $refused['body']);
        $this->assertNull($this->world->stored('ROL', 9));
    }

    /**
     * WHAT WENT WRONG: the list of cars had an "Editar" link in a rolling
     * prova too. It opened the form of a normal prova, empty, and saving it
     * replaced all the car's entries by that one form. Now the link is gone,
     * and a form that was still open cannot do it either.
     */
    public function testARollingListCannotBeReplacedByOneForm(): void
    {
        $this->saveRolling('ROL', 3, ['PTS' => '5', 'MOT' => 'Excesso']);
        $this->saveRolling('ROL', 3, ['PTS' => '10', 'MOT' => 'Bandeira']);
        $list = $this->world->stored('ROL', 3);

        $dashboard = fn(string $prova) => $this->openPage(self::EVENT, 'dashboard.php', $this->world->judge, ['p' => $prova])['body'];
        $this->assertStringNotContainsString('Editar', $dashboard('ROL'));
        $this->assertStringContainsString('Editar', $dashboard('NOR'));
        $this->assertSame('rolling_entry.php?p=ROL', $this->openEntry('ROL', 3)['location']);
        $this->assertSame('rolling_entry.php?p=ROL', $this->saveEntry('ROL', 3, ['PTS' => '1', 'MOT' => 'Excesso'])['location']);
        $this->assertSame('rolling_entry.php?p=ROL', $this->deleteEntry('ROL', 3)['location']);
        $this->assertSame($list, $this->world->stored('ROL', 3));
    }

    /**
     * The pages load a script that sends the form without leaving the page
     * (default/js/salvar-nota.js, tested in tests/js). It says so with a
     * header, and gets the address to go to as JSON. A refusal is the same
     * page as without it.
     */
    public function testTheScriptThatSavesGetsTheAddressAsJson(): void
    {
        $this->assertStringContainsString('/js/salvar-nota.js?v=', $this->openEntry('NOR', 3)['body']);
        $byScript = ['server' => ['HTTP_X_SALVAR_NOTA' => '1']];

        $answer = $this->runPage($this->entryRequest('NOR', 3, self::normalFields('10.25')) + $byScript);
        $this->assertSame([200, ''], [$answer['status'], $answer['location']]);
        $this->assertSame(['location' => 'dashboard.php?p=NOR'], json_decode($answer['body'], true));
        $this->assertEquals(10.25, $this->world->stored('NOR', 3)['T']);
        $this->assertFalse($this->world->isOutdated('NOR'), 'and the points were worked out');

        $refused = $this->runPage($this->entryRequest('NOR', 3, self::normalFields('abc')) + $byScript);
        $this->assertSame(422, $refused['status']);
        $this->assertStringContainsString('data-salvar-nota="carro"', $refused['body']);
        $this->assertStringContainsString('role="alert"', $refused['body']);

        $rolling = ['page' => 'save_rolling_entry.php', 'username' => $this->world->judge, 'event' => self::EVENT, 'get' => ['p' => 'ROL'],
            'post' => ['_csrf' => $this->token(), 'submit' => 'Salvar e Avançar', 'team' => '3', 'PTS' => '5', 'MOT' => 'Excesso']];
        $this->assertSame(['location' => 'rolling_entry.php?p=ROL'], json_decode($this->runPage($rolling + $byScript)['body'], true));
    }

    // --- A lap counting prova --------------------------------------------------

    /**
     * The count wrote 12 laps for car 1 and 10 for car 2. The judge
     * disqualifies car 1. Only the typed field changes: the laps stay, and
     * the points follow (0 for car 1; car 2 has 10 of the most laps, 12).
     */
    public function testSavingATypedFieldOfALapsProvaKeepsTheLaps(): void
    {
        $this->world->putScore('LAP', 1, ['VOLTAS' => 12, 'LAST' => 700, 'BEST' => 55]);
        $this->world->putScore('LAP', 2, ['VOLTAS' => 10, 'LAST' => 690, 'BEST' => 60]);

        $saved = $this->saveEntry('LAP', 1, ['DESCLAS' => 'SIM']);

        $this->assertSame('dashboard.php?p=LAP', $saved['location']);
        $this->assertEqualsCanonicalizing(['VOLTAS' => 12, 'LAST' => 700, 'BEST' => 55, 'DESCLAS' => 'SIM'], $this->world->stored('LAP', 1));
        $this->assertSame(['DESCLAS' => 'SIM'], $this->world->logLines('LAP')[0]['data']);
        $this->assertEqualsWithDelta([1 => 0, 2 => 400 * 10 / 12], $this->world->points('LAP'), 0.001);
    }

    /** "Limpar campos manuais" empties what people typed. The laps and the row stay. */
    public function testClearingALapsProvaKeepsTheLaps(): void
    {
        $this->world->putScore('LAP', 1, ['VOLTAS' => 12, 'LAST' => 700, 'BEST' => 55, 'DESCLAS' => 'SIM']);

        $this->deleteEntry('LAP', 1);

        $this->assertEqualsCanonicalizing(['VOLTAS' => 12, 'LAST' => 700, 'BEST' => 55, 'DESCLAS' => null], $this->world->stored('LAP', 1));
        $this->assertSame(['DELETED' => 'campos manuais'], $this->world->logLines('LAP')[0]['data']);
        $this->assertEquals([1 => 400], $this->world->points('LAP'));
    }
}
