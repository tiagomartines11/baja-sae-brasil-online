<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Site;

use Baja\Results\EventStatus;
use Baja\Results\ResultsConfig;
use Baja\Site\ResultsInTheApp;
use Baja\Url;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The results moved to the app (BAJAAPP-146). Two questions are answered by
 * Baja\Site\ResultsInTheApp, and tested here without a database:
 *
 *   1. Which address of the app shows what an old address showed?
 *   2. Who still gets the old page? During an event the organisers can keep
 *      some numbers secret ("spoilers"). The app shows everybody the public's
 *      view, so a judge who may see the real numbers needs the old page. For
 *      anybody else, and at any other time, the app shows the same or more.
 *
 * HOW TO READ THIS: each test method is one situation. assertSame(A, B) fails
 * the test when B is not exactly A.
 */
final class ResultsInTheAppTest extends TestCase
{
    /** Pontos is secret while spoilers apply; Ana is the one judge who may see it. */
    private const WITH_A_SECRET = '{"authorized_users": ["ana"], "colunas": [
        {"header": "#", "val": "EquipeNum"},
        {"header": "Pontos", "val": "$PONTOS", "val_spoilers": "\"?\""}
    ]}';

    private const WITH_NO_SECRET = '{"authorized_users": ["ana"], "colunas": [{"header": "#", "val": "EquipeNum"}]}';

    // --- 1. The addresses ---------------------------------------------------

    /** @return array<string, array{?string, ?string, string}> the event in the old address, the resultado's code, the new address */
    public static function addresses(): array
    {
        return [
            'nothing asked for' => [null, null, '/resultados'],
            'an event' => ['26BR', null, '/resultados?evt=26BR'],
            'a result of the event' => ['26BR', '26BR_GER', '/resultados?evt=26BR&r=26BR_GER'],
            'a result, no event: its code says which' => [null, '26BR_GER', '/resultados?evt=26BR&r=26BR_GER'],
            'a result of another event: its own event has it' => ['25BR', '26BR_GER', '/resultados?evt=26BR&r=26BR_GER'],
            // It would name no result in the app, which would show an error.
            'a code without its event in front' => ['26BR', 'ACE', '/resultados?evt=26BR'],
            'the same, with no event either' => [null, 'ACE', '/resultados'],
        ];
    }

    #[DataProvider('addresses')]
    public function testAnOldAddressBecomesTheAppsAddress(?string $event, ?string $resultado, string $expected): void
    {
        $this->assertSame(Url::subdomain('app', $expected), ResultsInTheApp::address($event, $resultado));
    }

    /**
     * SITUATION: somebody writes something else where a code should be, for
     * example to have a link that starts with our name lead to their site.
     * EXPECTED: it is dropped. "\n" at the end is a classic way past a check
     * that looks at one line only.
     */
    public function testOnlyCodesGoOnToTheApp(): void
    {
        foreach (['26BR_GER&x=1', '//stranger.invalid', "26BR_GER\n", '26br_ger', '26BR_GERAL', '<script>', ''] as $strange) {
            $this->assertSame(Url::subdomain('app', '/resultados'), ResultsInTheApp::address(null, $strange), json_encode($strange));
            $this->assertSame(Url::subdomain('app', '/resultados'), ResultsInTheApp::address($strange), json_encode($strange));
        }
    }

    /** What "Pontuação Publicada" opens on a team's phones: the page with all its results. */
    public function testTheAddressOfATeam(): void
    {
        $this->assertSame(Url::subdomain('app', '/resultados?evt=26BR&equipe=12'), ResultsInTheApp::teamAddress('26BR', 12));
    }

    // --- 2. Who still gets the old page -------------------------------------

    private static function oldPageFor(?string $username, bool $spoilers = true, bool $finished = false, string $config = self::WITH_A_SECRET, bool $developer = false): bool
    {
        return ResultsInTheApp::oldPageShowsMore(
            new EventStatus(spoilers: $spoilers, finished: $finished),
            ResultsConfig::fromColunas(json_decode($config)),
            $username,
            $developer
        );
    }

    /** The one case: the numbers are secret now, and this person may see them. */
    public function testAJudgeWhoMaySeeTheSecretKeepsTheOldPage(): void
    {
        $this->assertTrue(self::oldPageFor('ana'));
        $this->assertTrue(self::oldPageFor('somebody', developer: true), 'a developer sees past every spoiler');
    }

    /** Another judge, or a forum session that ended: they would see the public's view, which the app has. */
    public function testEverybodyElseGoesToTheApp(): void
    {
        $this->assertFalse(self::oldPageFor('bruno'));
        $this->assertFalse(self::oldPageFor(null));
    }

    /** Nothing is secret, so Ana sees the same numbers in the app. */
    public function testWithNothingSecretEveryJudgeGoesToTheApp(): void
    {
        $this->assertFalse(self::oldPageFor('ana', spoilers: false), 'the event has spoilers off');
        $this->assertFalse(self::oldPageFor('ana', finished: true), 'the event is over: spoilers no longer apply');
        $this->assertFalse(self::oldPageFor('ana', config: self::WITH_NO_SECRET), 'this result hides no column');
        $this->assertFalse(self::oldPageFor('somebody', finished: true, developer: true));
    }
}
