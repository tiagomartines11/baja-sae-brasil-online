<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;

/**
 * Opening, checking and saving a config with the new editors (BAJAAPP-35).
 *
 * Read the comment of ConfigWorldTestCase first: it says what a config is
 * and what is in the made-up event.
 *
 * The rules, in the order these tests have them:
 *
 *   - a save changes what the admin changed and nothing else;
 *   - a config with a NEW error is not saved. One that had the error before
 *     may be saved: an old mistake must not stop somebody fixing another;
 *   - nobody erases what somebody else saved meanwhile, on whatever page;
 *   - every save leaves a line in the history: who, when, what, and why when
 *     the event is finished;
 *   - only who may configure the thing gets any of it.
 */
final class ConfigApiTest extends ConfigWorldTestCase
{
    protected const EVENT = '12CF';

    // --- Opening and saving --------------------------------------------------------

    public function testTheListHasWhatThisPersonMayConfigure(): void
    {
        $list = self::json($this->call('GET', '/api/app/configs?evt=' . self::EVENT, judge: $this->admin));

        $this->assertEqualsCanonicalizing(['NOR', 'ROL', 'LAP', 'BON'], array_column($list['provas'], 'id'));
        $this->assertEqualsCanonicalizing(['12CF_NOR', '12CF_LAP', '12CF_GER'], array_column($list['resultados'], 'id'));
        $this->assertSame(['create_prova' => true, 'edit_resultados' => true, 'edit_menu' => true], $list['may']);
        $this->assertFalse($list['event']['finished']);
    }

    /** The admin opens each config and presses "Salvar" at once: nothing is written, not even a line in the history. */
    public function testSavingWithoutChangingAnythingWritesNothing(): void
    {
        foreach ([['prova', 'NOR'], ['prova', 'LAP'], ['resultado', 'GER'], ['menu', '']] as [$kind, $id]) {
            $page = $this->open($kind, $id);
            $answer = $this->press('save', $page);
            $this->assertSame('unchanged', $answer['result'], "$kind $id");
            $this->assertSame($page['version'], $answer['page']['version']);
            $this->assertSame([], $answer['page']['history']);
        }
    }

    /**
     * NOR's points go from "100 for the best" to "200 for the best". The
     * points of every car are worked out again, and so are those of BON,
     * which depends on NOR's positions.
     */
    public function testASaveStoresTheConfigAndWorksThePointsOut(): void
    {
        $page = $this->open('prova', 'NOR');
        $this->assertEquals([1 => 100, 2 => 50, 3 => 33.33, 4 => 25], $this->world->points('NOR'));

        $answer = $this->press('save', $page, ['text' => str_replace('100 *', '200 *', $page['text'])]);

        $this->assertSame(['saved', true], [$answer['result'], $answer['recalculated']]);
        $this->assertEquals([1 => 200, 2 => 100, 3 => 66.67, 4 => 50], $this->world->points('NOR'));
        $this->assertFalse($this->world->isOutdated('NOR'));
        // Only that formula is another. Everything else has the same bytes.
        $this->assertEquals(json_decode($page['text']), json_decode(str_replace('200 *', '100 *', $this->storedText('NOR'))));
        [$line] = $answer['page']['history'];
        $this->assertSame(['salvar', $this->admin, null, false], [$line['action'], $line['username'], $line['reason'], $line['changed_elsewhere']]);
        $change = self::json($this->call('GET', self::address('prova', 'NOR', '/history') . "&line={$line['id']}", judge: $this->admin));
        $this->assertSame($page['text'], $change['before']['text']);
        $this->assertStringContainsString('200 *', $change['after']['text']);
    }

    /** PHP writes 2.0 as 2 and "{}" as "[]" when it is not careful. The editor passes the text on as it was typed. */
    public function testWhatTheEditorDoesNotKnowStaysAsItWas(): void
    {
        $this->world->addProva('ODD', 'Estranha', []);
        $odd = '{"meu_campo": {"a": 2.0, "b": {}, "c": [], "d": 1e3, "e": 12345678901234567890}, "inputs": [{"code": "A", "name": "Açaí 🙂", "type": "number", "novo": null}]}';
        $this->world->execute('UPDATE prova SET params = ? WHERE evento_id = ? AND prova_id = ?', [$odd, self::EVENT, 'ODD']);
        $before = $this->storedText('ODD');

        $page = $this->open('prova', 'ODD');
        $this->assertSame('saved', $this->press('save', $page, ['text' => str_replace('Açaí', 'Caju', $page['text'])])['result']);

        $this->assertSame(str_replace('Açaí', 'Caju', $before), $this->storedText('ODD'));
    }

    // --- Errors --------------------------------------------------------------------

    public static function newErrors(): array
    {
        return [
            'not JSON: a comma too many' => ['"min_max": {', '"min_max": {,', 'json', null],
            'a formula that cannot be read' => ['ROUND(100 * $Tmin', 'ROUND(100 * * $Tmin', 'formula', 'NORPTS'],
            'a position that cannot be read' => ['"min_max": {', '"posicoes": {"P": {"valor": "strtoupper($T)"}}, "min_max": {', 'formula', 'posicoes › P › valor'],
            'its tiebreak' => ['"min_max": {', '"posicoes": {"P": {"valor": "$T", "desempate": "$T $T"}}, "min_max": {', 'formula', 'posicoes › P › desempate'],
            'who takes part in a bracket' => ['"min_max": {', '"seeding": {"able": {"inputs": ["NOR"], "formula": "strtoupper($T)"}}, "min_max": {', 'formula', 'seeding › able'],
            'the order of a bracket' => ['"min_max": {', '"seeding": {"classification": [{"formula": "random"}, {"formula": "$T $T"}]}, "min_max": {', 'formula', 'seeding › classification › 1'],
            'a field called vars' => ['"code": "PEN"', '"code": "vars"', 'name', 'reservado'],
            'a min_max called formula' => ['"min_max": {', '"min_max": {"formula": "$T", ', 'name', 'reservado'],
            'two formulas that need each other' => ['"NORPTS": ', '"A": "$B + 1", "B": "$A + 1", "NORPTS": ', 'circle', 'A, B'],
            'the same code twice' => ['"code": "PEN"', '"code": "T"', 'field', 'campo T'],
        ];
    }

    /** @param ?string $says a word the message or the place must have, so the admin can find it */
    #[\PHPUnit\Framework\Attributes\DataProvider('newErrors')]
    public function testANewErrorIsNotSaved(string $right, string $wrong, string $code, ?string $says): void
    {
        $page = $this->open('prova', 'NOR');
        $text = str_replace($right, $wrong, $page['text']);
        $this->assertNotSame($page['text'], $text);
        $before = $this->storedText('NOR');

        $answer = $this->press('save', $page, ['text' => $text]);

        $this->assertSame('refused', $answer['result']);
        $blocking = array_values(array_filter($answer['problems'], static fn(array $problem): bool => $problem['blocks']));
        $this->assertContains($code, array_column($blocking, 'code'), (string) json_encode($answer['problems'], JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($blocking[0]['line'], 'the editor marks the line');
        if ($says !== null) {
            $this->assertStringContainsString($says, $blocking[0]['where'] . ' ' . $blocking[0]['message']);
        }
        $this->assertSame($before, $this->storedText('NOR'));
        $this->assertSame($answer['problems'], $this->press('check', $page, ['text' => $text])['problems'], '"Conferir" says the same');
    }

    /** The menu's links open web pages. Any other is refused, with its place; one inside a submenu too. */
    public function testALinkOfTheMenuIsAWebPage(): void
    {
        $page = $this->open('menu', '');
        $answer = $this->press('save', $page, ['text' => '[{"Bom": "https://exemplo.invalid"}, {"Ruim": "javascript:alert(1)"}, {"Área": {"Mapa": "mapa.php", "Pior": "data:text/html,php"}}]']);

        $this->assertSame('refused', $answer['result']);
        $blocking = array_values(array_filter($answer['problems'], static fn(array $problem): bool => $problem['blocks']));
        $this->assertSame(['menu', 'menu'], array_column($blocking, 'code'));
        $this->assertStringContainsString('Ruim', $blocking[0]['where']);
        $this->assertStringContainsString('Pior', $blocking[1]['where']);
        $this->assertSame($page['text'], $this->open('menu', '')['text']);
    }

    /** The stored config already has a wrong formula. The admin changes a name: saved, and the old error is still shown. */
    public function testAnOldErrorDoesNotStopASave(): void
    {
        $this->world->addProva('OLD', 'Antiga', ['inputs' => [['code' => 'A', 'name' => 'Peso', 'type' => 'number']], 'pontos' => ['P' => '$A * * 2']]);
        $page = $this->open('prova', 'OLD');
        $this->assertSame([['formula', false]], array_map(static fn(array $problem): array => [$problem['code'], $problem['blocks']], $page['problems']));

        $line = explode("\n", $page['text'])[$page['problems'][0]['line'] - 1];
        $this->assertStringContainsString('$A * * 2', $line, 'the line is that of the text on the screen');

        $answer = $this->press('save', $page, ['text' => str_replace('Peso', 'Massa', $page['text'])]);

        $this->assertSame('saved', $answer['result']);
        $this->assertSame(['formula'], array_column($answer['page']['problems'], 'code'));
    }

    /** A formula's name is what other formulas call it by, after a "$". So "T 1" is refused, and there is nothing to show of what it would change. */
    public function testAFormulaNeedsAUsableName(): void
    {
        $page = $this->open('prova', 'NOR');
        $answer = $this->press('check', $page, ['text' => str_replace('"min_max": {', '"min_max": {"T 1": "$T",', $page['text']), 'changes' => true]);

        $this->assertContains('name', array_column($answer['problems'], 'code'));
        $this->assertNull($answer['changes']);
    }

    /** The settings of the lap counting are in the same text, but have a page of their own that checks them. */
    public function testTheLapCountingSettingsAreNotEditedHere(): void
    {
        $page = $this->open('prova', 'LAP');
        $answer = $this->press('save', $page, ['text' => preg_replace('/^\{/', '{"contagem": {"min_lap_seconds": 5},', $page['text'])]);

        $this->assertSame('refused', $answer['result']);
        $this->assertContains('counting', array_column($answer['problems'], 'code'));
    }

    // --- Two people ------------------------------------------------------------------

    /** Two admins open NOR. The second one to save is told who was first, and gets the stored text to compare. */
    public function testTheSecondOfTwoAdminsIsTold(): void
    {
        $page = $this->open('prova', 'NOR');
        $this->press('save', $page, ['name' => 'Prova do primeiro']);

        $answer = $this->press('save', $page, ['name' => 'Prova do segundo']);

        $this->assertSame('conflict', $answer['result']);
        $this->assertSame([$this->admin, 'Prova do primeiro', false], [$answer['conflict']['by'], $answer['conflict']['stored']['name'], $answer['conflict']['deleted']]);
        $this->assertSame('Prova do primeiro', $this->open('prova', 'NOR')['name']);
        // After reading both, the admin saves over the version now stored.
        $again = $this->press('save', $page, ['name' => 'Prova do segundo', 'version' => $answer['conflict']['stored']['version']]);
        $this->assertSame('saved', $again['result']);
    }

    /**
     * An old page (juiz/prova.php) saves while the new editor is open. The old
     * page knows nothing of the new ones, so there is no name to show; but
     * the save is not erased, and the history says something else changed it.
     */
    public function testASaveOnAnOldPageIsNoticed(): void
    {
        $first = $this->press('save', $this->open('prova', 'NOR'), ['name' => 'Pelo editor'])['page'];
        $old = $this->openPage(self::EVENT, 'prova.php', $this->admin, ['id' => 'NOR']);
        $this->submitForm(self::EVENT, 'prova.php', $this->admin, ['id' => 'NOR'], [
            '_csrf' => $this->formTokenIn($old['body']), 'act' => 'Atualizar', 'nome' => 'Pela página antiga', 'params' => $first['text'],
        ]);

        $answer = $this->press('save', $first, ['name' => 'De novo pelo editor']);

        $this->assertSame(['conflict', null], [$answer['result'], $answer['conflict']['by']]);
        $this->assertSame('Pela página antiga', $answer['conflict']['stored']['name']);
        $now = $this->open('prova', 'NOR');
        $this->assertTrue($now['changed_elsewhere']);
        $lines = $this->press('save', $now, ['name' => 'De novo pelo editor'])['page']['history'];
        $this->assertSame([true, false], array_column($lines, 'changed_elsewhere'), 'before the newest line, not before the first');
    }

    /** The lap counting changes its settings inside the same text, without a line in the history. The editor may not put the old ones back. */
    public function testAChangeOfTheLapCountingIsNotErased(): void
    {
        $page = $this->open('prova', 'LAP');
        $this->world->execute("UPDATE prova SET params = JSON_SET(params, '$.contagem', JSON_OBJECT('voltas', 3)) WHERE evento_id = ? AND prova_id = 'LAP'", [self::EVENT]);

        $answer = $this->press('save', $page, ['name' => 'Enduro 4h']);

        $this->assertSame('conflict', $answer['result']);
        $this->assertStringContainsString('"voltas": 3', $this->storedText('LAP'));
        $this->assertSame([], $this->open('prova', 'LAP')['history']);
    }

    /** While the lap counting is writing, a save waits; after ten seconds it gives up and says so. */
    public function testASaveWhileTheLapCountingHoldsTheProva(): void
    {
        $page = $this->open('prova', 'LAP');
        $name = 'contagem_' . self::EVENT . '_LAP';
        $this->assertEquals(1, $this->world->one('SELECT GET_LOCK(?, 0)', [$name]), 'another connection holds it');
        try {
            $answer = $this->call('POST', self::address('prova', 'LAP'), ['action' => 'save', 'name' => 'Outro', 'provas' => [], 'text' => $page['text'], 'version' => $page['version']], $this->admin);
        } finally {
            $this->world->one('SELECT RELEASE_LOCK(?)', [$name]);
        }
        $this->assertSame(503, $answer->status);
        $this->assertStringContainsString('Nada foi salvo', $answer->body['error']);
    }

    // --- A finished event --------------------------------------------------------------

    /** All of it can be read and checked. Nothing is stored, also for an older app, which sends why. */
    public function testAFinishedEventIsReadAndNotChanged(): void
    {
        $this->finishTheEvent();
        $page = $this->open('resultado', 'GER');
        $this->assertTrue($page['event']['finished']);
        $this->assertSame('checked', $this->press('check', $page, ['name' => 'Resultado final'])['result']);

        $sent = ['name' => 'Resultado final', 'provas' => $page['provas'], 'text' => $page['text']];
        $address = self::address('resultado', 'GER');
        $new = '/api/app/config/resultado/new?evt=' . self::EVENT;
        foreach ([
            [$address, $sent + ['action' => 'save', 'version' => $page['version']]],
            [$address, $sent + ['action' => 'save', 'version' => $page['version'], 'reason' => 'O nome estava errado']],
            [$address, $sent + ['action' => 'keep_backup', 'backup' => 'Meu']],
            [$new, $sent + ['action' => 'create', 'id' => 'NEW']],
            [$new, $sent + ['action' => 'create', 'id' => 'NEW', 'reason' => 'Faltou']],
        ] as [$path, $body]) {
            $answer = $this->call('POST', $path, $body, $this->admin);
            $this->assertSame([409, 'event_finished'], [$answer->status, $answer->body['code']]);
            $this->assertStringContainsString('Este evento terminou', $answer->body['error']);
        }
        $this->assertSame($page, $this->open('resultado', 'GER'));
    }

    // --- Backups ------------------------------------------------------------------------

    /** The version before each save is kept, five of them, where the old pages keep theirs. The admin can name others. */
    public function testBackups(): void
    {
        $page = $this->open('prova', 'NOR');
        $first = $page['text'];
        for ($points = 101; $points <= 107; $points++) {
            $page = $this->press('save', $page, ['text' => str_replace('100 *', "$points *", $first)])['page'];
        }
        $this->assertSame(['-1', '-2', '-3', '-4', '-5'], array_column($page['backups'], 'name'));
        $this->assertStringContainsString('106 *', $page['backups'][0]['text']);
        $this->assertStringContainsString('102 *', $page['backups'][4]['text']);

        $kept = $this->press('keep_backup', $page, ['backup' => 'antes da etapa', 'text' => $first]);
        $this->assertSame($page['version'], $kept['page']['version'], 'the config itself did not change');
        $named = array_column($kept['page']['backups'], 'text', 'name');
        $this->assertSame($first, $named['antes da etapa']);

        $back = $this->press('save', $kept['page'], ['text' => $first, 'restored' => 'antes da etapa']);
        $this->assertSame(['restaurar', 'antes da etapa'], [$back['page']['history'][0]['action'], $back['page']['history'][0]['origin']]);
        $gone = $this->press('remove_backup', $back['page'], ['backup' => 'antes da etapa']);
        $this->assertNotContains('antes da etapa', array_column($gone['page']['backups'], 'name'));

        // The old page lists the same ones.
        $old = $this->openPage(self::EVENT, 'prova.php', $this->admin, ['id' => 'NOR']);
        $this->assertStringContainsString('-5', $old['body']);
    }

    // --- New ones ------------------------------------------------------------------------

    public function testCreatingAndCopying(): void
    {
        $new = fn(string $kind, array $body): array => self::json($this->call('POST', "/api/app/config/$kind/new?evt=" . self::EVENT, $body + ['action' => 'create', 'provas' => []], $this->admin));
        $source = $this->open('prova', 'NOR');

        $copy = $new('prova', ['id' => 'NO2', 'name' => 'Cópia', 'text' => $source['text'], 'copied_from' => ['event' => self::EVENT, 'id' => 'NOR']]);
        $this->assertSame('saved', $copy['result']);
        $this->assertSame($source['text'], $copy['page']['text']);
        $this->assertSame(['copiar', self::EVENT . '_NOR'], [$copy['page']['history'][0]['action'], $copy['page']['history'][0]['origin']]);

        $page = $new('resultado', ['id' => 'NO2', 'name' => 'Página nova', 'provas' => ['NO2'], 'text' => '{"colunas": [{"header": "Pontos", "val": "$NORPTS"}]}']);
        $this->assertSame(['saved', '12CF_NO2', 'criar'], [$page['result'], $page['page']['id'], $page['page']['history'][0]['action']]);

        $this->assertSame('exists', $new('prova', ['id' => 'NOR', 'name' => 'De novo', 'text' => '{}'])['result']);
        $this->assertSame('refused', $new('prova', ['id' => 'BAD', 'name' => 'Errada', 'text' => '{"pontos": {"A": "$B", "B": "$A"}}'])['result']);
        $this->assertArrayHasKey('id', $new('prova', ['id' => 'é', 'name' => 'x', 'text' => '{}'])['fields']);
        $this->assertArrayHasKey('name', $new('prova', ['id' => 'NO3', 'name' => ' ', 'text' => '{}'])['fields']);
        $this->assertArrayHasKey('name', $new('prova', ['id' => 'NO3', 'name' => 'Peso 🙂', 'text' => '{}'])['fields'], 'the old column cannot store it');
    }

    // --- Who ------------------------------------------------------------------------------

    /** A judge scores NOR but configures nothing. Every address says no, whatever is asked. */
    public function testAJudgeGetsNothing(): void
    {
        $body = ['action' => 'save', 'name' => 'x', 'provas' => [], 'text' => '{}', 'version' => '0123456789abcdef'];
        $new = ['action' => 'create', 'id' => 'NEW', 'name' => 'x', 'provas' => [], 'text' => '{}'];
        foreach ([['prova', 'NOR'], ['resultado', 'GER'], ['menu', '']] as [$kind, $id]) {
            $this->assertSame(403, $this->call('GET', self::address($kind, $id))->status);
            $this->assertSame(403, $this->call('GET', self::address($kind, $id, '/history') . '&line=1')->status);
            $this->assertSame(403, $this->call('POST', self::address($kind, $id), $body)->status);
        }
        $this->assertSame(403, $this->call('POST', '/api/app/config/prova/new?evt=' . self::EVENT, $new)->status);
        $this->assertSame(403, $this->call('POST', '/api/app/config/resultado/new?evt=' . self::EVENT, $new)->status);
        $this->assertSame(403, $this->call('GET', '/api/app/configs?evt=' . self::EVENT)->status);
        $this->assertFalse(self::json($this->call('GET', '/api/app/home?evt=' . self::EVENT))['can_configure']);
        $this->assertTrue(self::json($this->call('GET', '/api/app/home?evt=' . self::EVENT, judge: $this->admin))['can_configure']);
    }

    /** The admin of this event is nobody in another one: neither its configs, nor a copy of them, nor its pages through this event's address. */
    public function testAnotherEvent(): void
    {
        $this->assertSame(403, $this->call('GET', '/api/app/config/prova?evt=26BR&p=AVF', judge: $this->admin)->status);
        $this->assertSame(403, $this->call('GET', '/api/app/configs?evt=26BR', judge: $this->admin)->status);
        $this->assertSame(404, $this->call('GET', '/api/app/config/resultado?evt=' . self::EVENT . '&r=26BR_GER', judge: $this->admin)->status);
        $copy = ['action' => 'create', 'id' => 'NEW', 'name' => 'x', 'provas' => [], 'text' => '{}', 'copied_from' => ['event' => '26BR', 'id' => 'AVF']];
        $this->assertSame(403, $this->call('POST', '/api/app/config/prova/new?evt=' . self::EVENT, $copy, $this->admin)->status);
        $this->assertSame(404, $this->call('GET', self::address('prova', 'NOR', '/history') . '&line=999999999', judge: $this->admin)->status);
    }
}
