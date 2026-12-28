<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Fila\QueueView;
use Baja\Tests\Support\WritableTestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * The queues of past events, as the development database has them: 1211 real
 * numbers of 23SE, 24BR, 25BR and 26BR.
 *
 * EXPECTED: each opens, and shows the same line and the same called number
 * that the old public page showed. The old rules are repeated below, in SQL,
 * so that this says what "the same" means after that page is gone.
 *
 * TWO DIFFERENCES, both agreed. The old page did not know which number was
 * called last: it showed the one before the first in line. The new one shows
 * the last that was really called.
 *   24BR queue 1   312 → 314: 314 was called and 313 is still in line
 *   24BR queue 2   1 → none: 1 gave up, and nobody was ever called
 */
final class PastQueuesTest extends TestCase
{
    private const DIFFERENT = ['24BR/1' => [312, 314], '24BR/2' => [1, null]];

    public function testThePastQueuesShowTheSame(): void
    {
        if (($why = WritableTestDatabase::whyUnavailable()) !== null) {
            $this->markTestSkipped($why);
        }
        $con = WritableTestDatabase::propel();
        $view = new QueueView($con);
        $events = "('23SE', '24BR', '24SE', '25BR', '26BR')";
        $this->assertSame(1211, (int) $con->query("SELECT COUNT(*) FROM senha WHERE evento_id IN $events")->fetchColumn());

        $queues = $con->query("SELECT evento_id, fila_id FROM fila WHERE evento_id IN $events ORDER BY 1, 2")->fetchAll(PDO::FETCH_NUM);
        $this->assertCount(8, $queues);
        $differences = [];
        foreach ($queues as [$event, $queue]) {
            $column = static fn(string $sql): array => array_map('intval', $con->query(sprintf($sql, "evento_id = '$event' AND fila_id = $queue"))->fetchAll(PDO::FETCH_COLUMN));
            $line = $column('SELECT senha FROM senha WHERE %s AND status = 0 ORDER BY senha');
            $all = $column('SELECT senha FROM senha WHERE %s ORDER BY senha');
            $oldCalled = $line !== [] ? $line[0] - 1 : (end($all) ?: 0);

            $shown = $view->publicly($event, (int) $queue);

            $this->assertSame($line, array_column($shown['waiting'], 'number'), "$event/$queue: the line");
            foreach ($shown['waiting'] as $waiting) {
                $this->assertNotNull($waiting['team'], "$event/$queue: every car has its team");
            }
            $newCalled = $shown['called']['number'] ?? null;
            if (($newCalled ?? 0) !== $oldCalled) {
                $differences["$event/$queue"] = [$oldCalled, $newCalled];
            }
        }
        $this->assertSame(self::DIFFERENT, $differences);
    }
}
