<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Contagem\Service\ClassificationWriter;
use Baja\Model\ProvaQuery;
use Baja\Tests\Prova\Db\Support\JudgeWorldTestCase;

/**
 * Two judges on the same car, on the pages used today (BAJAAPP-136).
 *
 * THE PROBLEM
 *
 * Ana opens car 7. Before she saves, Bruno opens it too, types and saves.
 * Ana's form still shows what was there before Bruno. When she saves, the
 * form sends EVERY field, so Bruno's work was erased and nobody knew.
 *
 * THE RULE
 *
 * If anybody saved the car since it was opened, the save is refused, also
 * when the two changed different fields. Nothing is merged. Each car has a
 * version, a number that goes up with every save made by a person, and the
 * form carries the one it was opened with.
 *
 * Here "Ana" is $this->world->judge and "Bruno" is $this->world->otherJudge.
 * The made-up event is explained in Support/JudgeWorld.
 */
final class JudgeConflictsTest extends JudgeWorldTestCase
{
    protected const EVENT = '06SE';

    /** Ana opens the car: the version her form carries. */
    private function open(int $car, string $prova = 'NOR'): array
    {
        $version = self::versionIn($this->openEntry($prova, $car)['body']);
        $this->assertNotNull($version, 'the form carries the version');
        return ['_versao' => $version];
    }

    private function brunoSaves(int $car, array $fields, string $prova = 'NOR'): void
    {
        $saved = $this->saveEntry($prova, $car, $fields + $this->open($car, $prova), judge: $this->world->otherJudge);
        $this->assertSame(302, $saved['status']);
    }

    /**
     * Ana typed a time, Bruno a penalty: different fields. Ana is refused
     * all the same, nothing is stored, and her screen shows both values of
     * each field that differs, who saved the other and when.
     */
    public function testASaveOverSomebodyElsesIsRefusedAndShowsBothValues(): void
    {
        $this->saveEntry('NOR', 7, self::normalFields('10.25', ['PEN' => '-1.5', 'NOTA' => '10']));
        $ana = $this->open(7);
        $this->brunoSaves(7, self::normalFields('10.25', ['PEN' => '-4.5', 'NOTA' => '0']));

        $refused = $this->saveEntry('NOR', 7, self::normalFields('9.75', ['PEN' => '-1.5', 'NOTA' => '10']) + $ana);

        $this->assertSame(409, $refused['status']);
        $this->assertEquals([10.25, -4.5], [$this->world->stored('NOR', 7)['T'], $this->world->stored('NOR', 7)['PEN']], 'what Bruno saved is untouched');
        $text = html_entity_decode(strip_tags(str_replace('<li>', "\n", $refused['body'])));
        $this->assertMatchesRegularExpression('/Nada foi salvo\. "' . $this->world->otherJudge . '" salvou este carro às \d\d:\d\d, depois que você abriu esta tela\./', $text);
        $this->assertStringContainsString('Tempo [s]: você tem 9.75, está gravado 10.25', $text);
        $this->assertStringContainsString('Penalidade: você tem -1.5, está gravado -4.5', $text);
        // An option is shown by its text, as in the form, not by its code.
        $this->assertStringContainsString('Nota: você tem Bom, está gravado Ruim', $text);
        $this->assertStringNotContainsString('Presente: você tem', $text, 'equal fields are not listed');
        // What Ana typed is still in the form.
        $this->assertMatchesRegularExpression('/name="T"[^>]*value="9.75"/', $refused['body']);
        $this->assertMatchesRegularExpression('/name="PEN"[^>]*value="-1.5"/', $refused['body']);
    }

    /** Having seen both values, Ana presses Salvar again. Now it is accepted. */
    public function testSavingAgainAfterSeeingTheOtherValuesIsAccepted(): void
    {
        $ana = $this->open(7);
        $this->brunoSaves(7, self::normalFields('10.25'));
        $refused = $this->saveEntry('NOR', 7, self::normalFields('9.75') + $ana);

        $again = $this->saveEntry('NOR', 7, self::normalFields('9.75') + ['_versao' => self::versionIn($refused['body'])]);

        $this->assertSame(302, $again['status']);
        $this->assertEquals(9.75, $this->world->stored('NOR', 7)['T']);
    }

    /** ...unless somebody saved a third time meanwhile: then she sees those values first. */
    public function testAThirdSaveMeanwhileIsAConflictAgain(): void
    {
        $ana = $this->open(7);
        $this->brunoSaves(7, self::normalFields('10.25'));
        $refused = $this->saveEntry('NOR', 7, self::normalFields('9.75') + $ana);
        $this->brunoSaves(7, self::normalFields('11.25'));

        $again = $this->saveEntry('NOR', 7, self::normalFields('9.75') + ['_versao' => self::versionIn($refused['body'])]);

        $this->assertSame(409, $again['status']);
        $this->assertStringContainsString('está gravado 11.25', $again['body']);
    }

    /** Both values are in the log, also the one that was refused. */
    public function testARefusedSaveIsInTheLogWithBothValues(): void
    {
        $ana = $this->open(7);
        $this->brunoSaves(7, self::normalFields('10.25'));
        $this->saveEntry('NOR', 7, self::normalFields('9.75') + $ana);

        $lines = $this->world->logLines('NOR');
        $this->assertCount(2, $lines);
        $this->assertSame([$this->world->judge, 7], [$lines[1]['user'], $lines[1]['car']]);
        $this->assertArrayHasKey('RECUSADA', $lines[1]['data']);
        $this->assertEquals(['T' => 9.75], $lines[1]['data']['digitado']);
        $this->assertEquals(['T' => 10.25], $lines[1]['data']['gravado']);
    }

    /** Two first scores: nobody had saved the car. The second one is a conflict. */
    public function testTwoFirstScoresAreAConflict(): void
    {
        $ana = $this->open(7);
        $this->assertSame(['_versao' => '0'], $ana);
        $this->brunoSaves(7, self::normalFields('10.25'));

        $this->assertSame(409, $this->saveEntry('NOR', 7, self::normalFields('9.75') + $ana)['status']);
    }

    /** Bruno deleted the score that Ana has open. Her save would bring it back: she is told first. */
    public function testSavingOverADeletedScoreIsAConflict(): void
    {
        $this->saveEntry('NOR', 7, self::normalFields('10.25'));
        $ana = $this->open(7);
        $this->deleteEntry('NOR', 7, $this->open(7), $this->world->otherJudge);

        $refused = $this->saveEntry('NOR', 7, self::normalFields('9.75') + $ana);

        $this->assertSame(409, $refused['status']);
        $this->assertStringContainsString('apagou esta nota', $refused['body']);
        $this->assertStringContainsString('está gravado (vazio)', $refused['body']);
        $this->assertNull($this->world->stored('NOR', 7));
    }

    /**
     * The numbers are never used twice. Ana has the car open at version 1.
     * Bruno deletes the score and types a new one. If the count started
     * again, the new score would be version 1 too, and Ana's old form would
     * be taken for a form that had seen it.
     */
    public function testAVersionIsNeverUsedTwice(): void
    {
        $this->saveEntry('NOR', 7, self::normalFields('10.25'));
        $ana = $this->open(7);
        $this->deleteEntry('NOR', 7, $this->open(7), $this->world->otherJudge);
        $this->brunoSaves(7, self::normalFields('12.25'));

        $this->assertSame(['_versao' => '1'], $ana);
        $this->assertSame(3, $this->world->version('NOR', 7));
        $this->assertSame(409, $this->saveEntry('NOR', 7, self::normalFields('9.75') + $ana)['status']);
        $this->assertEquals(12.25, $this->world->stored('NOR', 7)['T']);
    }

    /** Deleting follows the same rule: Ana sees what Bruno typed before it can be deleted. */
    public function testDeletingAScoreSomebodyJustChangedIsRefused(): void
    {
        $this->saveEntry('NOR', 7, self::normalFields('10.25'));
        $ana = $this->open(7);
        $this->brunoSaves(7, self::normalFields('8.25'));

        $refused = $this->deleteEntry('NOR', 7, self::normalFields('10.25') + $ana);

        $this->assertSame(409, $refused['status']);
        $this->assertStringContainsString('Nada foi apagado.', $refused['body']);
        $this->assertStringContainsString('está gravado 8.25', $refused['body']);
        $this->assertEquals(8.25, $this->world->stored('NOR', 7)['T']);

        $this->deleteEntry('NOR', 7, self::normalFields('10.25') + ['_versao' => self::versionIn($refused['body'])]);
        $this->assertNull($this->world->stored('NOR', 7));
    }

    /**
     * A double click on Salvar, or saving again because the answer never
     * came: everything typed is already stored. Not a conflict of Ana with
     * herself, not a second save, no second line in the log.
     */
    public function testTheSameSaveTwiceCountsOnce(): void
    {
        $form = self::normalFields('10') + $this->open(7);

        $answers = [$this->saveEntry('NOR', 7, $form)['status'], $this->saveEntry('NOR', 7, $form)['status']];

        $this->assertSame([302, 302], $answers);
        $this->assertSame(1, $this->world->version('NOR', 7));
        $this->assertCount(1, $this->world->logLines('NOR'));
    }

    /** A form opened before the update carries no version. It saves as before the update. */
    public function testAFormWithoutAVersionSavesAsBefore(): void
    {
        $this->brunoSaves(7, self::normalFields('10.25', ['PEN' => '-4.5']));

        $saved = $this->saveEntry('NOR', 7, self::normalFields('9.75'));

        $this->assertSame(302, $saved['status']);
        $this->assertEquals([9.75, 0], [$this->world->stored('NOR', 7)['T'], $this->world->stored('NOR', 7)['PEN']]);
        // But whoever has the car open is told about it.
        $this->assertSame(2, $this->world->version('NOR', 7));
    }

    /** A wrong value keeps the version the form was opened with: fixing it must not skip the check. */
    public function testAWrongValueDoesNotHideAConflict(): void
    {
        $ana = $this->open(7);
        $wrong = $this->saveEntry('NOR', 7, self::normalFields('9.75', ['PEN' => '5']) + $ana);
        $this->assertSame(422, $wrong['status']);
        $this->brunoSaves(7, self::normalFields('10.25'));

        $fixed = $this->saveEntry('NOR', 7, self::normalFields('9.75') + ['_versao' => self::versionIn($wrong['body'])]);

        $this->assertSame(409, $fixed['status']);
    }

    /**
     * Only a person's save counts. Car 2's save works the points of car 1
     * out again, and the lap counting publishes laps every few seconds:
     * neither may refuse the judge who has the car open.
     */
    public function testRecalculatingAndCountingLapsAreNotConflicts(): void
    {
        $this->saveEntry('NOR', 1, self::normalFields('10.25'));
        $ana = $this->open(1);
        $this->saveEntry('NOR', 2, self::normalFields('8.25'));
        $this->assertSame(302, $this->saveEntry('NOR', 1, self::normalFields('9.75') + $ana)['status']);

        $ana = $this->open(1, 'LAP');
        $this->world->putScore('LAP', 1, ['VOLTAS' => 3, 'LAST' => 200, 'BEST' => 55]);  // the count makes the row
        $this->assertSame(302, $this->saveEntry('LAP', 1, ['DESCLAS' => 'NÃO'] + $ana)['status']);
        $this->assertEquals(3, $this->world->stored('LAP', 1)['VOLTAS']);
    }

    /** The same rule for the typed fields of a lap counting prova. The laps are not listed as a difference. */
    public function testALapsProvaRefusesTheSameWay(): void
    {
        $this->world->putScore('LAP', 1, ['VOLTAS' => 3, 'LAST' => 200, 'BEST' => 55]);
        $ana = $this->open(1, 'LAP');
        $this->brunoSaves(1, ['DESCLAS' => 'SIM'], 'LAP');

        $refused = $this->saveEntry('LAP', 1, ['DESCLAS' => 'NÃO'] + $ana);

        $this->assertSame(409, $refused['status']);
        $this->assertStringContainsString('você tem NÃO, está gravado SIM', $refused['body']);
        $this->assertStringNotContainsString('Voltas: você tem', $refused['body']);
        $this->assertSame('SIM', $this->world->stored('LAP', 1)['DESCLAS']);
    }

    /** The lap counting was busy for more than 10 s: nothing is saved, what was typed stays on the screen, and it is in the log. */
    public function testABusyLapCountKeepsWhatWasTyped(): void
    {
        $this->world->one('SELECT GET_LOCK(?, 0)', ['contagem_' . self::EVENT . '_LAP']);  // the count, working
        $refused = $this->saveEntry('LAP', 1, ['DESCLAS' => 'SIM'] + $this->open(1, 'LAP'));
        $this->world->one('SELECT RELEASE_LOCK(?)', ['contagem_' . self::EVENT . '_LAP']);

        $this->assertSame(503, $refused['status']);
        $this->assertStringContainsString('Nada foi salvo. A contagem de voltas está ocupada', $refused['body']);
        $this->assertMatchesRegularExpression('/<option value="SIM" selected>/', $refused['body']);
        $this->assertNull($this->world->stored('LAP', 1));
        [$line] = $this->world->logLines('LAP');
        $this->assertSame([$this->world->judge, 1, ['DESCLAS' => 'SIM']], [$line['user'], $line['car'], $line['data']['digitado']]);
        $this->assertStringContainsString('desistiu de esperar', $line['data']['RECUSADA']);
    }

    /**
     * "Marcar todos os presentes como aptos" fills a field in for many cars.
     * It is a person's save too: Ana, who has car 1 open with that field
     * empty, would otherwise empty it again without knowing.
     */
    public function testMarkingEveryCarIsASaveOfEachOne(): void
    {
        $this->world->execute(
            "UPDATE prova SET params = JSON_SET(JSON_ARRAY_APPEND(params, '$.inputs', CAST(? AS JSON)), '$.contagem', CAST(? AS JSON)) WHERE evento_id = ? AND prova_id = 'LAP'",
            [json_encode(['code' => 'APTO', 'name' => 'Apto', 'type' => 'enum', 'options' => ['SIM', 'NÃO'], 'pass' => 2]), json_encode(['campo_classificacao' => 'APTO']), self::EVENT]
        );
        $ana = $this->open(1, 'LAP');

        $marked = ClassificationWriter::markAllPresent(ProvaQuery::create()->filterByEventoId(self::EVENT)->findOneByProvaId('LAP'), $this->world->otherJudge);

        $this->assertCount(44, $marked['marcados'], 'every present car');
        $this->assertSame(1, $this->world->version('LAP', 1));
        $this->assertSame(409, $this->saveEntry('LAP', 1, ['DESCLAS' => 'NÃO'] + $ana)['status']);
        $this->assertSame('SIM', $this->world->stored('LAP', 1)['APTO']);
    }
}
