<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * "Depois do evento": what each person did goes into their history, when
 * somebody presses the button.
 *
 * What is written for whom is tested in HistoricoAlocacaoTest. Here: the
 * numbers the page shows are the ones that are written, and who may.
 */
#[Group('voluntarios')]
final class AllocationHistoryTest extends AllocationApiTestCase
{
    private function preview(?Caller $who = null): array
    {
        return $this->get($who ?? $this->rh, "manage/volunteers/round/history?prog=ZZEXEMPLO&round={$this->rodada}")->body;
    }

    private function write(int $seen, ?Caller $who = null): Answer
    {
        return $this->manage($who ?? $this->rh, 'round/history/write', ['round' => $this->rodada, 'seen' => $seen]);
    }

    private function facts(): int
    {
        return (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_historico WHERE certeza = 'alocado' AND rodada_id = ?", [$this->rodada]);
    }

    /** Before the end nothing can be written. After it, HR writes what the page said. A second time there is nothing left. */
    public function testAfterTheEvent(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->put('Ana', $this->line('final', self::THU));
        $before = $this->preview();
        $this->assertSame([2, 0, 0, true], [$before['new'], $before['same'], $before['extra'], $before['may_write']]);
        $this->assertStringContainsString('ainda não terminou', $before['cannot']);
        $this->assertRefused(409, 'not_possible_now', $this->write(2));
        $this->assertSame(0, $this->facts());

        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->assertNull($this->preview()['cannot']);
        // The page was opened before a colleague changed the allocation: it said another number.
        $this->assertRefused(409, 'out_of_date', $this->write(1));
        $this->assertSame(0, $this->facts());
        $done = $this->write(2);
        $this->assertSame([200, 2, 0, 2], [$done->status, $done->body['written'], $done->body['new'], $done->body['same']], (string) json_encode($done->body));
        $this->assertSame([0, 2], [$this->write(0)->body['written'], $this->facts()], 'again writes nothing twice');
    }

    /** Whoever only prepares sees the numbers, and does not write them. */
    public function testWhoMayWrite(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->clock->moveTo('2099-03-22 08:00:00');
        $manager = $this->with('volunteer_manager');
        $this->assertSame([1, false], [$this->preview($manager)['new'], $this->preview($manager)['may_write']]);
        $this->assertRefused(403, 'forbidden', $this->write(1, $manager));
        $this->assertSame(0, $this->facts());
    }
}
