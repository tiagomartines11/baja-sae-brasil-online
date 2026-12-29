<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Devices;
use Baja\Push\Refused;
use Baja\Push\Settings;
use Baja\Tests\Push\Support\PushWorld;

/** A phone turns notifications on, follows, changes its address, turns them off. */
final class DevicesTest extends PushDbTestCase
{
    /** How many new phones were let in. */
    private int $created = 0;

    private function devices(string $program = 'BAJA', ?Settings $settings = null): Devices
    {
        return new Devices($this->con, $settings ?? PushWorld::settings(), $program, $this->now());
    }

    private function save(array $browser, ?string $previous = null, ?string $follow = null, ?Settings $settings = null): ?int
    {
        return $this->devices(settings: $settings)->save($browser['address'], $browser['p256dh'], $browser['auth'], $previous, $follow, function (): void {
            $this->created++;
        });
    }

    /** @return list<string> "96BR 7" */
    private function follows(int $id): array
    {
        return array_map(static fn(array $f): string => trim("{$f['event']} {$f['team']}"), $this->devices()->describe($id)['follows']);
    }

    /** A new phone follows the event it turned them on in; then a team; then no longer. */
    public function testTurningOnFollowingAndTurningOff(): void
    {
        $browser = $this->phones->browser();
        $id = $this->save($browser, follow: '96BR');
        $this->assertSame(['96BR'], $this->follows($id));
        $this->devices()->follow($id, '96BR', 7, true);
        $this->devices()->follow($id, '96BR', 7, true);
        $this->assertSame(['96BR', '96BR 7'], $this->follows($id));
        $this->devices()->follow($id, '96BR', 0, false);
        $this->assertSame(['96BR 7'], $this->follows($id));

        $this->send(Audience::teams('96BR', [7]));
        $this->work();
        $this->assertCount(1, $this->phones->received($browser['id']));

        $this->devices()->remove($id);
        $this->send(Audience::teams('96BR', [7]));
        $this->work();
        $this->assertCount(1, $this->phones->received($browser['id']));
        $this->assertNull($this->devices()->find($browser['address']));
    }

    /** The page is opened again: the same phone, and what the person chose to stop following does not come back. */
    public function testSavingTheSameAgainChangesNothing(): void
    {
        $browser = $this->phones->browser();
        $id = $this->save($browser, follow: '96BR');
        $this->devices()->follow($id, '96BR', 0, false);
        $this->assertSame($id, $this->save($browser, follow: '96BR'));
        $this->assertSame([], $this->follows($id));
        $this->assertSame(1, $this->created);
    }

    /**
     * SITUATION: the browser replaced its address, by itself. It tells the
     * old one.
     * EXPECTED: the new one follows what the old one did, and messages go
     * there. The old one is gone, and nothing counts as one more phone.
     */
    public function testTheBrowserReplacedItsAddress(): void
    {
        $old = $this->phones->browser('gone');
        $new = $this->phones->browser();
        $id = $this->save($old, follow: '96BR');
        $this->devices()->follow($id, '96BR', 7, true);
        $this->devices()->receiveForReal($id, true);

        $this->assertSame($id, $this->save($new, previous: $old['address']));
        $this->assertSame(1, $this->created);
        $this->assertSame(['96BR', '96BR 7'], $this->follows($id));
        $this->assertNull($this->devices()->find($old['address']));
        // Told twice (the worker of the page and the page itself): no harm.
        $this->assertSame($id, $this->save($new, previous: $old['address']));

        $this->send(Audience::teams('96BR', [7]));
        $this->work(PushWorld::settings(Settings::CAPTURE));
        $this->assertCount(1, $this->phones->received($new['id']), 'a test phone is still one');
    }

    /**
     * SITUATION: the new address was already stored before the old one was
     * told.
     * EXPECTED: one phone, following what either did.
     */
    public function testBothAddressesAreKnown(): void
    {
        $old = $this->phones->browser();
        $new = $this->phones->browser();
        $oldId = $this->save($old, follow: '96BR');
        $newId = $this->save($new, follow: '96SU');
        $this->assertSame($newId, $this->save($new, previous: $old['address']));
        $this->assertSame(['96BR', '96SU'], $this->follows($newId));
        $this->assertFalse($this->exists($oldId));
    }

    /**
     * SITUATION: the browser says its address changed, but we do not know
     * the old one (it was deleted long ago).
     * EXPECTED: nothing is stored. A phone that follows nothing is no use, and
     * the page will say that notifications are off.
     */
    public function testAnUnknownPreviousAddress(): void
    {
        $this->assertNull($this->save($this->phones->browser(), previous: $this->phones->browser()['address']));
        $this->assertSame(0, $this->created);
    }

    /** Saved with another pair of keys: the page is told to subscribe again. */
    public function testAPhoneOfAnotherPairIsToldToRenew(): void
    {
        $browser = $this->phones->browser();
        $id = $this->save($browser, follow: '96BR', settings: PushWorld::settings(privateKey: PushWorld::OTHER_PRIVATE_KEY));
        $this->assertTrue($this->devices()->describe($id)['needs_renewal']);
        $renewed = $this->phones->browser();
        $this->assertSame($id, $this->save($renewed, previous: $browser['address']));
        $this->assertFalse($this->devices()->describe($id)['needs_renewal']);
        $this->assertSame(['96BR'], $this->follows($id));
    }

    /** Events that are over, of another program, or that do not exist; teams of another event. */
    public function testWhatCannotBeFollowed(): void
    {
        $id = $this->save($this->phones->browser());
        $this->con->exec("INSERT INTO equipe (evento_id, equipe_id, escola, equipe) VALUES ('96SU', 99, 'E', 'E')");
        $try = function (string $event, int $team) use ($id): void {
            try {
                $this->devices()->follow($id, $event, $team, true);
                $this->fail("followed $event $team");
            } catch (Refused) {
                $this->assertSame([], $this->follows($id));
            }
        };
        $try('96AR', 0);
        $try('XXXX', 0);
        $try('96BR', 99);
        $this->con->exec("UPDATE evento SET data_fim = CURDATE() - INTERVAL 31 DAY WHERE evento_id = '96BR'");
        $try('96BR', 0);
        $this->con->exec("UPDATE evento SET data_fim = CURDATE() - INTERVAL 30 DAY WHERE evento_id = '96BR'");
        $this->devices()->follow($id, '96BR', 0, true);
        $this->assertSame(['96BR'], $this->follows($id));
    }

    /** Another site cannot see or change this site's phone, even with its address. */
    public function testAPhoneBelongsToItsSite(): void
    {
        $browser = $this->phones->browser();
        $this->save($browser, follow: '96BR');
        $this->assertNull($this->devices('AERO')->find($browser['address']));
    }

    /** Only complete, real keys; only known push services. */
    public function testWhatIsNotASubscriptionIsRefused(): void
    {
        $good = $this->phones->browser();
        $notOnTheCurve = 'BAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAE';
        foreach ([['p256dh' => 'x'], ['p256dh' => $notOnTheCurve], ['auth' => ''], ['auth' => str_repeat('A', 23)], ['address' => 'https://stranger.invalid/push/1'], ['address' => 'http://mysql:3306/']] as $wrong) {
            try {
                $this->save($wrong + $good, follow: '96BR');
                $this->fail(json_encode($wrong));
            } catch (Refused) {
                $this->assertSame(0, $this->created);
            }
        }
    }
}
