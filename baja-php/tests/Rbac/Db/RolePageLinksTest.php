<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * How someone who may give roles reaches the users page (BAJAAPP-116,
 * found on staging), through the real juiz start page (index.php) and the
 * users page (admin_usuarios.php).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * Since RBAC, more people than the platform admins may give roles: a head
 * judge on their prova, an event manager on their event. They do it on
 * admin_usuarios.php (the users) and admin_usuario.php (one user).
 *
 * WHAT USED TO BE WRONG
 *
 * The only link to admin_usuarios.php was on admin.php, the event's
 * administration, which only event managers may open. A head judge could
 * give roles but had no way to the page except typing its address. And
 * the users page's "Voltar" went to admin.php, which refused them.
 *
 * Now the start page shows "Papéis" to anyone who may give roles
 * somewhere, and "Voltar" goes back to the start page for those who cannot
 * open admin.php.
 */
#[Group('rbac')]
final class RolePageLinksTest extends RbacPageTestCase
{
    /** Does the page have a link to $href? */
    private static function linksTo(string $html, string $href): bool
    {
        return (bool) preg_match('#<a href="' . preg_quote($href, '#') . '"#', $html);
    }

    /**
     * SITUATION: "hj" is head judge of 96BR/ZZA only: they may give roles
     * there, but cannot open the event's administration.
     * EXPECTED: the start page links to the users page ("Papéis"), not to
     * admin.php; the users page's "Voltar" leads back to the start page.
     */
    public function testAHeadJudgeFindsTheRolesFromTheStartPage(): void
    {
        $this->giveDirectly($this->user('hj'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'));

        $start = $this->openAs('hj', '96BR', 'index.php');
        $this->assertTrue(self::linksTo($start['body'], 'admin_usuarios.php'), 'the "Papéis" link');
        $this->assertStringContainsString('>Papéis</a>', $start['body']);
        $this->assertFalse(self::linksTo($start['body'], 'admin.php'), 'no Administração: they cannot open it');

        $users = $this->openAs('hj', '96BR', 'admin_usuarios.php');
        $this->assertTrue(self::linksTo($users['body'], 'index.php'), '"Voltar" goes to the start page');
        $this->assertFalse(self::linksTo($users['body'], 'admin.php'));
    }

    /**
     * SITUATION: "evt" manages the event 96BR.
     * EXPECTED: both links on the start page; on the users page, "Voltar"
     * goes to the event's administration, where they came from.
     */
    public function testAnEventManagerGetsBothLinks(): void
    {
        $this->giveDirectly($this->user('evt'), 'event_manager', ScopeNode::evento('96BR'));

        $start = $this->openAs('evt', '96BR', 'index.php');
        $this->assertTrue(self::linksTo($start['body'], 'admin.php'));
        $this->assertTrue(self::linksTo($start['body'], 'admin_usuarios.php'));

        $users = $this->openAs('evt', '96BR', 'admin_usuarios.php');
        $this->assertTrue(self::linksTo($users['body'], 'admin.php'), '"Voltar" goes to the administration');
    }

    /**
     * SITUATION: "joana" is a judge of 96BR/ZZA: she enters scores but may
     * not give roles.
     * EXPECTED: no "Papéis" link: it would only lead to a refusal.
     */
    public function testAJudgeDoesNotSeeTheLink(): void
    {
        $this->giveDirectly($this->user('joana'), 'judge', ScopeNode::prova('96BR', 'ZZA'));

        $start = $this->openAs('joana', '96BR', 'index.php');
        $this->assertSame(200, $start['status']);
        $this->assertFalse(self::linksTo($start['body'], 'admin_usuarios.php'));
    }
}
