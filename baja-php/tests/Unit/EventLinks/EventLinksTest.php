<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\EventLinks;

use Baja\EventLinks\Link;
use Baja\EventLinks\LinkList;
use Baja\EventLinks\MenuLinks;
use Baja\EventLinks\Section;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The links of an event's page: what may be a link, in which order they are
 * shown, and what the public never sees.
 *
 * BACKGROUND FOR SOMEONE NEW TO THIS
 *
 * Each event has a public page. The organisers put links on it (the
 * regulation, the bulletins, maps) under five titles, the "sections". They can
 * hide a link without deleting it.
 *
 * Everybody who opens the page trusts it, so what goes in is checked. An
 * address such as "javascript:..." is not a page: it is a program that would
 * run in the visitor's browser. And in https://saebrasil.org.br@example.com the
 * site is example.com, whatever comes before the "@".
 *
 * Each function whose name starts with "test" is one test. assertSame(a, b)
 * fails the test when b is not exactly a. Nothing here uses the database.
 */
final class EventLinksTest extends TestCase
{
    private static function link(Section $section, string $name, bool $visible = true): Link
    {
        return new Link($section, $name, 'https://example.org/' . rawurlencode($name), $visible);
    }

    // --- Names and addresses ---------------------------------------------------

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> what it is, the text, whether it is accepted */
    public static function examples(): iterable
    {
        $examples = json_decode((string) file_get_contents(__DIR__ . '/examples.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['addresses', 'names'] as $kind) {
            foreach ($examples[$kind] as [$text, $isRight]) {
                yield "$kind: " . json_encode($text) => [$kind, $text, $isRight];
            }
        }
    }

    #[DataProvider('examples')]
    public function testWhatIsAcceptedInALink(string $kind, string $text, bool $isRight): void
    {
        $problem = $kind === 'names' ? Link::problemOfName($text) : Link::problemOfAddress($text);

        $this->assertSame($isRight, $problem === null, (string) $problem);
    }

    public function testTheMessageSaysWhatToDo(): void
    {
        $this->assertStringContainsString('https://', (string) Link::problemOfAddress('http://example.org'));
        $this->assertSame('Cole o endereço do link.', Link::problemOfAddress(''));
        $this->assertSame('Este endereço é longo demais.', Link::problemOfAddress('https://example.org/' . str_repeat('a', 2000)));
    }

    // --- The list ----------------------------------------------------------------

    /** The sections come in the page's order; inside each one, the links stay as the organiser put them. */
    public function testTheOrderOfThePage(): void
    {
        $list = new LinkList([
            self::link(Section::Maps, 'Mapa'),
            self::link(Section::Bulletins, 'Informativo 2'),
            self::link(Section::Regulation, 'Regulamento'),
            self::link(Section::Bulletins, 'Informativo 1'),
        ]);

        $this->assertSame(['Regulamento', 'Informativo 2', 'Informativo 1', 'Mapa'], array_column($list->publicly(), 'name'));
        $this->assertSame(['regulation', 'bulletins', 'bulletins', 'maps'], array_column($list->publicly(), 'section'));
    }

    public function testAHiddenLinkIsNotPublic(): void
    {
        $list = new LinkList([self::link(Section::Maps, 'Mapa antigo', visible: false), self::link(Section::Maps, 'Mapa')]);

        $this->assertSame([['section' => 'maps', 'name' => 'Mapa', 'address' => 'https://example.org/Mapa']], $list->publicly());
        $this->assertStringNotContainsString('antigo', (string) json_encode($list->publicly()));
    }

    /** Last year's regulation on this year's page would mislead a team. */
    public function testLinksOfAnotherEventAreNotPublicBeforeSomebodyChecksThem(): void
    {
        $this->assertSame([], (new LinkList([self::link(Section::Regulation, 'Regulamento')], copiedFrom: '26BR'))->publicly());
    }

    /** The version changes with anything somebody can change, or a save could erase it without noticing. */
    public function testEveryChangeGivesAnotherVersion(): void
    {
        $lists = [
            'as it was' => new LinkList([self::link(Section::Maps, 'A'), self::link(Section::Maps, 'B')]),
            'another order' => new LinkList([self::link(Section::Maps, 'B'), self::link(Section::Maps, 'A')]),
            'another section' => new LinkList([self::link(Section::Maps, 'A'), self::link(Section::Other, 'B')]),
            'one hidden' => new LinkList([self::link(Section::Maps, 'A'), self::link(Section::Maps, 'B', visible: false)]),
            'one less' => new LinkList([self::link(Section::Maps, 'A')]),
            'not checked yet' => new LinkList([self::link(Section::Maps, 'A'), self::link(Section::Maps, 'B')], '26BR'),
            'none' => new LinkList([]),
        ];

        $this->assertCount(count($lists), array_unique(array_map(static fn(LinkList $list): string => $list->version, $lists)));
    }

    // --- The links that are in the menus today ---------------------------------------

    /** The two shapes a menu has: a link alone, and a link inside a group. */
    public function testTheMenusLinksAreFound(): void
    {
        $menu = json_decode('[{"Segurança": ["26BR_SGE"]}, "26BR_GER",
            {"Fila": "https://fila.example.org/fila.php?evento=26BR&fila=2"}, {"Relógio": "clock.php"},
            {"Almanaque": "https://example.org/Almanaque.pdf"},
            {"Documentos": {"Regras &amp; prazos": "https://example.org/regras", "Site antigo": "http://example.org/"}}]');

        $found = MenuLinks::in($menu);

        $this->assertEquals([
            new Link(Section::Almanac, 'Almanaque', 'https://example.org/Almanaque.pdf'),
            new Link(Section::Other, 'Regras & prazos', 'https://example.org/regras'),
        ], $found['links']);
        // Those left out are listed, so that whoever runs the script knows.
        $this->assertSame(['Fila', 'Relógio', 'Site antigo'], array_column($found['skipped'], 'name'));
    }

    public function testAnEventWithoutAMenuHasNoLinks(): void
    {
        $this->assertSame(['links' => [], 'skipped' => []], MenuLinks::in(null));
    }
}
