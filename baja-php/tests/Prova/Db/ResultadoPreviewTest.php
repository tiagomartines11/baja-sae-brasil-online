<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Model\EventoQuery;
use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;

/**
 * What the resultado editor shows beside the config (BAJAAPP-35): the table
 * as the site would draw it, the names a formula can use, and who uses each
 * column.
 *
 * Read the comment of ConfigWorldTestCase first: it says what a config is
 * and what is in the made-up event. A resultado is a results page. Its
 * config is a list of COLUMNS. Each has a title ("header") and a formula
 * ("val"), and the page ranks the cars by one of them ("pos").
 *
 * Three promises matter most:
 *
 *   - the table shown before a save is the one the site shows after it;
 *   - what the site hides from the public (a "spoiler") is hidden here too;
 *   - nothing is stored, and no award is ever changed.
 */
final class ResultadoPreviewTest extends ConfigWorldTestCase
{
    protected const EVENT = '12RP';
    private const NEW_RESULTADO = '/api/app/config/resultado/new?evt=' . self::EVENT;

    private static function config(array $columns, array $more = []): string
    {
        return (string) json_encode(['colunas' => $columns] + $more, JSON_UNESCAPED_UNICODE);
    }

    /** The table while somebody types. */
    private function preview(string $text, ?array $provas = null, string $id = 'NOR'): ?array
    {
        $page = $this->open('resultado', $id);
        return $this->press('check', $page, ['text' => $text, 'preview' => (object) []] + ($provas === null ? [] : ['provas' => $provas]))['preview'];
    }

    /** The event is read again by the next request, as in production, where each one starts with nothing. */
    private function hideSpoilers(int $isHidden): void
    {
        $this->world->execute('UPDATE evento SET spoilers = ? WHERE evento_id = ?', [$isHidden, self::EVENT]);
        \Baja\Model\Map\EventoTableMap::clearInstancePool();
    }

    /** What the public results API answers now. */
    private function published(string $id): array
    {
        $answer = ResultadoEndpoint::forEvento(EventoQuery::create()->findPk(self::EVENT), ['id' => self::EVENT . '_' . $id, 'display' => '1']);
        return json_decode((string) json_encode($answer->body), true);
    }

    // --- The table --------------------------------------------------------------------------

    /** Columns of every kind, one of them hidden from the public while the event runs. */
    private static function everyKind(): string
    {
        return self::config([
            ['header' => 'Pos', 'val' => 'Pos'], ['header' => 'Nº', 'val' => 'EquipeNum'], ['header' => 'Equipe', 'val' => 'Equipe'],
            ['header' => 'Tempo', 'val' => ['$T', '$T + 1'], 'highlight' => '$T'],
            ['header' => 'Pontos', 'val' => 'ROUND($NORPTS, 2)', 'val_spoilers' => "'?'"],
            ['header' => 'Dobro', 'val' => "'<b>' . (2 * \$Pontos) . '</b>'", 'val_spoilers' => "'?'"],
        ], ['pos' => 'Pontos', 'tiebreak' => '$T']);
    }

    public static function spoilers(): array
    {
        return ['nothing is hidden' => [0], 'the event hides spoilers' => [1]];
    }

    /** The admin sees the table, saves, and the site shows the same one. */
    #[\PHPUnit\Framework\Attributes\DataProvider('spoilers')]
    public function testTheTableIsTheOneTheSiteShowsAfterASave(int $spoilers): void
    {
        $this->hideSpoilers($spoilers);
        $page = $this->open('resultado', 'NOR');
        $before = $this->published('NOR');

        $table = $this->press('check', $page, ['text' => self::everyKind(), 'preview' => (object) []])['preview']['table'];
        $this->assertSame($before, $this->published('NOR'), 'the preview stores nothing');
        $this->assertSame('saved', $this->press('save', $page, ['text' => self::everyKind()])['result']);

        $after = $this->published('NOR');
        // Where the judges are with the prova: the editor does not show it.
        $this->assertEquals(['prova_state' => null] + $after, $table);
        $this->assertCount(4, $table['rows']);
        $this->assertSame($spoilers === 1 ? '?' : 100, $table['rows'][0]['cells'][4]['display']);
        $this->assertSame($spoilers === 1 ? null : 1, $table['rows'][0]['position'], 'the order would give away what is hidden');
    }

    /** Whoever the config lets past the spoilers sees the values, as on the judges' page. */
    public function testWhoIsLetPastTheSpoilers(): void
    {
        $this->hideSpoilers(1);
        $this->assertNull($this->preview(self::everyKind())['table']['rows'][0]['position'], 'somebody the config does not name');
        $config = json_decode(self::everyKind(), true);

        $table = $this->preview((string) json_encode($config + ['authorized_users' => [$this->admin]]))['table'];

        $this->assertSame([1, false], [$table['rows'][0]['position'], $table['spoilers_active']]);
        $this->assertEquals(100, $table['rows'][0]['cells'][4]['display']);
    }

    /**
     * Two provas give each car a name in common, T. The site reads the provas
     * in the order of their codes, whatever the order they were ticked in, so
     * the last code counts.
     */
    public function testTwoProvasWithTheSameName(): void
    {
        $this->world->addProva('ZZZ', 'Outra', ['inputs' => [['code' => 'T', 'name' => 'Outro tempo', 'type' => 'number']]]);
        $this->world->putScore('ZZZ', 1, ['T' => 77]);
        $text = self::config([['header' => 'Tempo', 'val' => '$T']], ['pos' => 'Tempo']);
        $page = $this->open('resultado', 'NOR');

        $preview = $this->press('check', $page, ['text' => $text, 'provas' => ['ZZZ', 'NOR'], 'preview' => (object) []])['preview'];
        $this->press('save', $page, ['text' => $text, 'provas' => ['ZZZ', 'NOR']]);

        $this->assertEquals($this->published('NOR')['rows'], $preview['table']['rows']);
        $this->assertSame(77, $preview['table']['rows'][0]['cells'][0]['raw']);
        $name = array_column($preview['names'], null, 'name')['T'];
        $this->assertSame([['NOR', 'ZZZ'], 'Outro tempo'], [$name['provas'], $name['help']]);
    }

    /** Half-written texts have less to show, and are never a server error. */
    public function testAHalfWrittenConfig(): void
    {
        $cannotBeRead = [
            '{"colunas": [', '[]', '""', '{}', '{"colunas": 3}', '{"colunas": [3]}', '{"colunas": [], "type": "tournament"}',
            '{"colunas": [], "filter": {"a": 1}}', '{"colunas": [], "pos": {"a": 1}}', '{"colunas": [], "pos_order": []}', '{"colunas": [{"header": {"a": 1}, "val": "1"}]}',
        ];
        foreach ($cannotBeRead as $text) {
            $this->assertNull($this->preview($text), $text);
        }
        $this->assertSame([], $this->preview('{"colunas": []}')['table']['columns']);
        $problems = $this->press('check', $this->open('resultado', 'NOR'), ['text' => '{"colunas": [], "filter": {"a": 1}}'])['problems'];
        $this->assertSame([[['filter']], true], [$problems[0]['paths'], $problems[0]['blocks']], 'said on its line');
        $broken = $this->preview(self::config([['header' => 'A', 'val' => '$T +'], ['header' => 'B', 'val' => '$T']]))['table'];
        $this->assertSame([null, 10], array_column($broken['rows'][0]['cells'], 'raw'));
    }

    /** What somebody types never runs in the old engine, which could do anything. touch() makes a file. */
    public function testWhatIsBeingTypedNeverRunsInTheOldEngine(): void
    {
        $before = getenv('FORMULA_ENGINE');
        putenv('FORMULA_ENGINE=eval');
        try {
            $file = sys_get_temp_dir() . '/zz-resultado-' . getmypid();
            $this->assertNotNull($this->preview(self::config([['header' => 'A', 'val' => "touch('$file')"]], ['tiebreak' => "touch('$file')"])));
            $this->assertFileDoesNotExist($file);
        } finally {
            putenv($before === false ? 'FORMULA_ENGINE' : "FORMULA_ENGINE=$before");
        }
    }

    // --- Names, and who uses a column ----------------------------------------------------------

    /** Names say where they come from, and never what a car has: that could be a result still hidden. */
    public function testTheNamesAFormulaCanUse(): void
    {
        $preview = $this->preview(self::config([['header' => 'A', 'val' => '$T'], ['header' => 'B', 'val' => '$A']], ['tiebreak' => '$B']));

        $names = array_column($preview['names'], null, 'name');
        $this->assertSame(['name' => 'T', 'help' => 'Tempo [s]', 'provas' => ['NOR']], $names['T']);
        $this->assertSame([], $names['NUM']['provas']);
        $this->assertArrayHasKey('NORPTS', $names);
        $this->assertSame([
            ['path' => ['colunas', '0'], 'columns' => []],
            ['path' => ['colunas', '1'], 'columns' => ['A']],
            ['path' => ['tiebreak'], 'columns' => ['A', 'B']],
        ], $preview['formulas'], 'a column only reads those to its left');

        // Nothing written yet: the list is already there, and does not jump in at the first letter.
        $empty = $this->preview(self::config([['header' => 'A', 'val' => 'Pos'], ['header' => 'B', 'repetir' => 2, 'val' => '']]));
        $this->assertSame($preview['formulas'], $empty['formulas']);
    }

    /**
     * "filter" leaves out of the table the cars without a certain value. The
     * site looks for that value after reading each prova, and only among
     * what the prova WORKED OUT, never among what a judge typed. So $PRES,
     * which is typed, would empty the table. The editor offers only the names
     * that work.
     */
    public function testTheNamesTheFilterCanUse(): void
    {
        $columns = [['header' => 'Carro', 'val' => '$NUM'], ['header' => 'Pontos', 'val' => '$NORPTS']];
        $rows = fn(string $filter, array $provas): int => count($this->preview(self::config($columns, ['filter' => $filter]), $provas)['table']['rows']);

        $offered = $this->preview(self::config($columns), ['NOR'])['filters'];
        $this->assertContains('NORPTS', $offered);
        $this->assertNotContains('PRES', $offered);
        $this->assertNotContains('NUM', $offered);
        $this->assertSame([4, 0], [$rows('NORPTS', ['NOR']), $rows('PRES', ['NOR'])], 'the points work, a typed answer does not');

        // BON is read before NOR, in the order of their codes, however they are listed.
        $this->assertEqualsCanonicalizing(['BONPTS', 'P_NOR'], $this->preview(self::config($columns), ['NOR', 'BON'])['filters']);
        $this->assertSame([], $this->preview(self::config($columns), [])['filters']);
    }

    /** Before a column gets another title, the editor says who still asks for the old one. */
    public function testWhoUsesAColumn(): void
    {
        $uses = $this->preview(self::config([
            ['header' => 'T', 'val' => '$T'],
            ['header' => 'Soma', 'val' => '$T + $T'],
            ['header' => 'Vezes', 'repetir' => 3, 'val' => '$T * {n}'],
        ], ['pos' => 'Soma', 'tiebreak' => '$T']))['uses'];

        $this->assertSame([
            ['path' => ['colunas', '1', 'val'], 'names' => ['T']],
            ['path' => ['colunas', '2', 'val'], 'names' => ['T']],
            ['path' => ['tiebreak'], 'names' => ['T']],
        ], $uses[0]['formulas'], 'its own formula reads the prova; the repeated column counts once');
        $this->assertSame([false, true, false], array_column($uses, 'ranking'));
    }

    // --- A repeated column -----------------------------------------------------------------------

    /** The problems of a column written once and shown as three lines. */
    private function repeated(string $formula): array
    {
        $page = $this->open('resultado', 'NOR');
        $problems = $this->press('check', $page, ['text' => self::config([['header' => 'V', 'repetir' => 3, 'val' => $formula]], ['pos' => 'V'])])['problems'];
        return array_values(array_filter($problems, static fn(array $problem): bool => $problem['paths'] === [['colunas', '0', 'val']] && in_array($problem['code'], ['formula', 'variable'], true)));
    }

    /** One mistake is one problem, marked in the text as the admin wrote it, after an é and an emoji too. */
    public function testAMistakeInARepeatedColumnIsSaidOnce(): void
    {
        $formula = "'é 🏁{n}' . \$T{n}X";
        $problems = $this->repeated($formula);

        $this->assertCount(1, $problems);
        $units = mb_convert_encoding($formula, 'UTF-16LE', 'UTF-8');
        $mark = $problems[0]['marks'][0];
        $this->assertSame('$T{n}X', mb_convert_encoding(substr($units, 2 * $mark['start'], 2 * $mark['length']), 'UTF-8', 'UTF-16LE'));

        $syntax = $this->repeated('$T + * {n}');
        $this->assertSame([1, [['start' => 5, 'length' => 1]]], [count($syntax), $syntax[0]['marks']]);
        $this->assertStringNotContainsString('caractere', $syntax[0]['message']);
    }

    // --- Awards ------------------------------------------------------------------------------------

    private function addAward(string $id, string $name, bool $isPublished, array $categories): void
    {
        $this->world->execute('INSERT INTO premiacao (premiacao_id, evento_id, nome, status, categorias) VALUES (?, ?, ?, ?, ?)', [
            self::EVENT . $id, self::EVENT, $name, (int) $isPublished, json_encode(['categorias' => $categories]),
        ]);
    }

    /**
     * An award names the columns it shows by their title ("mostrar"). With
     * another title the award would show empty cells, and no error at all. So
     * the editor says which awards need somebody's hand. It never changes one.
     */
    public function testAwardsThatLoseAColumnOrFollowAnotherRanking(): void
    {
        $page = self::EVENT . '_NOR';
        $this->addAward('_A', 'Troféus', true, [
            ['titulo' => 'Campeão', 'modo' => 'result_top', 'resultado_id' => $page, 'mostrar' => ['#', 'Equipe', 'Pontos']],
            ['titulo' => 'Mais pontos', 'modo' => 'column_top', 'resultado_id' => $page, 'sort_header' => 'Pontos', 'mostrar' => ['Equipe']],
            ['titulo' => 'Outra página', 'resultado_id' => self::EVENT . '_GER', 'mostrar' => ['Pontos']],
            ['titulo' => 'À mão', 'modo' => 'manual', 'resultado_id' => $page, 'mostrar' => ['Pontos']],
        ]);
        $stored = $this->world->one('SELECT categorias FROM premiacao WHERE premiacao_id = ?', [self::EVENT . '_A']);
        $opened = $this->open('resultado', 'NOR');

        $this->assertSame([['name' => 'Troféus', 'categories' => [
            ['title' => 'Campeão', 'headers' => ['Pontos'], 'ranking' => true],
            ['title' => 'Mais pontos', 'headers' => ['Pontos'], 'ranking' => false],
        ]]], $opened['preview']['awards']);

        $changes = fn(callable $edit): array => $this->press('check', $opened, ['text' => $edit($opened['text']), 'changes' => true])['changes']['awards'];
        $this->assertSame([], $changes(static fn(string $text): string => $text));
        $renamed = static fn(string $text): string => str_replace('"Pontos"', '"Total"', $text);
        $this->assertSame([['name' => 'Troféus', 'lost' => ['Pontos'], 'categories' => 2, 'reranked' => 0]], $changes($renamed), 'the ranking follows the new title');
        $lowest = static fn(string $text): string => preg_replace('/^\{/', '{"pos_order": "asc",', $text);
        $this->assertSame([['name' => 'Troféus', 'lost' => [], 'categories' => 0, 'reranked' => 1]], $changes($lowest));

        $this->assertSame('saved', $this->press('save', $opened, ['text' => $renamed($opened['text'])])['result']);
        $this->assertSame($stored, $this->world->one('SELECT categorias FROM premiacao WHERE premiacao_id = ?', [self::EVENT . '_A']), 'no award is changed');
    }

    /** An award not published yet is for whoever manages the awards. Another person only learns that there is one. */
    public function testAnAwardThatIsNotPublishedKeepsItsName(): void
    {
        $this->addAward('_B', 'Segredo', false, [['titulo' => 'Surpresa', 'resultado_id' => self::EVENT . '_NOR', 'mostrar' => ['Pontos']]]);
        $this->assertSame('Segredo', $this->open('resultado', 'NOR')['preview']['awards'][0]['name']);

        // This person edits the resultados, and nothing else.
        $this->withARoleOf('resultado.edit', function (): void {
            $answer = $this->call('GET', self::address('resultado', 'NOR'), judge: $this->world->judge);
            $this->assertSame(200, $answer->status);
            $this->assertSame([['name' => null, 'categories' => [['title' => null, 'headers' => ['Pontos'], 'ranking' => true]]]], self::json($answer)['preview']['awards']);
            $this->assertStringNotContainsString('Segredo', (string) json_encode($answer->body));
            $this->assertStringNotContainsString('Surpresa', (string) json_encode($answer->body));
            $this->assertSame(403, $this->call('GET', '/api/app/config/resultado?evt=26BR&r=26BR_GER', judge: $this->world->judge)->status, 'another event');
        });
    }

    private function withARoleOf(string $permission, callable $work): void
    {
        $forget = static fn() => \Baja\Rbac\Authorization::useServices(\Baja\Rbac\RbacServices::create(\Propel\Runtime\Propel::getWriteConnection('resultados'), new \Baja\Rbac\SystemClock()));
        $this->world->execute("INSERT INTO role (code, name, is_system, allowed_scope_types) VALUES ('zz_one_permission', 'Teste', 0, 'evento')");
        try {
            $this->world->execute("INSERT INTO role_permission (role_id, permission) SELECT role_id, ? FROM role WHERE code = 'zz_one_permission'", [$permission]);
            $this->world->execute(
                "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at) SELECT u.user_id, r.role_id, 'evento', ?, NOW() FROM user u JOIN role r ON r.code = 'zz_one_permission' WHERE u.username = ?",
                [self::EVENT, $this->world->judge]
            );
            $forget();
            $work();
        } finally {
            \Baja\Rbac\Authorization::useServices(null);
            $this->world->execute("DELETE user_role FROM user_role JOIN role USING (role_id) WHERE role.code = 'zz_one_permission'");
            $this->world->execute("DELETE role, role_permission FROM role LEFT JOIN role_permission USING (role_id) WHERE role.code = 'zz_one_permission'");
        }
    }

    // --- One that is being created, and who may see it --------------------------------------------------

    /** It has no code yet, and already shows its table. */
    public function testAResultadoThatDoesNotExistYet(): void
    {
        $body = self::json($this->call('POST', self::NEW_RESULTADO, [
            'action' => 'check', 'id' => null, 'name' => '', 'provas' => ['NOR'], 'text' => self::everyKind(), 'preview' => (object) [],
        ], $this->admin));

        $this->assertCount(4, $body['preview']['table']['rows']);
        $this->assertSame([], $body['preview']['awards']);
    }

    /** A judge of the prova may type its scores, and sees nothing of this. */
    public function testWhoMayNotEditResultadosSeesNothing(): void
    {
        $ask = fn(string $address): int => $this->call('POST', $address, [
            'action' => 'check', 'id' => null, 'name' => 'X', 'provas' => ['NOR'], 'text' => self::everyKind(), 'preview' => (object) [],
        ], $this->world->judge)->status;

        $this->assertSame([403, 403], [$ask(self::address('resultado', 'NOR')), $ask(self::NEW_RESULTADO)]);
    }

    /** The menu has nothing to show next to it yet. */
    public function testTheMenuHasNoPreview(): void
    {
        $this->assertNull($this->open('menu', '')['preview']);
    }
}
