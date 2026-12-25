<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac;

use Baja\Juiz\MudancaDeLugar;
use Baja\Rbac\Scope\ReparentEffect;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\TestCase;

/**
 * Who gains and who loses access when a place moves under another parent
 * (BAJAAPP-115): an event to another program, or a program under another.
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * A grant on a node reaches that node and everything below it. The real
 * programs are:
 *
 *     platform
 *       BAJA
 *       AERO
 *         AERO_FORUM
 *
 * So a grant on AERO reaches AERO_FORUM and its events.
 *
 * WHAT USED TO GO WRONG
 *
 * The program page's confirmation named only the OLD PARENT as losing
 * access. Moving AERO_FORUM's event to BAJA also takes it out of AERO's
 * reach (AERO is above AERO_FORUM, not above BAJA), and nobody was told.
 * And no count of affected grants was given.
 *
 * Here the counts come from a made-up table, not a database.
 */
final class ReparentEffectTest extends TestCase
{
    /** Active grants on each node, made up for these tests. */
    private const GRANTS = ['platform:' => 3, 'programa:BAJA' => 2, 'programa:AERO' => 4, 'programa:AERO_FORUM' => 1];

    private static function grantsOn(ScopeNode $node): int
    {
        return self::GRANTS[$node->key()] ?? 0;
    }

    private static function above(string ...$programas): array
    {
        return [...array_map(fn($p) => ScopeNode::programa($p), $programas), ScopeNode::platform()];
    }

    /**
     * SITUATION: an event of AERO_FORUM moves to BAJA.
     * EXPECTED: losing AERO_FORUM (1 grant) AND AERO above it (4); gaining
     * BAJA (2); the platform in neither (it is above both).
     */
    public function testTheOldParentsAncestorsLoseAccessToo(): void
    {
        $effect = ReparentEffect::between(self::above('AERO_FORUM', 'AERO'), self::above('BAJA'), self::grantsOn(...));

        $this->assertSame([['programa:AERO_FORUM', 1], ['programa:AERO', 4]], array_map(fn($l) => [$l['node']->key(), $l['grants']], $effect->losing));
        $this->assertSame([['programa:BAJA', 2]], array_map(fn($l) => [$l['node']->key(), $l['grants']], $effect->gaining));
    }

    /**
     * SITUATION: an event of AERO_FORUM moves to AERO itself (one level up).
     * EXPECTED: only AERO_FORUM loses; AERO was above it before and still is.
     */
    public function testANodeAboveBothIsInNeitherList(): void
    {
        $effect = ReparentEffect::between(self::above('AERO_FORUM', 'AERO'), self::above('AERO'), self::grantsOn(...));

        $this->assertSame(['programa:AERO_FORUM'], array_map(fn($l) => $l['node']->key(), $effect->losing));
        $this->assertSame([], $effect->gaining);
    }

    /** A program moved from the top (only the platform above) under BAJA: BAJA gains; nobody loses. */
    public function testFromTheTopOnlyTheNewParentGains(): void
    {
        $effect = ReparentEffect::between([ScopeNode::platform()], self::above('BAJA'), self::grantsOn(...));

        $this->assertSame([], $effect->losing);
        $this->assertSame(['programa:BAJA'], array_map(fn($l) => $l['node']->key(), $effect->gaining));
        $this->assertFalse($effect->changesNothing());
    }

    /** The words the pages show, one line per place, with the counts. */
    public function testTheConfirmationNamesEachPlaceAndItsGrants(): void
    {
        $effect = ReparentEffect::between(self::above('AERO_FORUM', 'AERO'), self::above('BAJA'), self::grantsOn(...));

        $this->assertSame([
            'Passam a alcançar o evento 26FA: os papéis dados em programa BAJA (2 papéis ativos lá agora).',
            'Deixam de alcançar o evento 26FA: os papéis dados em programa AERO_FORUM (1 papel ativo lá agora).',
            'Deixam de alcançar o evento 26FA: os papéis dados em programa AERO (4 papéis ativos lá agora).',
        ], MudancaDeLugar::linhas($effect, 'o evento 26FA'));
    }

    /** Nothing changes: the page says so rather than showing an empty list. */
    public function testNoChangeIsSaidInWords(): void
    {
        $effect = ReparentEffect::between(self::above('BAJA'), self::above('BAJA'), self::grantsOn(...));

        $this->assertTrue($effect->changesNothing());
        $this->assertSame(['Ninguém ganha nem perde acesso com essa mudança.'], MudancaDeLugar::linhas($effect, 'o evento 26BR'));
    }
}
