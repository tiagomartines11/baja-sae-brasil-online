<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;

/**
 * What the prova editor shows beside the config (BAJAAPP-35): the judge's
 * form, the names each formula can use, and one car's calculation step by
 * step ("Conta"), with its real numbers or with others typed to try.
 *
 * Read the comment of ConfigWorldTestCase first: it says what a config is
 * and what is in the made-up event.
 *
 * Two promises matter most:
 *
 *   - the calculation shown is the one a judge's save would make;
 *   - trying numbers stores nothing.
 */
final class ProvaPreviewTest extends ConfigWorldTestCase
{
    protected const EVENT = '12PV';

    /** Opening NOR brings everything for the first car that has a score: no second call is needed. */
    public function testOpeningAProvaBringsTheFormAndTheCalculation(): void
    {
        $preview = $this->open('prova', 'NOR')['preview'];

        $sheet = self::json($this->call('GET', '/api/app/scores?evt=' . self::EVENT . '&p=NOR'))['sheet'];
        $this->assertSame(['kind' => $sheet['kind'], 'fields' => $sheet['fields'], 'passes' => $sheet['passes']], $preview['form'], 'the form the judge has');
        $this->assertSame([1, true, false], [$preview['car']['number'], $preview['car']['has_score'], $preview['car']['disqualified']]);
        $this->assertSame('10', $preview['car']['values']['T']);
        $this->assertSame([
            'group' => 'pontos',
            'name' => 'NORPTS',
            'formula' => '$T ? ROUND(100 * $Tmin / $T, 2) + $PEN : 0',
            'values' => [['name' => 'T', 'value' => 10], ['name' => 'Tmin', 'value' => 10], ['name' => 'PEN', 'value' => 0]],
            'result' => 100,
            'failed' => false,
        ], $preview['car']['steps'][1]);
        $names = array_column($preview['formulas'], 'names');
        $this->assertSame(['pontos', 'NORPTS'], $preview['formulas'][1]['path']);
        $this->assertContains('Tmin', $names[1]);
        $this->assertNotContains('Tmin', $names[0], 'the totals do not exist yet when the min_max run');
    }

    /** What the judge would type, for each kind of prova. */
    public static function saves(): array
    {
        return [
            'normal, and the new best time' => ['NOR', 'save', 3, ['PRES' => 'SIM', 'T' => '5', 'PEN' => '-1.5', 'HORA' => '10:30', 'NOTA' => '']],
            'normal, a car without a score' => ['NOR', 'save', 7, ['PRES' => 'SIM', 'T' => '12.34', 'PEN' => '0', 'HORA' => '10:30', 'ITENS' => ['A', 'C'], 'NOTA' => '10']],
            'rolling, a second entry' => ['ROL', 'add', 8, ['PTS' => '5', 'MOT' => 'Bandeira']],
            'lap counting' => ['LAP', 'save', 8, ['DESCLAS' => 'NÃO']],
        ];
    }

    /**
     * The admin types numbers for a car and reads the points in "Conta". Then
     * a judge saves the same numbers for real. The points are the same.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('saves')]
    public function testTheCalculationShownIsTheOneOfARealSave(string $prova, string $action, int $car, array $values): void
    {
        if ($prova === 'ROL') {
            $this->world->execute(
                "UPDATE prova SET params = JSON_SET(params, '$.vars', CAST(? AS JSON), '$.pontos', CAST(? AS JSON)) WHERE evento_id = ? AND prova_id = 'ROL'",
                ['{"N": "COUNT($entries)"}', '{"ROLPTS": "0 - $N"}', self::EVENT]
            );
        }
        $this->world->putScore('ROL', 8, ['entries' => [['PTS' => 3, 'MOT' => 'Excesso', 'ts' => 1000]]]);
        $this->world->putScore('LAP', 7, ['VOLTAS' => 10, 'LAST' => 100, 'BEST' => 9]);
        $this->world->putScore('LAP', 8, ['VOLTAS' => 5, 'LAST' => 100, 'BEST' => 9]);
        $page = $this->open('prova', $prova);

        $tried = $this->press('check', $page, ['preview' => ['car' => $car, 'values' => $values]])['preview']['car'];

        $sheet = self::json($this->call('GET', '/api/app/scores?evt=' . self::EVENT . "&p=$prova"))['sheet'];
        $saved = self::json($this->call('POST', '/api/app/scores?evt=' . self::EVENT . "&p=$prova", [
            'id' => '00000000-0000-4000-8000-000000000001', 'action' => $action, 'car' => $car, 'form' => $sheet['form'],
            'version' => $action === 'add' ? null : array_column($sheet['cars'], 'version', 'number')[$car], 'values' => $values,
        ]));
        $this->assertSame('saved', $saved['result']);
        $points = array_values(array_filter($tried['steps'], static fn(array $step): bool => $step['group'] === 'pontos'));
        $this->assertNotSame([], $points);
        $this->assertNotNull($points[0]['result']);
        $this->assertEquals($this->world->points($prova)[$car], $points[0]['result']);
        $this->assertEquals($saved['stored']['values'], $tried['values'], 'the form shows the numbers that were tried');
        $this->assertSame(array_column($saved['stored']['entries'], 'values'), array_column($tried['entries'], 'values'));
    }

    /** Numbers are tried in a config that is being changed too. The database stays byte by byte as it was. */
    public function testTryingStoresNothing(): void
    {
        $everything = fn(): array => [
            $this->storedText('NOR'), $this->world->stored('NOR', 2), $this->world->version('NOR', 2), $this->world->points('NOR'),
            $this->world->one('SELECT totals FROM prova WHERE evento_id = ? AND prova_id = ?', [self::EVENT, 'NOR']), $this->world->logLines('NOR'),
        ];
        $page = $this->open('prova', 'NOR');
        $before = $everything();

        $answer = $this->press('check', $page, ['text' => str_replace('100 *', '200 *', $page['text']), 'preview' => ['car' => 2, 'values' => ['T' => '5']]]);

        $this->assertEquals(200, $answer['preview']['car']['steps'][1]['result'], 'with 5 seconds, car 2 is now the best');
        $this->assertSame($before, $everything());
    }

    /** A car nobody scored has nothing to work out, until somebody types numbers to try. */
    public function testACarWithoutAScore(): void
    {
        $page = $this->open('prova', 'NOR');

        $car = $this->press('check', $page, ['preview' => ['car' => 7, 'values' => null]])['preview']['car'];

        $this->assertSame([7, false, []], [$car['number'], $car['has_score'], $car['steps']]);
    }

    public function testADisqualifiedCarHasNoPointsToShow(): void
    {
        $this->world->execute('UPDATE equipe SET desclassificado = 1 WHERE evento_id = ? AND equipe_id = 2', [self::EVENT]);

        $car = $this->press('check', $this->open('prova', 'NOR'), ['preview' => ['car' => 2]])['preview']['car'];

        $this->assertTrue($car['disqualified']);
        $this->assertSame(['min_max'], array_column($car['steps'], 'group'));
    }

    /**
     * While somebody types, the config is often half written. A formula with a
     * mistake only fails itself; a field without a name hides the form; and a
     * text that is not JSON has nothing to show. None of them is a server error.
     */
    public function testAHalfWrittenConfig(): void
    {
        $page = $this->open('prova', 'NOR');
        $try = fn(string $text): ?array => $this->press('check', $page, ['text' => $text, 'preview' => ['car' => 1]])['preview'];

        $broken = $try(str_replace('ROUND(100 *', 'ROUND(100 * *', $page['text']));
        $this->assertSame([false, true], array_column($broken['car']['steps'], 'failed'));

        $nameless = $try(str_replace('"name": "Hora", ', '', $page['text']));
        $this->assertNull($nameless['form']);
        $this->assertNotSame([], $nameless['formulas'], 'whoever is writing a formula still gets the names');

        foreach (['{"inputs": [', '[]', '""', '{"inputs": 3}', '{"vars": 3}', '{"min_max": {"1A": "1"}}'] as $text) {
            $this->assertNull($try($text), $text);
        }
        $this->assertNotNull($try('{}'));
        $this->assertNotNull($try('{"inputs": [3, null, {"inputs": 4}]}'));
    }

    /**
     * The text comes from whoever is typing, so its formulas always run in the
     * safe engine, also when the site still uses the old one. touch(), which
     * makes a file, is something only the old one could run.
     */
    public function testWhatIsBeingTypedNeverRunsInTheOldEngine(): void
    {
        $before = getenv('FORMULA_ENGINE');
        putenv('FORMULA_ENGINE=eval');
        try {
            $file = sys_get_temp_dir() . '/zz-preview-' . getmypid();
            $page = $this->open('prova', 'NOR');
            $answer = $this->press('check', $page, [
                'text' => '{"inputs": [{"code": "T", "name": "T", "type": "number"}], "vars": {"A": "touch(\'' . $file . '\')"}, "posicoes": {"P": {"valor": "touch(\'' . $file . '\')"}}, "pontos": {"B": "touch(\'' . $file . '\')"}}',
                'preview' => ['car' => 1],
            ]);
            $this->assertSame([true, true], array_column($answer['preview']['car']['steps'], 'failed'));
            $this->assertFileDoesNotExist($file);
        } finally {
            putenv($before === false ? 'FORMULA_ENGINE' : "FORMULA_ENGINE=$before");
        }
    }

    /** The resultados and the menu have no judge's form. */
    public function testOnlyAProvaHasAPreview(): void
    {
        $page = $this->open('resultado', 'GER');

        $this->assertNull($page['preview']);
        $this->assertNull($this->press('check', $page, ['preview' => ['car' => 1]])['preview']);
    }
}
