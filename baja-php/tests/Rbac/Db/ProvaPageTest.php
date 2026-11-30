<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * juiz/prova.php, a prova's settings page, through the real page
 * (BAJAAPP-115).
 *
 * The page does two different things with one address:
 *   - prova.php?id=ZZA   edits the prova ZZA: prova.configure on that prova;
 *   - prova.php?nova=true creates a new prova in the event: prova.configure
 *     on the EVENT.
 * It used to choose the check by whether "id" was present. A request with
 * BOTH (nova=true&id=ZZA) was then checked on the prova ZZA, but created a
 * new prova in the event.
 */
#[Group('rbac')]
final class ProvaPageTest extends RbacPageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // "editor" may change one prova's settings, 96BR/ZZA, and nothing
        // else. No starting role is like that; a custom role is.
        $this->createRole('zz_prova_editor', [ScopeType::PROVA], [Permission::PROVA_CONFIGURE]);
        $this->giveDirectly($this->user('editor'), 'zz_prova_editor', ScopeNode::prova('96BR', 'ZZA'));
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));
    }

    private function provaExists(string $prova): bool
    {
        return $this->value('SELECT COUNT(*) FROM prova WHERE evento_id = ? AND prova_id = ?', ['96BR', $prova]) > 0;
    }

    /** The "new prova" form, filled in. */
    private function newProvaForm(string $provaId): array
    {
        return ['act' => 'Salvar', 'prova_id' => $provaId, 'nome' => 'Prova nova', 'params' => '{}'];
    }

    /**
     * SITUATION: the review's reproduction. "editor" (settings of 96BR/ZZA
     * only) opens the new prova form, then sends it with id=ZZA added.
     * USED TO: refuse the form, but CREATE the prova ZZQ when id=ZZA came
     * along, because the check was then made on ZZA.
     * EXPECTED: both refused; no prova ZZQ.
     */
    public function testCreatingAProvaIsCheckedOnTheEventWhateverIdSays(): void
    {
        $form = $this->openAs('editor', '96BR', 'prova.php', ['nova' => 'true']);
        $this->assertSame(Authorization::REFUSAL, trim($form['body']));

        $sent = $this->submitAs('editor', '96BR', 'prova.php', ['nova' => 'true', 'id' => 'ZZA'], $this->newProvaForm('ZZQ'));

        $this->assertSame(Authorization::REFUSAL, trim($sent['body']));
        $this->assertFalse($this->provaExists('ZZQ'), 'no prova was created');
    }

    /** The editor still edits their own prova: the fix does not take that away. */
    public function testTheEditorStillOpensTheirOwnProva(): void
    {
        $page = $this->openAs('editor', '96BR', 'prova.php', ['id' => 'ZZA']);

        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('Deletar Prova', $page['body']);
    }

    /** Somebody with prova.configure on the event does create it, id or not. */
    public function testAnEventManagerCreatesAProva(): void
    {
        $sent = $this->submitAs('evt', '96BR', 'prova.php', ['nova' => 'true', 'id' => 'ZZA'], $this->newProvaForm('ZZQ'));

        $this->assertSame(302, $sent['status']);
        $this->assertTrue($this->provaExists('ZZQ'));
    }

    /**
     * SITUATION: the event manager deletes the prova ZZB, where Joana is a
     * judge.
     * EXPECTED: the prova is gone and Joana's grant on it is revoked, in
     * the audit trail with the prova.delete row (see NodeLifecycleTest).
     */
    public function testDeletingAProvaRevokesItsGrants(): void
    {
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZB'));

        $deleted = $this->submitAs('evt', '96BR', 'prova.php', ['id' => 'ZZB'], ['act' => 'Deletar Prova']);

        $this->assertSame(302, $deleted['status']);
        $this->assertFalse($this->provaExists('ZZB'));
        $this->assertNotNull($this->grantRows('joana')[0]['revoked_at']);
        $actions = array_column(array_filter($this->auditRows(), fn($r) => $r['scope_id'] === '96BR/ZZB'), 'action');
        $this->assertSame(['revoke', 'prova.delete'], array_values($actions));
    }
}
