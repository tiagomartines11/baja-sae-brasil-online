<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Site;

use Baja\Site\OneSignalClient;
use Baja\Site\PushAudience;
use Baja\Site\ResultsInTheApp;
use Baja\Url;
use PHPUnit\Framework\TestCase;

/**
 * Who a phone notification reaches (BAJAAPP-115).
 *
 * THE SITUATION THE REVIEW FOUND
 *
 * Someone allowed to send notifications about ONE event (26SE) sent, from
 * 26SE's push page, the "team" 26BR_psa: OneSignal was asked for the tag
 * "26BR_psa" or "26SE_26BR_psa", and every subscriber of 26BR got it. The
 * "team" 12 reached the old bare tag "12", in every event.
 *
 * WHAT IS EXPECTED NOW
 *
 * Only real teams of the event are accepted, and the filter always names
 * the event. These tests never call OneSignal: a fake transport receives
 * what would have been sent (OneSignalClient::useTransport).
 */
final class PushAudienceTest extends TestCase
{
    /** @var array<int, array> what the fake transport received */
    private array $sent = [];

    protected function setUp(): void
    {
        OneSignalClient::useTransport(function (array $request) {
            $this->sent[] = $request;
            return 'fake';
        });
    }

    protected function tearDown(): void
    {
        OneSignalClient::useTransport(null);
    }

    /** Another event's tag, a team of no event, words, a list: all dropped; the event's own team kept once. */
    public function testOnlyTheEventsOwnTeamsAreAccepted(): void
    {
        $split = PushAudience::teamsOfEvent(['26BR_psa', '12', '99', ' 12', '12', 'psa', ['x']], [12, 13]);

        $this->assertSame(['12'], $split['accepted']);
        $this->assertSame(['26BR_psa', '99', ' 12', 'psa', ''], $split['dropped']);
    }

    /**
     * What a notification opens. An address of the app, which our own code
     * makes, goes as it is. Anything else becomes a path of the event's old
     * results site: an administrator types it, and a notification signed by
     * the event must not open somebody else's site.
     */
    public function testANotificationOnlyOpensOurOwnSites(): void
    {
        $team = ResultsInTheApp::teamAddress('26SE', 12);
        $opens = [
            $team => $team,
            'prova.php?id=26SE_ACE' => '/26SE/prova.php?id=26SE_ACE',
            'https://stranger.invalid/' => '/26SE/https://stranger.invalid/',
            // Our name with something behind it is another name.
            rtrim(Url::subdomain('app'), '/') . '.stranger.invalid/' => '/26SE/' . rtrim(Url::subdomain('app'), '/') . '.stranger.invalid/',
        ];
        foreach ($opens as $asked => $expected) {
            $this->assertSame($expected, OneSignalClient::payload('Título', 'Mensagem', $asked, '12', '26SE')['url']);
        }
    }

    /** A team notification asks for the team's tag IN THIS EVENT, and nothing else: no bare "12". */
    public function testATeamNotificationNamesTheEvent(): void
    {
        OneSignalClient::sendMessage('Título', 'Mensagem', '', '12', '26SE');

        $this->assertCount(1, $this->sent);
        $this->assertSame([['field' => 'tag', 'key' => '26SE_12', 'relation' => '=', 'value' => '1']], $this->sent[0]['filters']);
    }

    /** "Everyone" is everyone subscribed to this event, not to every event. */
    public function testEveryoneMeansEveryoneInTheEvent(): void
    {
        OneSignalClient::sendMessage('Título', 'Mensagem', 'resultados.php', 0, '26SE');

        $this->assertSame([['field' => 'tag', 'key' => '26SE_psa', 'relation' => '=', 'value' => '1']], $this->sent[0]['filters']);
        $this->assertSame('/26SE/resultados.php', $this->sent[0]['url'], 'the link opens in the same event');
    }

    /** Without an event given, the request's event is used, as the pages always did. */
    public function testTheRequestsEventIsTheDefault(): void
    {
        $before = $_SERVER['REDIRECT_EVENT'] ?? null;
        $_SERVER['REDIRECT_EVENT'] = '26NE';
        try {
            OneSignalClient::sendMessage('Título', 'Mensagem', '', '7');
        } finally {
            if ($before === null) {
                unset($_SERVER['REDIRECT_EVENT']);
            } else {
                $_SERVER['REDIRECT_EVENT'] = $before;
            }
        }

        $this->assertSame('26NE_7', $this->sent[0]['filters'][0]['key']);
    }
}
