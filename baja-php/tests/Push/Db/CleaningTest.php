<?php
declare(strict_types=1);

namespace Baja\Tests\Push\Db;

use Baja\Push\Audience;
use Baja\Push\Cleanup;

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
