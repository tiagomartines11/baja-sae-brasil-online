<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Programa;

use Baja\Programa\ProgramaTree;
use PHPUnit\Framework\TestCase;

/**
 * The tree of competition programs (BAJAAPP-11).
 *
 * BACKGROUND
 *
 * A program can sit under another one: the Fórum AeroDesign (AERO_FORUM)
 * is part of AeroDesign (AERO), and each regional Baja competition (Baja
 * Sul BAJA_SU, Baja Sudeste BAJA_SE, Baja Nordeste BAJA_NE) is part of
 * Baja SAE BRASIL (BAJA). The access rules that come next (RBAC,
 * BAJAAPP-12) read this tree to answer "does a permission given on AERO
 * reach an AERO_FORUM event?". So the tree decides who may do what, and a
 * mistake here is a security mistake:
 *
 *   - if "above" were too generous, a Baja SAE manager could reach
 *     AeroDesign events;
 *   - if it were too strict, AeroDesign managers would be locked out of
 *     the forum events they run, and Baja managers out of the regional
 *     events;
 *   - and a manager of one region must not reach another region, or the
 *     national event, just because they share the same parent.
 *
 * WHAT IS TESTED
 *
 * ProgramaTree on made-up trees, with no database: walking up (ancestors),
 * walking down (descendants), "is A at or above B", programs that do not
 * exist, and loops. A loop (A under B and B under A) cannot be stopped by
 * the database, and a walk that followed it would never finish, which
 * would hang the page that asked. Every walk must end, and list each
 * program once.
 */
final class ProgramaTreeTest extends TestCase
{
    /**
     * The program at the top decides whose site an event is on (BAJAAPP-96):
     * a regional Baja event is on Baja's. A program that is already at the
     * top is its own answer, and so is one nobody knows.
     */
    public function testTheTopOfABranch(): void
    {
        $tree = $this->realPrograms();

        $this->assertSame('BAJA', $tree->topOf('BAJA_SU'));
        $this->assertSame('BAJA', $tree->topOf('BAJA'));
        $this->assertSame('AERO', $tree->topOf('AERO_FORUM'));
        $this->assertSame('FORMULA', $tree->topOf('FORMULA'));
        $this->assertSame('NOPE', $tree->topOf('NOPE'));
        $this->assertSame('A', (new ProgramaTree(['A' => null, 'B' => 'A', 'C' => 'B']))->topOf('C'), 'more than one level up');
    }

    /**
     * The ten real programs, as the migration creates them. Read it as
     * "program => the program it sits under" (null: at the top).
     */
    private function realPrograms(): ProgramaTree
    {
        return new ProgramaTree([
            'BAJA' => null,
            'BAJA_SU' => 'BAJA',
            'BAJA_SE' => 'BAJA',
            'BAJA_NE' => 'BAJA',
            'AERO' => null,
            'AERO_FORUM' => 'AERO',
            'FORMULA' => null,
            'ELETROQUAD' => null,
            'H2' => null,
            'DRONE' => null,
        ]);
    }

    /** A deeper made-up tree: TOP > MID > LEAF, and TOP > OTHER. */
    private function threeLevels(): ProgramaTree
    {
        return new ProgramaTree([
            'TOP' => null,
            'MID' => 'TOP',
            'LEAF' => 'MID',
            'OTHER' => 'TOP',
        ]);
    }

    // --- The real programs ------------------------------------------------

    /** The forum is under AeroDesign, and nothing else is above it. */
    public function testTheForumSitsUnderAeroDesign(): void
    {
        $tree = $this->realPrograms();

        $this->assertSame(['AERO'], $tree->ancestorsOf('AERO_FORUM'));
        $this->assertSame(['AERO_FORUM'], $tree->descendantsOf('AERO'));
    }

    /**
     * Baja SAE BRASIL is at the top, and the only programs under it are the
     * three regional ones. In particular AeroDesign is not under it, so
     * whatever is given on BAJA never reaches an AERO event.
     *
     * descendantsOf() lists the programs in alphabetical order of their
     * code, which is why BAJA_NE comes first.
     */
    public function testBajaHasOnlyTheThreeRegionsBelowIt(): void
    {
        $tree = $this->realPrograms();

        $this->assertSame([], $tree->ancestorsOf('BAJA'));
        $this->assertSame(['BAJA_NE', 'BAJA_SE', 'BAJA_SU'], $tree->descendantsOf('BAJA'));
        $this->assertFalse($tree->isAtOrAbove('BAJA', 'AERO'));
        $this->assertFalse($tree->isAtOrAbove('BAJA', 'AERO_FORUM'));
    }

    /**
     * Each regional program sits directly under BAJA, so something given on
     * BAJA reaches it (and so its events), and nothing is below a region.
     */
    public function testEachRegionSitsUnderBaja(): void
    {
        $tree = $this->realPrograms();

        foreach (['BAJA_SU', 'BAJA_SE', 'BAJA_NE'] as $region) {
            $this->assertSame(['BAJA'], $tree->ancestorsOf($region), "$region is directly under BAJA, and nothing else is above it.");
            $this->assertSame([], $tree->descendantsOf($region), "Nothing is under $region.");
            $this->assertTrue($tree->isAtOrAbove('BAJA', $region), "BAJA reaches $region.");
        }
    }

    /**
     * A region reaches only itself: not BAJA above it (where the national
     * events are), not the other two regions beside it, and not anything
     * outside Baja.
     */
    public function testARegionReachesNeitherItsParentNorTheOtherRegions(): void
    {
        $tree = $this->realPrograms();

        $this->assertTrue($tree->isAtOrAbove('BAJA_SU', 'BAJA_SU'), 'A region is "at" itself.');
        $this->assertFalse($tree->isAtOrAbove('BAJA_SU', 'BAJA'), 'Baja Sul must not reach the national program.');
        $this->assertFalse($tree->isAtOrAbove('BAJA_SU', 'BAJA_SE'), 'Baja Sul must not reach Baja Sudeste.');
        $this->assertFalse($tree->isAtOrAbove('BAJA_SU', 'BAJA_NE'), 'Baja Sul must not reach Baja Nordeste.');
        $this->assertFalse($tree->isAtOrAbove('BAJA_SE', 'BAJA_SU'), 'Nor the other way round.');
        $this->assertFalse($tree->isAtOrAbove('BAJA_NE', 'AERO'), 'Nothing outside Baja either.');
    }

    /** "At or above" goes down the tree, never up: AERO covers the forum, the forum does not cover AERO. */
    public function testAtOrAboveOnlyLooksDownwards(): void
    {
        $tree = $this->realPrograms();

        $this->assertTrue($tree->isAtOrAbove('AERO', 'AERO_FORUM'));
        $this->assertTrue($tree->isAtOrAbove('AERO', 'AERO'), 'A program is "at" itself.');
        $this->assertFalse($tree->isAtOrAbove('AERO_FORUM', 'AERO'), 'The forum must not reach its parent.');
    }

    // --- Deeper trees -----------------------------------------------------

    /** Ancestors come nearest first, all the way to the top, and never include the program itself. */
    public function testAncestorsAreListedNearestFirst(): void
    {
        $tree = $this->threeLevels();

        $this->assertSame(['MID', 'TOP'], $tree->ancestorsOf('LEAF'));
        $this->assertSame(['TOP'], $tree->ancestorsOf('MID'));
        $this->assertSame([], $tree->ancestorsOf('TOP'));
    }

    /** Descendants include grandchildren, nearest first. */
    public function testDescendantsIncludeEveryLevelBelow(): void
    {
        $tree = $this->threeLevels();

        $this->assertSame(['MID', 'OTHER', 'LEAF'], $tree->descendantsOf('TOP'));
        $this->assertSame(['LEAF'], $tree->descendantsOf('MID'));
        $this->assertSame([], $tree->descendantsOf('LEAF'));
    }

    /**
     * Siblings do not cover each other: OTHER and MID are both under TOP,
     * but neither is above the other or anything under the other.
     */
    public function testSiblingsAreNotAboveEachOther(): void
    {
        $tree = $this->threeLevels();

        $this->assertFalse($tree->isAtOrAbove('OTHER', 'MID'));
        $this->assertFalse($tree->isAtOrAbove('OTHER', 'LEAF'));
        $this->assertFalse($tree->isAtOrAbove('MID', 'OTHER'));
        $this->assertTrue($tree->isAtOrAbove('TOP', 'LEAF'));
    }

    // --- Programs that do not exist -----------------------------------------

    /**
     * A program that is not in the tree has nothing above or below it, and
     * is never "at or above" anything, not even itself. Otherwise a typo in
     * a stored id could look like a valid place to give permissions.
     */
    public function testAnUnknownProgramIsNotAboveAnything(): void
    {
        $tree = $this->realPrograms();

        $this->assertFalse($tree->has('NOPE'));
        $this->assertSame([], $tree->ancestorsOf('NOPE'));
        $this->assertSame([], $tree->descendantsOf('NOPE'));
        $this->assertFalse($tree->isAtOrAbove('NOPE', 'NOPE'));
        $this->assertFalse($tree->isAtOrAbove('NOPE', 'BAJA'));
        $this->assertFalse($tree->isAtOrAbove('BAJA', 'NOPE'));
    }

    // --- Loops ----------------------------------------------------------------

    /** A under B and B under A: each walk ends, and lists each program once. */
    public function testATwoProgramLoopEnds(): void
    {
        $tree = new ProgramaTree(['A' => 'B', 'B' => 'A']);

        $this->assertSame(['B'], $tree->ancestorsOf('A'));
        $this->assertSame(['A'], $tree->ancestorsOf('B'));
        $this->assertSame(['B'], $tree->descendantsOf('A'));
    }

    /** A program that is its own parent. */
    public function testAProgramUnderItselfEnds(): void
    {
        $tree = new ProgramaTree(['SELF' => 'SELF']);

        $this->assertSame([], $tree->ancestorsOf('SELF'));
        $this->assertSame([], $tree->descendantsOf('SELF'));
        $this->assertTrue($tree->isAtOrAbove('SELF', 'SELF'));
    }

    /** A longer loop, reached from a program that hangs off it. */
    public function testALoopFurtherUpEnds(): void
    {
        $tree = new ProgramaTree([
            'LEAF' => 'X',
            'X' => 'Y',
            'Y' => 'Z',
            'Z' => 'X',
        ]);

        $this->assertSame(['X', 'Y', 'Z'], $tree->ancestorsOf('LEAF'));
        // X's children are LEAF and Z (in id order), then Z's child Y. Y's
        // child would be... X again, the start, so the walk stops there.
        $this->assertSame(['LEAF', 'Z', 'Y'], $tree->descendantsOf('X'));
    }
}
