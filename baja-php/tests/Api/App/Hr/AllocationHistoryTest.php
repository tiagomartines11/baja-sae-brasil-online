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

    /** Presses the button. $seen: what the page had on the screen, null for what is true now. */
    private function write(?string $seen = null, ?Caller $who = null): Answer
    {
        $seen ??= $this->preview()['mark'];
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
        $this->assertRefused(409, 'not_possible_now', $this->write());
        $this->assertSame(0, $this->facts());

        $this->clock->moveTo('2099-03-22 08:00:00');
        $this->assertNull($this->preview()['cannot']);
        // The page was opened before a colleague changed something: it said something else.
        $this->assertRefused(409, 'out_of_date', $this->write('older'));
        $this->assertSame(0, $this->facts());
        $done = $this->write();
        $this->assertSame([200, 2, 0, 2], [$done->status, $done->body['written'], $done->body['new'], $done->body['same']], (string) json_encode($done->body));
        $this->assertSame([0, 2], [$this->write()->body['written'], $this->facts()], 'again writes nothing twice');
    }

    /** Whoever only prepares sees the numbers, and does not write them. */
    public function testWhoMayWrite(): void
    {
        $this->withPlace(['Ana' => null]);
        $this->put('Ana', $this->line('projeto', self::WED));
        $this->clock->moveTo('2099-03-22 08:00:00');
        $manager = $this->with('volunteer_manager');
        $this->assertSame([1, false], [$this->preview($manager)['new'], $this->preview($manager)['may_write']]);
        $this->assertRefused(403, 'forbidden', $this->write(null, $manager));
        $this->assertSame(0, $this->facts());
    }

    /**
     * Ana came, Bia did not, and nobody marked Caio. The page says so before
     * anything is written. A mark made after the page was opened makes it old,
     * even when the numbers are the same: Ana absent and Bia present.
     */
    public function testWithMarks(): void
    {
        $this->withPlace(['Ana' => null, 'Bia' => null, 'Caio' => null]);
        $line = $this->line('projeto', self::WED, 3);
        foreach (['Ana', 'Bia', 'Caio'] as $name) {
            $this->put($name, $line);
        }
        $this->clock->moveTo('2099-03-22 08:00:00');
        $mark = fn(string $name, string $mark, ?string $seen = null) => $this->s->presencas->marcar($this->rodada, self::WED, [['candidatura_id' => $this->people[$name], 'atividade_id' => $this->activity('projeto'), 'marca' => $mark, 'vista' => $seen]], $this->rh->user);
        $mark('Ana', 'veio');
        $mark('Bia', 'faltou');
        $numbers = fn(): array => array_map(fn(string $k): int => $this->preview()[$k], ['new', 'changed', 'present', 'absent', 'unmarked']);
        $page = $this->preview();
        $this->assertSame([[2, 0, 1, 1, 1], '2099-03-23'], [$numbers(), $page['leaders_until']]);

        $mark('Ana', 'faltou', 'veio');
        $mark('Bia', 'veio', 'faltou');
        $this->assertSame([2, 0, 1, 1, 1], $numbers());
        $this->assertRefused(409, 'out_of_date', $this->write($page['mark']));

        $this->assertSame([2, 0], array_values(array_intersect_key($this->write()->body, ['written' => 0, 'corrected' => 0])));
        $mark('Bia', 'faltou', 'veio');
        $this->assertSame([0, 1, 0, 2, 1], $numbers());
        $this->assertSame([0, 1], array_values(array_intersect_key($this->write()->body, ['written' => 0, 'corrected' => 0])));
        $this->assertSame(1, $this->facts(), 'only Caio, as allocated');
    }
}
