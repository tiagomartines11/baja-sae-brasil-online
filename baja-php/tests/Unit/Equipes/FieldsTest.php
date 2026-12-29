<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Equipes;

use Baja\Equipes\Fields;
use Baja\Equipes\Kind;
use Baja\Equipes\Refused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What may be typed about a school, a campus or a team (Baja\Equipes\Fields).
 *
 * The screens and the import use the same rules, so what is refused here is
 * refused in both. No database: only text in, text or a message out.
 */
final class FieldsTest extends TestCase
{
    private const SCHOOL = ['name' => 'Universidade Inventada', 'short_name' => null, 'initials' => null, 'site' => null, 'active' => true];
    private const CAMPUS = ['name' => 'Centro', 'short_name' => null, 'city' => 'Cidade Inventada', 'state' => 'SP', 'country' => 'BR', 'active' => true];
    private const TEAM = ['campus_id' => 1, 'name' => 'Baja Inventado', 'short_name' => null, 'founded' => null, 'text' => null, 'site' => null, 'social' => [], 'active' => true];

    /** @return array<string, string> what is wrong, by field; empty when nothing is */
    private static function problems(Kind $kind, array $typed): array
    {
        try {
            Fields::check($kind, $typed);
            return [];
        } catch (Refused $refused) {
            return $refused->fields;
        }
    }

    /** Extra spaces go away and an empty field becomes "nothing"; everything else stays as typed. */
    public function testOnlySpacesAreCleaned(): void
    {
        $clean = Fields::check(Kind::SCHOOL, ['name' => "  Universidade   de São João d'Água  ", 'short_name' => '   '] + self::SCHOOL);
        $this->assertSame("Universidade de São João d'Água", $clean['name']);
        $this->assertNull($clean['short_name']);
    }

    /** The school's name goes to a column that holds 100 letters. Letters, not bytes: "ã" is two bytes and one letter. */
    public function testANameHasALimit(): void
    {
        $this->assertSame([], self::problems(Kind::SCHOOL, ['name' => str_repeat('ã', 100)] + self::SCHOOL));
        $this->assertSame(['name' => 'Use até 100 letras.'], self::problems(Kind::SCHOOL, ['name' => str_repeat('ã', 101)] + self::SCHOOL));
        $this->assertSame(['name' => 'Preencha o nome.'], self::problems(Kind::SCHOOL, ['name' => ' '] + self::SCHOOL));
    }

    /**
     * SITUATION: the table of cars is latin1. It has no Polish "ł" and no emoji.
     * EXPECTED: the name is refused and the message shows the letter. It is
     * never stored without it, or with a "?".
     */
    public function testANameTheTableOfCarsCannotHoldIsRefused(): void
    {
        $problem = self::problems(Kind::TEAM, ['name' => 'Baja Łódź 🏁'] + self::TEAM)['name'];
        $this->assertStringContainsString('não consegue guardar Ł ź 🏁.', $problem);
        // What Portuguese, Spanish, French and German need is there. So is the long dash that Word types.
        $this->assertSame([], self::problems(Kind::TEAM, ['name' => 'Ação Ñandú Façade Größe – nº 1'] + self::TEAM));
    }

    /** "á" can be one character, or "a" and an accent after it. They look equal; the first is what is stored. */
    public function testAnAccentWrittenApartBecomesTheUsualLetter(): void
    {
        $this->assertSame('Itajubá', Fields::check(Kind::SCHOOL, ['name' => "Itajuba\u{301}"] + self::SCHOOL)['name']);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function addresses(): array
    {
        return [
            'https' => ['https://equipe.example.com/sobre?x=1', true],
            'http' => ['http://equipe.example.com', true],
            'with a port' => ['https://equipe.example.com:8443/', true],
            'a script' => ['javascript:alert(1)', false],
            'another protocol' => ['ftp://equipe.example.com', false],
            'no protocol' => ['equipe.example.com', false],
            // In this one the site is example.com, not instagram.com.
            'a site hidden after an @' => ['https://instagram.com@example.com/', false],
            'no dot' => ['https://localhost/', false],
            'a space' => ['https://example.com/a b', false],
            'a quote' => ['https://example.com/"onclick="x', false],
            'too long' => ['https://example.com/' . str_repeat('a', 500), false],
        ];
    }

    #[DataProvider('addresses')]
    public function testOnlyWebAddresses(string $address, bool $isGood): void
    {
        $this->assertSame($isGood, self::problems(Kind::SCHOOL, ['site' => $address] + self::SCHOOL) === [], 'the site');
        $this->assertSame($isGood, self::problems(Kind::TEAM, ['social' => ['instagram' => $address]] + self::TEAM) === [], 'a network');
    }

    public function testTheNetworksAreAFixedList(): void
    {
        $this->assertArrayHasKey('social', self::problems(Kind::TEAM, ['social' => ['orkut' => 'https://example.com']] + self::TEAM));
        // Whatever was sent, every network comes back, in one order.
        $this->assertSame(
            ['instagram' => null, 'facebook' => null, 'youtube' => 'https://example.com/', 'linkedin' => null, 'tiktok' => null],
            Fields::check(Kind::TEAM, ['social' => ['youtube' => 'https://example.com/']] + self::TEAM)['social']
        );
    }

    /** States are Brazil's. A school in Argentina has a country and no state. */
    public function testStateAndCountry(): void
    {
        $this->assertSame([], self::problems(Kind::CAMPUS, ['state' => null, 'country' => 'AR'] + self::CAMPUS));
        $this->assertSame(['state'], array_keys(self::problems(Kind::CAMPUS, ['state' => 'SP', 'country' => 'AR'] + self::CAMPUS)));
        // What old cars have in this place, a region, is not a state.
        $this->assertSame(['state'], array_keys(self::problems(Kind::CAMPUS, ['state' => 'NE'] + self::CAMPUS)));
        $this->assertSame(['country'], array_keys(self::problems(Kind::CAMPUS, ['country' => 'Brasil'] + self::CAMPUS)));
    }

    /** The text of a team may have several lines. It is plain text: nothing in it is looked at. */
    public function testTheText(): void
    {
        $this->assertSame("Um\n<b>dois</b>", Fields::check(Kind::TEAM, ['text' => "Um\r\n<b>dois</b>\n"] + self::TEAM)['text']);
        $this->assertSame(['text'], array_keys(self::problems(Kind::TEAM, ['text' => str_repeat('a', 1001)] + self::TEAM)));
    }

    public function testTheYear(): void
    {
        $this->assertSame([], self::problems(Kind::TEAM, ['founded' => 1995] + self::TEAM));
        foreach ([1900, (int) date('Y') + 2, '1995'] as $wrong) {
            $this->assertSame(['founded'], array_keys(self::problems(Kind::TEAM, ['founded' => $wrong] + self::TEAM)));
        }
    }

    /** Every problem is said at once, and a field that is missing or unknown is one too. */
    public function testAllProblemsTogether(): void
    {
        $problems = self::problems(Kind::SCHOOL, ['name' => '', 'site' => 'x', 'active' => 1, 'members' => []]);
        $this->assertEqualsCanonicalizing(['name', 'site', 'active', 'members', 'short_name', 'initials'], array_keys($problems));
    }
}
