<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Cleanup;
use Baja\Push\Kind;
use Baja\Push\Outbox;
use Baja\Tests\Push\Support\PushWorld;

/** What is deleted, when, and what never is. */
final class CleaningTest extends PushDbTestCase
{
    private const DAY = 86_400_000;

    /**
     * SITUATION: the push service says that the phone is gone (410) or
     * unknown (404): the person turned notifications off, or uninstalled.
     * EXPECTED: it is deleted at once, with what it followed and what other
     * messages still had for it.
     */
    public function testAPhoneThatIsGoneIsDeleted(): void
    {
        foreach (['gone', 'unknown'] as $how) {
            $phone = $this->phones->phone($this->con, $how, [['96BR', 0], ['96BR', 7]]);
            $first = $this->send(Audience::event('96BR'));
            $second = $this->send(Audience::teams('96BR', [7]));
            $this->work();
            $this->assertFalse($this->exists($phone));
            $this->assertSame([], $this->rows('SELECT * FROM push_segue WHERE aparelho_id = ?', [$phone]));
            foreach ([$first, $second] as $id) {
                $this->assertSame(['aparelhos' => 1, 'removidos' => 1], $this->counts($id));
                $this->assertSame('terminada', $this->message($id)['estado']);
            }
        }
    }

    /**
     * SITUATION: 403 (wrong key), 400 (bad message), or "go to another
     * address": mistakes of ours, or tricks.
     * EXPECTED: said in the log, WITHOUT the phone's address; not tried
     * again; nobody is deleted; and we go to no other address.
     */
    public function testOurMistakesDeleteNobody(): void
    {
        foreach (['forbidden' => 403, 'bad' => 400, 'redirect' => 307] as $how => $status) {
            $this->log = [];
            $phone = $this->phones->phone($this->con, $how, [['96BR', 0]]);
            $id = $this->send(Audience::event('96BR'));
            $before = $this->phones->requests();
            $this->work();
            $this->ahead += self::MINUTE;
            $this->work();
            $this->assertSame($before + 1, $this->phones->requests());
            $this->assertTrue($this->exists($phone));
            $this->assertSame(['aparelhos' => 1, 'falharam' => 1], $this->counts($id));
            $this->assertCount(1, $this->log);
            $this->assertStringContainsString((string) $status, $this->log[0]);
            $this->assertStringNotContainsString('/send/', $this->log[0]);
            $this->assertStringNotContainsString('127.0.0.1', $this->log[0]);
            $this->con->exec("DELETE FROM push_aparelho WHERE id = $phone");
        }
    }

    /** An address that is not a push service's, should one ever be in the table, is not called. */
    public function testAStrangeAddressInTheTableIsNotCalled(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 0]]);
        $this->con->exec("UPDATE push_aparelho SET endereco = REPLACE(endereco, '127.0.0.1', 'localhost') WHERE id = $phone");
        $id = $this->send(Audience::event('96BR'));
        $this->work();
        $this->assertSame(0, $this->phones->requests());
        $this->assertSame(['aparelhos' => 1, 'falharam' => 1], $this->counts($id));
        $this->assertTrue($this->exists($phone));
    }

    /** What a phone follows ends 30 days after the event's last day; the phone stays. */
    public function testFollowsEndThirtyDaysAfterTheEvent(): void
    {
        $phone = $this->phones->phone($this->con, follows: [['96BR', 0], ['96BR', 7], ['96SE', 0]]);
        // 96BR ends on 12 March 2099. 96SE has no date: it counts as 31 December.
        $clean = function (string $day): void {
            // The phone itself was seen that day.
            $at = strtotime("$day 12:00") * 1000;
            $this->con->exec("UPDATE push_aparelho SET visto_em = $at WHERE servico = 'teste'");
            (new Cleanup($this->con, $at))->run();
        };
        $follows = fn(): int => count($this->rows('SELECT * FROM push_segue WHERE aparelho_id = ?', [$phone]));
        $this->inATransactionThatIsUndone(function () use ($clean, $follows, $phone): void {
            $clean('2099-04-11');
            $this->assertSame(3, $follows());
            $clean('2099-04-12');
            $this->assertSame(1, $follows());
            $clean('2100-01-30');
            $this->assertSame(1, $follows());
            $clean('2100-01-31');
            $this->assertSame(0, $follows());
            $this->assertTrue($this->exists($phone));
        });
    }

    /** A phone not seen for 24 months, and a message of 180 days ago. */
    public function testOldPhonesAndOldHistory(): void
    {
        $old = $this->phones->phone($this->con);
        $recent = $this->phones->phone($this->con);
        $now = $this->now();
        $this->con->exec("UPDATE push_aparelho SET visto_em = $now - 735 * 86400000 WHERE id = $old");
        $this->con->exec("UPDATE push_aparelho SET visto_em = $now - 725 * 86400000 WHERE id = $recent");
        $gone = $this->send(Audience::event('96BR'));
        $kept = $this->send(Audience::event('96BR'));
        $this->con->exec("UPDATE push_mensagem SET criada_em = $now - 181 * 86400000 WHERE id = $gone");
        $this->con->exec("UPDATE push_mensagem SET criada_em = $now - 179 * 86400000 WHERE id = $kept");
        (new Cleanup($this->con, $now))->run();
        $this->assertSame([false, true], [$this->exists($old), $this->exists($recent)]);
        $this->assertSame([$kept], array_map(intval(...), array_column($this->rows("SELECT id FROM push_mensagem WHERE evento_id = '96BR'"), 'id')));
    }

    /** One message to a phone that never answers: tried four times, and given up. */
    private function oneThatFails(): void
    {
        $this->send(Audience::event('96BR'));
        for ($i = 0; $i < 4; $i++) {
            $this->work();
            $this->ahead += 6 * self::MINUTE;
        }
    }

    private function failures(int $phone): int
    {
        return (int) $this->rows('SELECT falhas FROM push_aparelho WHERE id = ?', [$phone])[0]['falhas'];
    }

    /**
     * SITUATION: a phone's push service fails at every message.
     * EXPECTED: ten messages in one day delete nobody: the service may be
     * down. When it has been failing for more than two days, the phone goes.
     */
    public function testAPhoneThatAlwaysFailsIsDeleted(): void
    {
        $phone = $this->phones->phone($this->con, 'down', [['96BR', 0]]);
        $clean = fn(): array => (new Cleanup($this->con, $this->now()))->run();
        for ($i = 1; $i <= 10; $i++) {
            $this->oneThatFails();
            $this->assertSame($i, $this->failures($phone));
        }
        $clean();
        $this->assertTrue($this->exists($phone), 'an afternoon is not enough');
        $this->ahead += 2 * self::DAY;
        $waiting = $this->send(Audience::event('96BR'));
        $this->work();
        $clean();
        $this->assertTrue($this->exists($phone), 'a message is on its way');
        $this->con->exec("DELETE FROM push_mensagem WHERE id = $waiting");
        $clean();
        $this->assertFalse($this->exists($phone));
    }

    /** One message that arrives, or a new address from its browser, and the count starts again. */
    public function testAPhoneThatAnswersStartsAgain(): void
    {
        $phone = $this->phones->phone($this->con, 'down', [['96BR', 0]]);
        $this->oneThatFails();
        $this->assertSame(1, $this->failures($phone));
        $this->con->exec("UPDATE push_aparelho SET endereco = REPLACE(endereco, '/down/', '/ok/'), falhas = 9 WHERE id = $phone");
        $this->send(Audience::event('96BR'));
        $this->work();
        $this->assertSame([['falhas' => 0, 'falha_desde' => null]], $this->rows('SELECT falhas, falha_desde FROM push_aparelho WHERE id = ?', [$phone]));
    }

    /** What was tried and became late counts as well; what was never tried does not. */
    public function testALateMessageCountsWhenItWasTried(): void
    {
        $tried = $this->phones->phone($this->con, 'down', [['96BR', 0]]);
        $this->send(Audience::event('96BR'), lastsMs: 15 * self::SECOND);
        $this->work();
        $never = $this->phones->phone($this->con, 'down', [['96BR', 7]]);
        $this->send(Audience::teams('96BR', [7]), lastsMs: 15 * self::SECOND);
        $outbox = new Outbox($this->con, PushWorld::settings(), $this->now(...));
        $outbox->expand(Kind::GENERAL->priority());
        $this->ahead += self::MINUTE;
        $outbox->sweep();
        $this->assertSame([1, 0], [$this->failures($tried), $this->failures($never)]);
        $this->assertSame([], $this->rows('SELECT * FROM push_envio WHERE aparelho_id IN (?, ?)', [$tried, $never]));
    }

    /** Pretending that it is 2100 would clean the whole database, not only this test's part. */
    private function inATransactionThatIsUndone(callable $test): void
    {
        $this->con->beginTransaction();
        try {
            $test();
        } finally {
            $this->con->rollBack();
        }
    }
}
