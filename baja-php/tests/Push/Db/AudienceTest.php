<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Kind;
use Baja\Tests\Push\Support\PushWorld;
use Baja\Url;

/** Who receives what, and what it says. */
final class AudienceTest extends PushDbTestCase
{
    /**
     * SITUATION: one phone follows the event in general, one follows team 7,
     * one follows both, one follows nothing.
     * EXPECTED: "for the event" reaches the first and the third; "for team 7"
     * the second and the third.
     */
    public function testTheEventInGeneralAndATeamAreTwoThings(): void
    {
        $event = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $team = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $both = $this->phones->phone($this->con, follows: [['96BR', 0], ['96BR', 7]]);
        $nothing = $this->phones->phone($this->con);

        $this->send(Audience::event('96BR'), 'geral');
        $this->send(Audience::teams('96BR', [7]), 'equipe 7');
        $this->work();

        $this->assertSame(['geral'], $this->titles($event));
        $this->assertSame(['equipe 7'], $this->titles($team));
        $this->assertEqualsCanonicalizing(['geral', 'equipe 7'], $this->titles($both));
        $this->assertSame([], $this->titles($nothing));
    }

    /** A message to two teams reaches a phone that follows both ONCE. */
    public function testSeveralTeams(): void
    {
        $seven = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $two = $this->phones->phone($this->con, follows: [['96BR', 7], ['96BR', 12]]);
        $id = $this->send(Audience::teams('96BR', [7, 12, 7]));
        $this->work();
        $this->assertCount(1, $this->phones->received($seven));
        $this->assertCount(1, $this->phones->received($two));
        $this->assertSame(['aparelhos' => 2, 'entregues' => 2], $this->counts($id));
    }

    /**
     * SITUATION: car 7 exists in two events, and in another competition.
     * EXPECTED: only who follows it in THIS event is told.
     */
    public function testAnotherEventAndAnotherProgram(): void
    {
        $here = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $otherEvent = $this->phones->phone($this->con, follows: [['96SU', 7]]);
        $otherProgram = $this->phones->phone($this->con, follows: [['96AR', 7]]);
        // Even a wrong row cannot cross: this one belongs to another program's site.
        $stranger = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $this->con->exec("UPDATE push_aparelho SET programa_id = 'AERO' WHERE id = $stranger");

        $this->send(Audience::teams('96BR', [7]));
        $this->work();

        $this->assertCount(1, $this->phones->received($here));
        foreach ([$otherEvent, $otherProgram, $stranger] as $phone) {
            $this->assertSame([], $this->phones->received($phone));
        }
        // A region's event belongs to the same site as the national one.
        $this->send(Audience::teams('96SU', [7]));
        $this->work();
        $this->assertCount(1, $this->phones->received($otherEvent));
    }

    /**
     * What arrives: the texts with accents and symbols, the full address of
     * our page, who sent it (our key and contact), and until when it matters.
     */
    public function testWhatThePhoneGets(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 7]]);
        $id = $this->notifications->send(Audience::teams('96BR', [7]), '⚠️ Cadê você?', 'Até as 10:02 — é já', '/fila?evt=96BR&fila=1', Kind::QUEUE);
        $this->work(worker: $this->worker(process: 'fila'));

        [$got] = $this->phones->received($phone);
        $this->assertSame([$id, '⚠️ Cadê você?', 'Até as 10:02 — é já'], [$got['id'], $got['title'], $got['text']]);
        $this->assertSame(Url::subdomain('app', '/fila?evt=96BR&fila=1'), $got['link']);
        $this->assertSame([PushWorld::settings()->publicKey, 'mailto:contato@example.com', 'high'], [$got['key'], $got['contact'], $got['urgency']]);
        $this->assertEqualsWithDelta(300, $got['ttl'], 5);
    }

    /** Only pages of ours, whoever asks and however it is written. */
    public function testALinkOfAnotherSiteIsRefused(): void
    {
        foreach (['https://stranger.invalid/', '//stranger.invalid', 'http://baja.local.stranger.invalid/', 'http://stranger.invalid/baja.local', '/\\stranger.invalid', 'javascript:alert(1)', "/a\nb", 'http://baja.local@stranger.invalid/', ''] as $link) {
            try {
                $this->notifications->send(Audience::event('96BR'), 'T', 'T', $link);
                $this->fail("accepted: $link");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->rows("SELECT id FROM push_mensagem WHERE evento_id = '96BR'"));
    }

    /** The page asks twice for the same thing (no signal, pressed again): one message. */
    public function testTheSameRequestTwiceIsOneMessage(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $send = fn(): int => $this->notifications->send(Audience::event('96BR'), 'T', 'T', '/', request: '11111111-2222-3333-4444-555555555555');
        $this->assertSame($send(), $send());
        $this->work();
        $this->assertSame($send(), (int) $this->rows("SELECT MAX(id) AS id FROM push_mensagem WHERE evento_id = '96BR'")[0]['id']);
        $this->work();
        $this->assertCount(1, $this->phones->received($phone));
    }
}
