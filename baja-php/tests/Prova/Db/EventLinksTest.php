<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db;

use Baja\Api\Resultados\EventoEndpoint;
use Baja\EventLinks\Link;
use Baja\EventLinks\LinkStore;
use Baja\EventLinks\Section;
use Baja\Tests\Prova\Db\Support\ConfigWorldTestCase;

/**
 * Editing the links of an event's page, with the real database.
 *
 * BACKGROUND
 *
 * An organiser opens a screen with the event's links, changes what they want and
 * presses "Salvar". The app then sends the WHOLE list, with the "version" it was
 * opened with. If somebody else saved in between, the version is another one, and
 * the save is refused: otherwise the second person would erase what the first one
 * did without either of them noticing.
 *
 * $this->admin manages the made-up event 13LK (ConfigWorldTestCase makes it).
 * 13L2 is another event, of Fórmula, which $this->admin has nothing to do with.
 */
final class EventLinksTest extends ConfigWorldTestCase
{
    protected const EVENT = '13LK';
    private const OTHER_EVENT = '13L2';
    private const ADDRESS = '/api/app/event/links?evt=' . self::EVENT;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world->execute('DELETE FROM evento WHERE evento_id = ?', [self::OTHER_EVENT]);
        $this->world->execute("INSERT INTO evento (evento_id, nome, titulo, ano, programa_id) SELECT ?, nome, 'Outro evento', ano, 'FORMULA' FROM evento WHERE evento_id = ?", [self::OTHER_EVENT, self::EVENT]);
    }

    protected function tearDown(): void
    {
        if (isset($this->world)) {
            $this->world->execute('DELETE FROM evento WHERE evento_id = ?', [self::OTHER_EVENT]);
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> a link as the app sends it */
    private static function link(string $section, string $name, bool $visible = true, ?string $address = null): array
    {
        return ['section' => $section, 'name' => $name, 'address' => $address ?? 'https://example.org/' . rawurlencode($name), 'visible' => $visible];
    }

    /** @return array<string, mixed> the screen as it opens */
    private function openLinks(): array
    {
        $answer = $this->call('GET', self::ADDRESS, judge: $this->admin);
        $this->assertSame(200, $answer->status);
        return self::json($answer);
    }

    /** @param list<array<string, mixed>> $links */
    private function save(array $links, string $version): array
    {
        $answer = $this->call('POST', self::ADDRESS, ['links' => $links, 'version' => $version], $this->admin);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        return self::json($answer);
    }

    /** @return list<string> the names the public API gives */
    private function publicNames(string $event = self::EVENT): array
    {
        $body = EventoEndpoint::handle(['evt' => $event])->body;
        return array_column($body['links'], 'name');
    }

    // --- Saving --------------------------------------------------------------------

    public function testASaveIsStoredShownToThePublicAndWrittenInTheHistory(): void
    {
        $page = $this->openLinks();
        $this->assertSame([[], null, []], [$page['links'], $page['copied_from'], $page['history']]);

        $answer = $this->save([self::link('maps', 'Mapa'), self::link('regulation', 'Regulamento'), self::link('maps', 'Rascunho', visible: false)], $page['version']);

        $this->assertSame('saved', $answer['result']);
        $this->assertSame(['Regulamento', 'Mapa', 'Rascunho'], array_column($answer['page']['links'], 'name'), 'in the order of the page');
        $this->assertSame(['Regulamento', 'Mapa'], $this->publicNames());
        $this->assertSame($answer['page'], $this->openLinks());
        [$line] = $answer['page']['history'];
        $this->assertSame(['salvar', $this->admin, null], [$line['action'], $line['username'], $line['origin']]);

        // The second save: the line of the history has both lists.
        $this->save([self::link('regulation', 'Regulamento')], $answer['page']['version']);
        $newest = $this->openLinks()['history'][0]['id'];
        $change = self::json($this->call('GET', '/api/app/event/links/history?evt=' . self::EVENT . "&line=$newest", judge: $this->admin));
        $this->assertSame(['Regulamento', 'Mapa', 'Rascunho'], array_column($change['before']['links'], 'name'));
        $this->assertSame(['Regulamento'], array_column($change['after']['links'], 'name'));
    }

    public function testSavingWithoutChangingAnythingWritesNothing(): void
    {
        $page = $this->save([self::link('maps', 'Mapa')], $this->openLinks()['version'])['page'];

        $answer = $this->save($page['links'], $page['version']);

        $this->assertSame('unchanged', $answer['result']);
        $this->assertCount(1, $answer['page']['history']);
    }

    /** The name is text. It goes out as it was typed, and the pages show it as text. */
    public function testANameWithHtmlAndAnEmojiStaysAsItWasTyped(): void
    {
        $name = '<script>alert(1)</script> & 🏁';

        $this->save([self::link('other', "  $name ", address: ' https://example.org/a ')], $this->openLinks()['version']);

        $this->assertSame([$name], $this->publicNames());
        $this->assertSame('https://example.org/a', $this->openLinks()['links'][0]['address'], 'spaces around it are not kept');
    }

    public function testAWrongLinkIsRefusedAndNothingIsStored(): void
    {
        $answer = $this->save([
            self::link('maps', 'Mapa'),
            self::link('maps', '', address: 'javascript:alert(1)'),
            self::link('maps', 'Sem segurança', address: 'http://example.org/'),
        ], $this->openLinks()['version']);

        $this->assertSame('refused', $answer['result']);
        $this->assertSame([[1, 'name'], [1, 'address'], [2, 'address']], array_map(static fn(array $problem): array => [$problem['link'], $problem['field']], $answer['problems']));
        $this->assertSame([], $this->openLinks()['links']);
    }

    // --- Two people ------------------------------------------------------------------

    public function testWhoSavesSecondIsToldAndErasesNothing(): void
    {
        $version = $this->openLinks()['version'];
        $this->save([self::link('maps', 'Mapa de Ana')], $version);

        $answer = $this->save([self::link('maps', 'Mapa de Bia')], $version);

        $this->assertSame(['conflict', $this->admin], [$answer['result'], $answer['conflict']['by']]);
        $this->assertSame(['Mapa de Ana'], array_column($answer['conflict']['stored']['links'], 'name'));
        $this->assertSame(['Mapa de Ana'], $this->publicNames());

        // Having seen what the other one did, they may still save theirs.
        $this->assertSame('saved', $this->save([self::link('maps', 'Mapa de Bia')], $answer['conflict']['stored']['version'])['result']);
    }

    // --- An event made from another one --------------------------------------------------

    public function testLinksOfAClonedEventWaitForSomebodyToCheckThem(): void
    {
        LinkStore::import(self::OTHER_EVENT, [new Link(Section::Regulation, 'Regulamento', 'https://example.org/r'), new Link(Section::Maps, 'Mapa', 'https://example.org/m', false)], 'teste');
        LinkStore::copy(self::OTHER_EVENT, self::EVENT, 'quem clonou');

        $page = $this->openLinks();
        $this->assertSame([self::OTHER_EVENT, 2], [$page['copied_from'], count($page['links'])]);
        $this->assertSame([], $this->publicNames(), 'the public sees none yet');
        $this->assertSame(['copiar', 'quem clonou', self::OTHER_EVENT], [$page['history'][0]['action'], $page['history'][0]['username'], $page['history'][0]['origin']]);

        // "Já conferi" saves them as they are.
        $answer = $this->save($page['links'], $page['version']);

        $this->assertSame(['saved', null, 'conferir'], [$answer['result'], $answer['page']['copied_from'], $answer['page']['history'][0]['action']]);
        $this->assertSame(['Regulamento'], $this->publicNames(), 'a hidden one stays hidden');
    }

    public function testCloningAnEventWithoutLinksLeavesNoTrace(): void
    {
        LinkStore::copy(self::OTHER_EVENT, self::EVENT, 'quem clonou');

        $this->assertSame([[], null, []], [$this->openLinks()['links'], $this->openLinks()['copied_from'], $this->openLinks()['history']]);
    }

    // --- Importing from the menus -----------------------------------------------------------

    /** The script may be run again by mistake, also after somebody deleted what it had brought. */
    public function testASecondImportChangesNothing(): void
    {
        $almanac = [new Link(Section::Almanac, 'Almanaque', 'https://example.org/a')];

        $this->assertTrue(LinkStore::import(self::EVENT, $almanac, 'importação'));
        $this->assertSame(['Almanaque'], $this->publicNames(), 'public already: they were in the menu');
        $this->assertFalse(LinkStore::import(self::EVENT, $almanac, 'importação'));
        $this->assertCount(1, $this->openLinks()['links']);

        $this->save([], $this->openLinks()['version']);
        $this->assertFalse(LinkStore::import(self::EVENT, $almanac, 'importação'));
        $this->assertSame([], $this->openLinks()['links']);
    }

    // --- Who may ------------------------------------------------------------------------------

    /** Managing one event gives nothing in another one, and a judge manages none. */
    public function testOnlyWhoManagesTheEventGetsAnyOfIt(): void
    {
        $history = str_replace('/links?', '/links/history?line=1&', self::ADDRESS);
        $body = ['links' => [], 'version' => str_repeat('0', 16)];
        foreach ([[self::EVENT, $this->world->judge], [self::OTHER_EVENT, $this->admin], ['13XX', $this->admin]] as [$event, $who]) {
            foreach ([['GET', self::ADDRESS, null], ['POST', self::ADDRESS, $body], ['GET', $history, null]] as [$method, $address, $sent]) {
                $answer = $this->call($method, str_replace(self::EVENT, $event, $address), $sent, $who);
                $this->assertSame(403, $answer->status, "$method $address in $event by $who");
            }
        }
    }

    /** Somebody who manages all of Baja's program may edit its events, and none of Fórmula's. */
    public function testAProgramsManagerHasThatProgramsEventsOnly(): void
    {
        $this->world->execute("UPDATE user_role SET scope_type = 'programa', scope_id = 'BAJA', role_id = (SELECT role_id FROM role WHERE code = 'program_manager') WHERE user_id = (SELECT user_id FROM user WHERE username = ?)", [$this->admin]);

        $this->assertSame(200, $this->call('GET', self::ADDRESS, judge: $this->admin)->status);
        $this->assertSame(403, $this->call('GET', str_replace(self::EVENT, self::OTHER_EVENT, self::ADDRESS), judge: $this->admin)->status);
    }
}
