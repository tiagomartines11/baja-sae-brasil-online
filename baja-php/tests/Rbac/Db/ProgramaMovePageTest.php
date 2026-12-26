<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The confirmation juiz/admin_programas.php shows before moving a program
 * under another one (BAJAAPP-115), through the real page.
 *
 * The test makes programs of its own, so as not to move the real ones:
 *
 *     platform
 *       ZZRB_TOP            1 active grant on it
 *         ZZRB_MID          2 active grants on it
 *           ZZRB_LEAF       the one that moves
 *       ZZRB_OTHER          no grants
 *
 * ZZRB_LEAF moves from under ZZRB_MID to under ZZRB_OTHER.
 *
 * USED TO: name only ZZRB_MID (the old parent) as losing access, with no
 * counts. But ZZRB_TOP's grants stop reaching ZZRB_LEAF too.
 * EXPECTED: losing ZZRB_MID (2) and ZZRB_TOP (1); gaining ZZRB_OTHER (0).
 */
#[Group('rbac')]
final class ProgramaMovePageTest extends RbacPageTestCase
{
    private const PROGRAMS = ['ZZRB_LEAF', 'ZZRB_MID', 'ZZRB_TOP', 'ZZRB_OTHER'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->removePrograms();
        $insert = $this->con->prepare('INSERT INTO programa (programa_id, parent_id, nome, ordem, ativo) VALUES (?, ?, ?, 99, 1)');
        $insert->execute(['ZZRB_TOP', null, 'Teste topo']);
        $insert->execute(['ZZRB_OTHER', null, 'Teste outro']);
        $insert->execute(['ZZRB_MID', 'ZZRB_TOP', 'Teste meio']);
        $insert->execute(['ZZRB_LEAF', 'ZZRB_MID', 'Teste folha']);
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->giveDirectly($this->user('ana'), 'program_manager', ScopeNode::programa('ZZRB_TOP'));
        $this->giveDirectly($this->user('bia'), 'program_manager', ScopeNode::programa('ZZRB_MID'));
        $this->giveDirectly($this->user('caio'), 'certificate_manager', ScopeNode::programa('ZZRB_MID'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->removePrograms();
    }

    private function removePrograms(): void
    {
        // Children first: a program's parent must exist.
        foreach (self::PROGRAMS as $code) {
            $this->con->prepare('DELETE FROM programa WHERE programa_id = ?')->execute([$code]);
        }
    }

    public function testTheConfirmationListsEveryPlaceThatLosesAccessWithItsGrants(): void
    {
        $asked = $this->submitAs('admin', '96BR', 'admin_programas.php', ['id' => 'ZZRB_LEAF', 'act' => 'update'], [
            'nome' => 'Teste folha', 'parent_id' => 'ZZRB_OTHER', 'ordem' => '99', 'ativo' => '1',
        ]);

        $this->assertSame(200, $asked['status']);
        $body = html_entity_decode($asked['body']);
        $this->assertStringContainsString('Passam a alcançar o programa ZZRB_LEAF e os seus eventos: os papéis dados em programa ZZRB_OTHER (nenhum papel ativo lá agora).', $body);
        $this->assertStringContainsString('Deixam de alcançar o programa ZZRB_LEAF e os seus eventos: os papéis dados em programa ZZRB_MID (2 papéis ativos lá agora).', $body);
        $this->assertStringContainsString('Deixam de alcançar o programa ZZRB_LEAF e os seus eventos: os papéis dados em programa ZZRB_TOP (1 papel ativo lá agora).', $body,
            'the old parent\'s own parent loses access too');
        $this->assertSame('ZZRB_MID', $this->value("SELECT parent_id FROM programa WHERE programa_id = 'ZZRB_LEAF'"), 'nothing saved before confirming');
    }
}
