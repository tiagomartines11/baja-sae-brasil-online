<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Api\App\Answer;
use Baja\Rbac\Authorization;
use Baja\Rbac\RbacServices;
use Baja\Rbac\SystemClock;
use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;
use Propel\Runtime\Propel;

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
    private const NEW_PROVA = '/api/app/config/prova/new?evt=' . self::EVENT;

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

    // --- Help for whoever writes a formula by hand -------------------------------------------

    /** Checks NOR with another formula for its points. @return array{array, array} the problems of that formula, and its results */
    private function points(string $formula, ?array $values = null, string $name = 'NORPTS'): array
    {
        $answer = $this->press('check', $this->open('prova', 'NOR'), [
            'text' => json_encode(['inputs' => [['code' => 'T', 'name' => 'Tempo', 'type' => 'number'], ['code' => 'PEN', 'name' => 'Pena', 'type' => 'number']], 'min_max' => ['VEL' => '$T'], 'pontos' => [$name => $formula]]),
            'preview' => ['car' => 1, 'values' => $values],
        ]);
        return [
            array_values(array_filter($answer['problems'], static fn(array $problem): bool => $problem['paths'] === [['pontos', $name]])),
            array_column($answer['preview']['formulas'], 'results')[1],
        ];
    }

    /** The marked parts, as a person would see them. JavaScript counts like this. */
    private static function marked(string $formula, array $problem): array
    {
        $units = mb_convert_encoding($formula, 'UTF-16LE', 'UTF-8');
        return array_map(static fn(array $mark): string => mb_convert_encoding(substr($units, 2 * $mark['start'], 2 * $mark['length']), 'UTF-8', 'UTF-16LE'), $problem['marks']);
    }

    /** The place of a mistake goes along with it, also after letters that take more room (é, an emoji). */
    public function testWhereAMistakeIs(): void
    {
        $formula = "'é 🏁' . ROUND(\$T,, 2)";
        $problem = $this->points($formula)[0][0];
        $this->assertSame(['formula', [',']], [$problem['code'], self::marked($formula, $problem)]);

        $this->assertSame([['start' => 6, 'length' => 0]], $this->points('$T * (')[0][0]['marks'], 'something is missing at the end');
    }

    /** A name that does not exist is marked everywhere, and the right one is offered. */
    public function testANameThatDoesNotExist(): void
    {
        $formula = '$VELL > 0 ? 10 * $VELmin / $VELL : 0';

        $problem = $this->points($formula)[0][0];

        $this->assertSame('$VELL não existe. Você quis dizer $VEL?', $problem['message']);
        $this->assertSame(['VEL', ['$VELL', '$VELL']], [$problem['suggestion'], self::marked($formula, $problem)]);
    }

    /** Written right, but it breaks for the cars whose penalty is zero: what was zero is marked. */
    public function testThePartThatFailsForSomeCars(): void
    {
        $formula = '10 + $T / ($PEN * 2)';

        [$problems, $results] = $this->points($formula);

        $this->assertSame(['running', ['($PEN * 2)']], [$problems[0]['code'], self::marked($formula, $problems[0])]);
        $this->assertNotSame([], $results['failed']);
    }

    /** "4 carros: de 25 a 100": what the formula gives over all cars, with the numbers being tried. */
    public function testWhatAFormulaGivesOverAllCars(): void
    {
        $times = array_filter(array_map(fn(int $car): mixed => $this->world->stored('NOR', $car)['T'] ?? null, [1 => 1, 2 => 2, 3 => 3, 4 => 4]));
        $results = $this->points('$T')[1];
        $this->assertEquals([count($times), min($times), max($times)], [$results['cars'], $results['lowest'], $results['highest']]);

        $this->assertEquals(1, $this->points('$T', ['T' => '1'])[1]['lowest'], 'car 1, with another time');
        $this->assertSame(['SIM'], $this->points("\$T > 0 ? 'SIM' : 'NÃO'")[1]['texts']);
    }

    /** An empty time is smaller than any other: without asking about it first, who did not run gets all the points. */
    public function testPointsNobodyEarned(): void
    {
        $this->world->putScore('NOR', 6, ['T' => null, 'PEN' => 3]);

        $results = $this->points('$VEL <= $VELmin ? 100 : 0')[1];
        $this->assertSame([6], $results['unearned']);
        $this->assertSame([], $this->points('$VEL > 0 && $VEL <= $VELmin ? 100 : 0')[1]['unearned']);
        $this->assertSame([], $this->points('10 - $PEN')[1]['unearned'], 'nothing is compared here');
        $this->assertSame([6], $this->points('0 - $PEN')[1]['negative']);
        $this->assertSame([6], $this->points('$VEL')[1]['empty']);
    }

    // --- Who uses a name ----------------------------------------------------------------

    /** What the preview says of one part of the config: ['inputs', '1'], ['min_max', 'T']. */
    private static function use(array $preview, string ...$path): array
    {
        return array_values(array_filter($preview['uses'], static fn(array $use): bool => $use['path'] === $path))[0];
    }

    /**
     * Before an admin gives the field T another code, the editor says who
     * still asks for $T. In NOR the field and its total have the same name:
     *
     *     "min_max": {"T": "$T"}                reads the FIELD
     *     "pontos": {"NORPTS": "... $Tmin / $T"} reads the TOTAL, which came later
     *
     * Mixing the two up would change the wrong formula.
     */
    public function testAFieldAndATotalOfTheSameNameAreToldApart(): void
    {
        $preview = $this->open('prova', 'NOR')['preview'];

        $field = self::use($preview, 'inputs', '1');
        $this->assertSame([['path' => ['min_max', 'T'], 'names' => ['T']]], $field['formulas']);
        $this->assertSame([4, ['T' => 4]], [$field['cars'], $field['scores']]);
        $this->assertSame([], $field['elsewhere']);
        $this->assertSame([['path' => ['pontos', 'NORPTS'], 'names' => ['T', 'Tmin']]], self::use($preview, 'min_max', 'T')['formulas']);
        $this->assertSame([['path' => ['pontos', 'NORPTS'], 'names' => ['PEN']]], self::use($preview, 'inputs', '2')['formulas']);
        $this->assertSame(0, self::use($preview, 'inputs', '3')['cars'], 'nobody typed an hour');
    }

    /** The pages of the results that would lose a value: each column, the ranking, and the brackets that choose cars by it. */
    public function testWhoUsesANameOutsideTheProva(): void
    {
        $this->world->execute(
            "UPDATE resultado SET colunas = ? WHERE evento_id = ? AND resultado_id = ?",
            ['{"colunas": [{"header": "Tempo", "val": "$PRES . $PEN"}, {"header": "PEN", "val": "1"}, {"header": "Depois", "val": "$PEN"}], "pos": "NORPTS", "tiebreak": "$HORA"}', self::EVENT, self::EVENT . '_NOR']
        );
        $this->world->addProva('CHV', 'Chave', ['type' => 'tournament', 'seeding' => [
            'able' => ['inputs' => ['NOR'], 'formula' => "\$PRES == 'SIM' ? 1 : 0"],
            'classification' => [['title' => 'Pontos', 'inputs' => ['NOR'], 'formula' => '$NORPTS'], ['title' => 'Sorteio', 'formula' => 'random']],
        ]]);

        $preview = $this->open('prova', 'NOR')['preview'];

        $places = static fn(array $use): array => array_map(static fn(array $one): array => [$one['kind'], $one['id'], array_column($one['places'], 'where')], $use['elsewhere']);
        $page = self::EVENT . '_NOR';
        $this->assertSame([['resultado', $page, ['coluna "Tempo"']], ['prova', 'CHV', ['quem participa']]], $places(self::use($preview, 'inputs', '0')));
        $this->assertSame([['resultado', $page, ['coluna "Tempo"']]], $places(self::use($preview, 'inputs', '2')), 'in "Depois", $PEN is the column before it');
        $this->assertSame([['resultado', $page, ['desempate']]], $places(self::use($preview, 'inputs', '3')));
        $this->assertSame([
            ['resultado', self::EVENT . '_GER', ['coluna "Pontos"']], ['resultado', $page, ['classificação']], ['prova', 'CHV', ['critério "Pontos"']],
        ], $places(self::use($preview, 'pontos', 'NORPTS')));
    }

    /** A repeated group gives T_1, T_2 and the list of them. Each is counted apart: with fewer repetitions, only the last ones go. */
    public function testARepeatedGroup(): void
    {
        $this->world->putScore('NOR', 5, ['T_1' => 5, 'T_2' => 6]);
        $this->world->putScore('NOR', 6, ['T_1' => 7, 'T_2' => null]);
        $page = $this->open('prova', 'NOR');

        $preview = $this->press('check', $page, [
            'text' => '{"inputs": [{"repetir": 2, "nome": "Volta", "inputs": [{"code": "T", "name": "Tempo", "type": "number"}, {"code": "D", "name": "D", "type": "number"}]}], "vars": {"M": "MENOR($T_lista) + $T_2"}, "pontos": {}}',
            'preview' => ['car' => 1],
        ])['preview'];

        $field = self::use($preview, 'inputs', '0', 'inputs', '0');
        $this->assertSame([2, ['T_1' => 2, 'T_2' => 1]], [$field['cars'], $field['scores']]);
        $this->assertSame([['path' => ['vars', 'M'], 'names' => ['T_2', 'T_lista']]], $field['formulas']);
        $this->assertSame([2, $field['formulas']], [self::use($preview, 'inputs', '0')['cars'], self::use($preview, 'inputs', '0')['formulas']]);
        $this->assertSame(0, self::use($preview, 'inputs', '0', 'inputs', '1')['cars']);
    }

    /** In a rolling prova a car has a list of entries: it counts once, however many it has. */
    public function testScoresInARollingProva(): void
    {
        $this->world->putScore('ROL', 8, ['entries' => [['PTS' => 3, 'MOT' => 'Excesso', 'ts' => 1000], ['PTS' => 2, 'ts' => 1001]]]);

        $preview = $this->open('prova', 'ROL')['preview'];

        $this->assertSame([1, 1], [self::use($preview, 'inputs', '0')['cars'], self::use($preview, 'inputs', '1')['cars']]);
    }

    // --- A prova that is being created --------------------------------------------------

    /**
     * It has no scores, and at first not even a code. The editor still shows
     * the judge's form, checks the formulas, and works out numbers to try.
     */
    public function testAProvaThatDoesNotExistYet(): void
    {
        $check = fn(?string $id): Answer => $this->call('POST', self::NEW_PROVA, [
            'action' => 'check', 'id' => $id, 'name' => '', 'provas' => [], 'preview' => ['car' => 3, 'values' => ['T' => '5']],
            'text' => '{"inputs": [{"code": "T", "name": "Tempo", "type": "number"}], "pontos": {"P": "2 * $T", "Q": "$T +"}}',
        ], $this->admin);

        $answer = $check(null);
        $this->assertSame(200, $answer->status);
        $body = self::json($answer);
        $this->assertSame([['pontos', 'Q']], $body['problems'][0]['paths']);
        $this->assertSame(['T'], array_column($body['preview']['form']['fields'], 'code'));
        $this->assertSame([10, null], array_column($body['preview']['car']['steps'], 'result'));
        $this->assertSame([3, false], [$body['preview']['car']['number'], $body['preview']['car']['has_score']]);
        $this->assertCount(44, $body['preview']['cars'], 'every car that is present');

        $this->assertSame(422, $check('sem espaço')->status);
        $this->assertSame(422, $this->call('POST', self::NEW_PROVA, ['action' => 'create', 'id' => null, 'name' => 'X', 'provas' => [], 'text' => '{}'], $this->admin)->status);
    }

    // --- Who may see it -----------------------------------------------------------------

    /**
     * The preview shows scores and points, some not published yet. So it opens
     * for exactly those who may configure THIS prova, and nobody else.
     */
    public function testWhoMayNotConfigureTheProvaSeesNothing(): void
    {
        $page = $this->open('prova', 'NOR');
        $person = $this->world->judge;  // may type scores in NOR, and nothing else
        $ask = fn(string $address, array $more = []): int => $this->call('POST', $address, $more + [
            'action' => 'check', 'name' => 'X', 'provas' => [], 'text' => $page['text'], 'preview' => ['car' => 1],
        ], $person)->status;

        $this->assertSame(403, $ask(self::address('prova', 'NOR')), 'a judge of this prova');
        $this->assertSame(403, $this->call('GET', self::address('prova', 'NOR'), judge: $person)->status);
        $this->assertSame(403, $ask(self::NEW_PROVA, ['id' => null]));

        // No role of the site gives one prova alone, but one can be made. Theirs is ROL.
        $this->world->execute("INSERT INTO role (code, name, is_system, allowed_scope_types) VALUES ('zz_configures_a_prova', 'Teste', 0, 'prova')");
        try {
            $this->world->execute("INSERT INTO role_permission (role_id, permission) SELECT role_id, 'prova.configure' FROM role WHERE code = 'zz_configures_a_prova'");
            $this->world->letJudgeScore('ROL', 'zz_configures_a_prova');
            // What they may do was read already, and is kept until the request ends.
            Authorization::useServices(RbacServices::create(Propel::getWriteConnection('resultados'), new SystemClock()));
            $this->assertSame(200, $ask(self::address('prova', 'ROL')), 'their own');
            $this->assertSame(403, $ask(self::address('prova', 'NOR')), 'another prova of the event');
            $this->assertSame(403, $ask('/api/app/config/prova?evt=26BR&p=AVF'), 'another event');
            $this->assertSame(403, $ask(self::NEW_PROVA, ['id' => null]), 'a new one takes the whole event');
        } finally {
            Authorization::useServices(null);
            $this->world->execute("DELETE user_role FROM user_role JOIN role USING (role_id) WHERE role.code = 'zz_configures_a_prova'");
            $this->world->execute("DELETE role, role_permission FROM role LEFT JOIN role_permission USING (role_id) WHERE role.code = 'zz_configures_a_prova'");
        }
    }
}
