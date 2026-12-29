<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Settings;
use Baja\Tests\Push\Support\PushWorld;

/**
 * Staging must never reach a real visitor.
 *
 * WHY IT MATTERS
 *
 * Staging is where we try things. Its database is a copy of production's, so
 * it is full of real people's phones. A test message sent from there would
 * arrive on them.
 *
 * Two things stand in the way, and each is tried here alone, so that one
 * would do if the other failed:
 *
 *   1. PUSH_MODO: only the word "real" sends. Without it, nothing leaves.
 *   2. The keys: each environment has its own pair, each phone remembers the
 *      pair it subscribed with, and the worker leaves other pairs' phones alone.
 */
final class StagingTest extends PushDbTestCase
{
    private function env(array $values): Settings
    {
        $right = PushWorld::settings();
        $values += ['PUSH_VAPID_PUBLIC_KEY' => $right->publicKey, 'PUSH_VAPID_PRIVATE_KEY' => $right->privateKey, 'PUSH_CONTACT' => $right->contact, 'PUSH_MODO' => null, 'ENV' => 'dev'];
        foreach ($values as $name => $value) {
            PushWorld::env($name, $value);
        }
        return Settings::fromEnv();
    }

    /** PUSH_MODO missing, empty or almost right: captured, not sent. */
    public function testOnlyTheWordRealSends(): void
    {
        $this->phones->phone($this->con, follows: [['96BR', 0]]);
        foreach ([null, '', 'captura', 'Real', 'REAL', ' real', 'real ', 'true', '1', 'produção'] as $mode) {
            $id = $this->send(Audience::event('96BR'));
            $this->work($this->env(['PUSH_MODO' => $mode]));
            $this->assertSame(['aparelhos' => 1, 'capturados' => 1], $this->counts($id), var_export($mode, true));
            $this->assertSame(['captura', 'terminada'], [$this->message($id)['modo'], $this->message($id)['estado']]);
        }
        $this->assertSame(0, $this->phones->requests());
        $this->assertNotSame([], $this->env(['PUSH_MODO' => 'Real'])->problems(), 'a word that means nothing is said to be wrong');

        $this->send(Audience::event('96BR'));
        $this->work($this->env(['PUSH_MODO' => 'real']));
        $this->assertSame(1, $this->phones->requests());
    }

    /** In "captura", a phone marked on "Notificações enviadas" does receive, and only it. */
    public function testATestPhoneReceivesInCapture(): void
    {
        $someone = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $ours = $this->phones->phone($this->con, follows: [['96BR', 0]], receivesForReal: true);
        $id = $this->send(Audience::event('96BR'));
        $this->work($this->env([]));
        $this->assertSame([], $this->phones->received($someone));
        $this->assertCount(1, $this->phones->received($ours));
        $this->assertSame(['aparelhos' => 2, 'entregues' => 1, 'capturados' => 1], $this->counts($id));
    }

    /**
     * SITUATION: the exact case: staging with a copy of production's
     * database. And the worst of it: somebody set PUSH_MODO=real there, and
     * one of the copied phones is even marked as a test phone.
     * EXPECTED: production's phones get nothing, and no push service hears
     * of them. A phone that subscribed on staging works.
     */
    public function testProductionsPhonesInStagingsDatabase(): void
    {
        $production = PushWorld::settings(privateKey: PushWorld::OTHER_PRIVATE_KEY);
        $theirs = $this->phones->phone($this->con, follows: [['96BR', 0]], settings: $production);
        $marked = $this->phones->phone($this->con, follows: [['96BR', 0]], settings: $production, receivesForReal: true);
        $this->assertSame(0, $this->notifications->count(Audience::event('96BR'), PushWorld::settings()), 'the organisers see that it reaches nobody');

        foreach (['captura', 'real'] as $mode) {
            $id = $this->send(Audience::event('96BR'));
            $this->work($this->env(['PUSH_MODO' => $mode]));
            $this->assertSame(['aparelhos' => 2, 'outro_par' => 2], $this->counts($id));
        }
        $this->assertSame(0, $this->phones->requests());
        $this->assertTrue($this->exists($theirs) && $this->exists($marked));

        $staging = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $this->send(Audience::event('96BR'));
        $this->work($this->env(['PUSH_MODO' => 'real']));
        $this->assertCount(1, $this->phones->received($staging));
        $this->assertSame(1, $this->phones->requests());
    }

    /**
     * SITUATION: the copy was taken while production was in the middle of a
     * message: its phones are already in the list to send to.
     * EXPECTED: staging's worker empties the list when it starts.
     */
    public function testAHalfSentMessageInTheCopy(): void
    {
        $production = PushWorld::settings(privateKey: PushWorld::OTHER_PRIVATE_KEY);
        $this->phones->phone($this->con, follows: [['96BR', 0]], settings: $production);
        $id = $this->send(Audience::event('96BR'));
        (new \Baja\Push\Outbox($this->con, $production, $this->now(...)))->expand(3);
        $this->assertSame('enviando', $this->message($id)['estado']);

        $settings = $this->env(['PUSH_MODO' => 'real']);
        $this->work($settings);
        $this->assertSame(0, $this->phones->requests());
        $this->worker($settings)->run($this->now() + 200);
        $this->assertSame(['aparelhos' => 1, 'outro_par' => 1], $this->counts($id));
        $this->assertSame('terminada', $this->message($id)['estado']);
    }

    /** Wrong or missing keys: nothing leaves, nothing breaks, and it is said what is wrong. */
    public function testWrongKeysSendNothing(): void
    {
        $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $cases = [
            'no public key' => ['PUSH_VAPID_PUBLIC_KEY' => null],
            'no private key' => ['PUSH_VAPID_PRIVATE_KEY' => null],
            'of two pairs' => ['PUSH_VAPID_PRIVATE_KEY' => PushWorld::OTHER_PRIVATE_KEY],
            'nobody to write to' => ['PUSH_CONTACT' => null],
            'the fake pair outside dev' => ['ENV' => 'prod'],
        ];
        foreach ($cases as $case => $values) {
            $settings = $this->env($values + ['PUSH_MODO' => 'real']);
            $this->assertFalse($settings->canSend(), $case);
            $this->assertCount(1, $settings->problems(), $case);
            $this->send(Audience::event('96BR'));
            $this->work($settings);
            $this->assertSame(0, $this->phones->requests(), $case);
        }
        $this->assertSame([], $this->env(['PUSH_MODO' => 'real'])->problems());
    }
}
