<?php
declare(strict_types=1);

namespace Baja\Tests\Fila\Db;

use Baja\Fila\QueueSettings;
use Baja\Fila\Refused;
use Baja\Rbac\NodeLifecycle;
use Baja\Rbac\Scope\ScopeNode;

/** Creating, changing and deleting the queues of an event. */
final class SettingsTest extends FilaDbTestCase
{
    private QueueSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = new QueueSettings($this->con, $this->clock);
    }

    private function lifecycle(): NodeLifecycle
    {
        return new NodeLifecycle($this->con, $this->rbac->granting, $this->rbac->audit, $this->clock);
    }

    /**
     * SITUATION: a new queue is made with what the form starts with.
     * EXPECTED: closed, swapping allowed, one number per car, two minutes to
     * arrive; the next free id; a line in its history.
     */
    public function testANewQueue(): void
    {
        $values = ['name' => 'Inspeção de freios'] + QueueSettings::defaults();
        $this->assertSame([], QueueSettings::validate($values));
        $id = $this->settings->create(self::EVENT, $values, $this->ana);
        $this->assertSame(3, $id);
        $read = $this->settings->read(self::EVENT, $id);
        unset($read['seen']);
        $this->assertSame(['name' => 'Inspeção de freios', 'mode' => 'closed', 'allows_swap' => true, 'allows_multiple' => false, 'wait_seconds' => 120],
            array_intersect_key($read, array_flip(['name', 'mode', 'allows_swap', 'allows_multiple', 'wait_seconds'])));
        $this->assertSame('criou', $this->rows("SELECT acao FROM fila_historico WHERE evento_id = '96BR' AND fila_id = 3")[0]['acao']);
    }

    /**
     * SITUATION: queue 2 is deleted and another one is created.
     * EXPECTED: the new one is 3, not 2.
     * WHY: a team's access is written with the queue's id. A new queue with an
     * old id would open to the teams of the old one.
     */
    public function testTheIdOfADeletedQueueIsNotUsedAgain(): void
    {
        $this->giveDirectly($this->user('manager'), 'queue_manager', ScopeNode::fila(self::EVENT, 2));
        $this->settings->delete(self::EVENT, 2, $this->ana, $this->lifecycle());
        $this->assertNull($this->settings->read(self::EVENT, 2));
        $this->assertNotNull($this->grantRows('manager')[0]['revoked_at'], 'its manager is not one any more');
        $this->assertSame(3, $this->settings->create(self::EVENT, ['name' => 'Outra'] + QueueSettings::defaults(), $this->ana));
    }

    /** A queue that gave numbers is a record of who was attended: it cannot be deleted. */
    public function testAQueueWithNumbersIsNotDeleted(): void
    {
        $this->take(10);
        $this->giveDirectly($this->user('manager'), 'queue_manager', ScopeNode::fila(self::EVENT, 1));
        $this->assertRefused(Refused::HAS_NUMBERS, fn() => $this->settings->delete(self::EVENT, 1, $this->ana, $this->lifecycle()));
        $this->assertNull($this->grantRows('manager')[0]['revoked_at'], 'and its manager still is one');
    }

    /**
     * SITUATION: the volunteers' people work at queue 1: one of their
     * activities, "Fila de teste", points at it. Ana deletes the queue.
     * EXPECTED: refused, with a sentence that names the activity, and nothing
     * changes: the queue, its manager and its history are as they were.
     * WHY: the reason comes from the volunteers' code as another kind of
     * refusal. Not translated here, Ana would only read "Erro interno".
     */
    public function testAQueueTheVolunteersUseIsNotDeleted(): void
    {
        $this->giveDirectly($this->user('manager'), 'queue_manager', ScopeNode::fila(self::EVENT, 1));
        $this->volunteersUse(1);
        $refused = $this->assertRefused(Refused::IN_USE, fn() => $this->settings->delete(self::EVENT, 1, $this->ana, $this->lifecycle()));
        $this->assertStringContainsString('atividade "Fila de teste"', $refused->getMessage());
        $this->assertNotNull($this->settings->read(self::EVENT, 1));
        $this->assertNull($this->grantRows('manager')[0]['revoked_at'], 'its manager still is one');
        $this->assertSame([], $this->rows("SELECT acao FROM fila_historico WHERE evento_id = '96BR'"));
    }

    /**
     * SITUATION: Ana and Bruno open the settings together. Ana closes the
     * queue; Bruno, still seeing it open, changes the name.
     * EXPECTED: Bruno is refused. Saved as he saw it, his change would have
     * opened the queue again.
     */
    public function testTwoPeopleChangingTheSettings(): void
    {
        $both = $this->settings->read(self::EVENT, 1);
        $this->settings->update(self::EVENT, 1, ['mode' => 'closed'] + $both, $both['seen'], $this->ana);
        $this->assertRefused(Refused::CHANGED, fn() => $this->settings->update(self::EVENT, 1, ['name' => 'Outro'] + $both, $both['seen'], $this->bruno));
        $this->assertSame('closed', $this->settings->read(self::EVENT, 1)['mode']);
    }

    /** A number taken while somebody edits the settings is no reason to refuse them. */
    public function testNumbersDoNotGetInTheWayOfSettings(): void
    {
        $read = $this->settings->read(self::EVENT, 1);
        $this->take(10);
        $this->settings->update(self::EVENT, 1, ['name' => 'Novo nome'] + $read, $read['seen'], $this->ana);
        $this->assertSame('Novo nome', $this->settings->read(self::EVENT, 1)['name']);
    }
}
