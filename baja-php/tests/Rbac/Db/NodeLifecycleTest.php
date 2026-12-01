<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\NodeLifecycle;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * Creating, moving and deleting events and provas, and what happens to the
 * grants on them (BAJAAPP-115, Baja\Rbac\NodeLifecycle).
 *
 * BACKGROUND
 *
 * Grants are stored as a place's type and id ("prova", "96BR/ZZB"), with
 * no link the database enforces. So when a prova was deleted, the grants
 * on it stayed. Two things then went wrong:
 *   - nobody could take them away: revoking checks the place exists, and
 *     it no longer did;
 *   - if a prova with the SAME id was created again later, the old grants
 *     came back to life on it: a judge of the deleted prova was a judge of
 *     the new one, which may even be in another program by then.
 * And none of creating, moving or deleting an event left any trace in the
 * audit trail, although where an event is decides who may do what in it.
 *
 * THE RULES NOW
 *
 *   - deleting an event, prova or queue revokes every grant on it and below it,
 *     in the same transaction, one audit row per grant;
 *   - creating, moving and deleting each write their own audit row;
 *   - a grant on a place that no longer exists can be taken away by a
 *     holder of role.grant on the platform.
 */
#[Group('rbac')]
final class NodeLifecycleTest extends RbacDbTestCase
{
    private function lifecycle(): NodeLifecycle
    {
        return new NodeLifecycle($this->con, $this->rbac->granting, $this->rbac->audit, $this->clock);
    }

    /**
     * The audit rows about one place written by this test, oldest first,
     * as [action, details]. Only rows about this test's own users: rows of
     * earlier runs stay in the table (it is append-only).
     */
    private function auditOf(string $scopeType, string $scopeId): array
    {
        $rows = array_filter($this->auditRows(), fn($row) => $row['scope_type'] === $scopeType && $row['scope_id'] === $scopeId);
        return array_values(array_map(fn($row) => [$row['action'], json_decode((string) $row['details'], true)], $rows));
    }

    private function deleteProvaRow(string $evento, string $prova): void
    {
        $this->con->prepare('DELETE FROM prova WHERE evento_id = ? AND prova_id = ?')->execute([$evento, $prova]);
    }

    /**
     * SITUATION: the review's reproduction. Joana is a judge of 96BR/ZZB.
     * The prova is deleted. Later a new prova ZZB is created in 96BR.
     * USED TO: leave Joana's grant in place, unrevocable, and make her a
     * judge of the NEW prova.
     * EXPECTED: deleting revokes her grant (by the person deleting), with a
     * revoke audit row naming the deletion and a prova.delete row; the new
     * ZZB gives her nothing.
     */
    public function testDeletingAProvaRevokesItsGrantsAndTheyDoNotComeBack(): void
    {
        $this->giveDirectly($this->user('editor'), 'event_manager', ScopeNode::evento('96BR'));
        $joanasGrant = $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZB'));

        $revoked = $this->lifecycle()->deleteProva($this->user('editor'), '96BR', 'ZZB', fn() => $this->deleteProvaRow('96BR', 'ZZB'));

        $this->assertSame(1, $revoked);
        $row = $this->grantRows('joana')[0];
        $this->assertSame((string) $joanasGrant, (string) $row['grant_id']);
        $this->assertNotNull($row['revoked_at'], 'her grant is revoked');
        $this->assertSame((string) $this->user('editor'), (string) $row['revoked_by'], 'by the person who deleted the prova');
        $this->assertEquals([
            ['revoke', ['role' => 'judge', 'reason' => 'prova.delete']],
            ['prova.delete', ['revoked_grants' => 1]],
        ], $this->auditOf('prova', '96BR/ZZB'));

        // A new prova with the same id.
        $this->con->exec("INSERT INTO prova (evento_id, prova_id, nome) VALUES ('96BR', 'ZZB', 'Prova nova')");
        $this->newRequest();
        $this->assertFalse($this->can('joana', Permission::PROVA_ENTER_SCORES, ScopeNode::prova('96BR', 'ZZB')), 'the old grant gives nothing on the new prova');
    }

    /**
     * SITUATION: 96BR is deleted. People hold grants on the event, on one
     * of its provas, on one of its queues; someone else holds a grant on
     * another event, 96SE.
     * EXPECTED: the three grants in 96BR are revoked; the one on 96SE is
     * untouched; an evento.delete row says three went with it.
     */
    public function testDeletingAnEventRevokesTheGrantsOnItAndEverythingInIt(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('ana'), 'event_manager', ScopeNode::evento('96BR'));
        $this->giveDirectly($this->user('bea'), 'judge', ScopeNode::prova('96BR', 'ZZA'));
        $this->giveDirectly($this->user('caio'), 'queue_manager', ScopeNode::fila('96BR', 1));
        $this->giveDirectly($this->user('dora'), 'judge', ScopeNode::prova('96SE', 'ZZA'));

        $revoked = $this->lifecycle()->deleteEvento($this->user('admin'), '96BR', fn() => $this->con->exec("DELETE FROM evento WHERE evento_id = '96BR'"));

        $this->assertSame(3, $revoked);
        foreach (['ana', 'bea', 'caio'] as $who) {
            $this->assertNotNull($this->grantRows($who)[0]['revoked_at'], "$who's grant in 96BR is revoked");
        }
        $this->assertNull($this->grantRows('dora')[0]['revoked_at'], 'a grant in another event is not touched');
        $this->assertNull($this->grantRows('admin')[0]['revoked_at'], "the platform admin's grant, above the event, is not touched");
        $this->assertEquals([
            // Ana's grant was on the event itself, so its revoke row is about the event too.
            ['revoke', ['role' => 'event_manager', 'reason' => 'evento.delete']],
            ['evento.delete', ['revoked_grants' => 3]],
        ], $this->auditOf('evento', '96BR'));
        $this->assertEquals([['revoke', ['role' => 'judge', 'reason' => 'evento.delete']]], $this->auditOf('prova', '96BR/ZZA'));
    }

    /**
     * SITUATION: queue 2 of 96BR is deleted; Caio managed it, Dora manages
     * queue 1.
     * EXPECTED: Caio's grant is revoked, with a fila.delete row; Dora's,
     * on the other queue, is untouched.
     */
    public function testDeletingAQueueRevokesTheGrantsOnIt(): void
    {
        $this->giveDirectly($this->user('caio'), 'queue_manager', ScopeNode::fila('96BR', 2));
        $this->giveDirectly($this->user('dora'), 'queue_manager', ScopeNode::fila('96BR', 1));

        $revoked = $this->lifecycle()->deleteFila($this->user('caio'), '96BR', 2,
            fn() => $this->con->exec("DELETE FROM fila WHERE evento_id = '96BR' AND fila_id = 2"));

        $this->assertSame(1, $revoked);
        $this->assertNotNull($this->grantRows('caio')[0]['revoked_at']);
        $this->assertNull($this->grantRows('dora')[0]['revoked_at']);
        $this->assertEquals([
            ['revoke', ['role' => 'queue_manager', 'reason' => 'fila.delete']],
            ['fila.delete', ['revoked_grants' => 1]],
        ], $this->auditOf('fila', '96BR/2'));
    }

    /**
     * SITUATION: the delete itself fails (here, it throws on purpose).
     * EXPECTED: nothing happened at all: no grant revoked, no audit row.
     * The revokes and the delete are one transaction.
     */
    public function testWhenTheDeleteFailsNoGrantIsRevoked(): void
    {
        $this->giveDirectly($this->user('bea'), 'judge', ScopeNode::prova('96BR', 'ZZA'));

        try {
            $this->lifecycle()->deleteProva($this->user('bea'), '96BR', 'ZZA', fn() => throw new RuntimeException('the delete failed'));
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('the delete failed', $e->getMessage());
        }
        $this->assertNull($this->grantRows('bea')[0]['revoked_at']);
        $this->assertSame([], $this->auditOf('prova', '96BR/ZZA'));
    }

    /**
     * SITUATION: a grant left behind on a prova that no longer exists (from
     * before this fix, or written by hand). A program manager of BAJA and a
     * platform admin each try to take it away.
     * USED TO: be refused for everyone ("that place does not exist").
     * EXPECTED: the program manager is still refused: nobody below the
     * platform can be said to cover a place that is not in the tree. The
     * platform admin may, and the revoke is audited as usual.
     */
    public function testOnlyThePlatformMayRevokeAGrantOnAPlaceThatIsGone(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('baja'), 'program_manager', ScopeNode::programa('BAJA'));
        $orphan = $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZQ'));
        $this->newRequest();

        try {
            $this->rbac->granting->revoke($this->user('baja'), $orphan);
            $this->fail('A program manager revoked a grant on a place that does not exist.');
        } catch (GrantRefused $refused) {
            $this->assertSame(GrantRefused::UNKNOWN_NODE, $refused->reason);
        }

        $this->rbac->granting->revoke($this->user('admin'), $orphan);

        $this->assertNotNull($this->grantRows('joana')[0]['revoked_at']);
        $this->assertSame([['revoke', ['role' => 'judge']]], $this->auditOf('prova', '96BR/ZZQ'));
    }

    /**
     * SITUATION: an event is created, and later moved to another program.
     * EXPECTED: an evento.create row naming its program, and an evento.move
     * row naming where it left and where it went.
     */
    public function testCreatingAndMovingAnEventAreAudited(): void
    {
        // The event already exists in the made-up world; the "save" here
        // only stands for the page's own save. 96SE is in BAJA_SE (Baja
        // Sudeste, the regional program under BAJA).
        $this->lifecycle()->createEvento($this->user('ana'), '96SE', 'BAJA_SE', fn() => null);
        $this->lifecycle()->moveEvento($this->user('ana'), '96SE', 'BAJA_SE', 'AERO',
            fn() => $this->con->exec("UPDATE evento SET programa_id = 'AERO' WHERE evento_id = '96SE'"));

        $this->assertEquals([
            ['evento.create', ['programa_id' => 'BAJA_SE']],
            ['evento.move', ['from' => 'BAJA_SE', 'to' => 'AERO']],
        ], $this->auditOf('evento', '96SE'));
        $this->assertSame('AERO', $this->con->query("SELECT programa_id FROM evento WHERE evento_id = '96SE'")->fetchAll(PDO::FETCH_COLUMN)[0]);
    }
}
