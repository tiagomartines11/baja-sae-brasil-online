<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Fila\Notices;
use Baja\Fila\Refused;
use Baja\Fila\Status;
use Baja\Site\OneSignalClient;
use Baja\Url;

/**
 * The phone notifications of a queue. A team subscribes to its car on the
 * results site; here the "phone" is $this->sent.
 *
 * There are two: "Sua vez está chegando", to the first five in line, and
 * "Cadê você?", to a car that is being waited for at the door.
 */
final class NoticesTest extends FilaDbTestCase
{
    /** What Notices::send() does after the answer went out. */
    private function send(): void
    {
        Notices::send($this->con, self::EVENT, self::QUEUE);
    }

    /** @return list<string> "vez 3" for each notice stored that was not cancelled, in order */
    private function inTable(string $state = ''): array
    {
        return array_map(
            static fn(array $row): string => $row['tipo'] . ' ' . $row['senha'],
            array_values(array_filter(
                $this->rows("SELECT * FROM fila_aviso WHERE evento_id = '96BR' AND fila_id = 1 ORDER BY id"),
                static fn(array $row): bool => $state === '' ? $row['estado'] !== 'cancelado' : $row['estado'] === $state
            ))
        );
    }

    /**
     * SITUATION: eight teams take numbers the night before. In the morning the
     * first car is attended.
     * EXPECTED: nothing at night. In the morning the next five (2 to 6) are
     * told, and with each car attended, one more.
     * WHY: telling somebody at 22:00 to go to the entrance would be wrong.
     */
    public function testTheNextFiveAreToldOnlyWhileCarsAreBeingCalled(): void
    {
        for ($car = 1; $car <= 8; $car++) {
            $this->take($car);
        }
        $this->assertSame([], $this->inTable());

        $this->set(1, Status::ATTENDED);
        $this->assertSame(['vez 2', 'vez 3', 'vez 4', 'vez 5', 'vez 6'], $this->inTable());
        $this->set(2, Status::ATTENDED);
        $this->assertContains('vez 7', $this->inTable());
        $this->assertNotContains('vez 8', $this->inTable());
    }

    /**
     * SITUATION: number 2 was told its turn is coming. It is then marked
     * absent by mistake and put back in the line.
     * EXPECTED: it is not told again by itself. The manager's button can.
     */
    public function testEachNumberIsToldOnceByItself(): void
    {
        $this->take(10);
        $this->take(20);
        $this->set(1, Status::ATTENDED);
        $this->send();
        $this->set(2, Status::ABSENT);
        $this->set(2, Status::WAITING);
        $this->send();
        $this->assertCount(1, $this->sent);

        $this->queues->notify(self::EVENT, self::QUEUE, 2, $this->seen(2));
        $this->send();
        $this->assertSame(1, $this->queues->notifyNext(self::EVENT, self::QUEUE));
        $this->send();
        $this->assertCount(3, $this->sent);
    }

    /**
     * SITUATION: car 10 is called to the door at 10:00:00 with two minutes.
     * EXPECTED: "Cadê você?" to who follows car 10 in this event, naming the
     * number, the queue and 10:02:00. Tapping it opens that queue in the app.
     */
    public function testACalledCarIsToldTheDeadline(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $this->send();
        $this->assertCount(1, $this->sent);
        $this->assertSame('⚠️ Cadê você?', $this->sent[0]['headings']['en']);
        $this->assertSame('Sua senha 1 da fila ICTS foi chamada. Você tem até as 10:02:00 para se apresentar na entrada da prova.', $this->sent[0]['contents']['en']);
        $this->assertSame('96BR_10', $this->sent[0]['filters'][0]['key']);
        $this->assertSame(Url::subdomain('app', '/fila?evt=96BR&fila=1'), $this->sent[0]['url']);
    }

    /**
     * SITUATION: a car is called and the manager undoes it before the notice
     * went out.
     * EXPECTED: the team is not told to come.
     */
    public function testANoticeThatIsNoLongerTrueIsNotSent(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $this->set(1, Status::WAITING);
        $this->send();
        $this->assertSame([], $this->sent);
    }

    /** A refused action tells nobody anything: its notice was never stored. */
    public function testARefusedActionSendsNothing(): void
    {
        $this->take(10);
        $old = $this->seen(1);
        $this->set(1, Status::ABSENT);
        $before = $this->inTable();
        $this->assertRefused(Refused::CHANGED, fn() => $this->queues->setStatus(self::EVENT, self::QUEUE, 1, Status::ATTENDED, $old, false, $this->ana));
        $this->assertSame($before, $this->inTable());
    }

    /**
     * SITUATION: OneSignal is down; then nobody is subscribed; then it works.
     * EXPECTED: the queue changed each time, and the manager's page says what
     * became of each notice.
     */
    public function testTheManagerSeesWhatWasNotDelivered(): void
    {
        $answers = [
            ['failed', static fn() => throw new \RuntimeException('timed out')],
            ['failed', static fn() => false],
            ['no_subscriber', static fn() => '{"id":"","errors":["All included players are not subscribed"]}'],
            ['sent', static fn() => '{"id":"abc"}'],
        ];
        foreach ($answers as $i => [$expected, $transport]) {
            OneSignalClient::useTransport($transport);
            $number = $this->take($i + 1);
            $this->set($number, Status::AT_DOOR);
            $before = $this->view->forManager(self::EVENT, self::QUEUE);
            $this->send();
            $after = $this->view->forManager(self::EVENT, self::QUEUE, $before['state']);
            $this->assertNotNull($after['content'], 'the page learns of it without the queue changing');
            $mine = array_values(array_filter($after['content']['notices'], static fn(array $n): bool => $n['number'] === $number && $n['kind'] === 'called'));
            $this->assertSame($expected, $mine[0]['state']);
        }
    }

    /**
     * SITUATION: the machine stopped between saving and sending, and somebody
     * presses something ten minutes later.
     * EXPECTED: the old notice is not sent late; it counts as failed, also on
     * the page before anybody tries.
     */
    public function testAnOldNoticeIsNotSentLate(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $this->con->exec("UPDATE fila_aviso SET criado_em = 1 WHERE evento_id = '96BR'");
        $this->assertSame('failed', $this->view->forManager(self::EVENT, self::QUEUE)['content']['notices'][0]['state']);
        $this->send();
        $this->assertSame([], $this->sent);
        $this->assertSame(['chamada 1'], $this->inTable('falhou'));
    }

    /** While one process is sending for a queue, a second one leaves at once and sends nothing twice. */
    public function testOnlyOneProcessSends(): void
    {
        $this->take(10);
        $this->set(1, Status::AT_DOOR);
        $other = \Baja\Tests\Support\WritableTestDatabase::separatePdo();
        $other->query("SELECT GET_LOCK('fila_aviso:96BR:1', 0)")->fetchAll();
        $this->send();
        $this->assertSame([], $this->sent);
        $other->query("SELECT RELEASE_LOCK('fila_aviso:96BR:1')")->fetchAll();
        $this->send();
        $this->assertCount(1, $this->sent);
    }
}
