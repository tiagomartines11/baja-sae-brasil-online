<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\Importacao\OutrasAreas;
use PHPUnit\Framework\TestCase;

/**
 * The areas of expertise that are not in our list, from a spreadsheet to one
 * text (BAJAAPP-173).
 *
 * WHY IT MATTERS
 *
 * The old form had "Outro", and people wrote what they liked there. That text
 * goes to their own profile, where they and HR read it. It should look like
 * something they would have written: no area twice, and none cut in half.
 */
final class OutrasAreasTest extends TestCase
{
    /** Two answers in one cell, and one of them again in other letters. The first way it was written stays. */
    public function testEachAreaOnce(): void
    {
        $this->assertSame(['Solda, Robótica', true], OutrasAreas::juntar(['Solda', ' Robótica ', 'robotica', 'SOLDA'], 200));
    }

    /** The spreadsheet may separate the areas with ";", and one of them may have a comma of its own. */
    public function testACommaInsideAnAnswerSeparatesToo(): void
    {
        $this->assertSame(['Solda, pintura, Robótica', true], OutrasAreas::juntar(['Solda, pintura', 'Pintura,,Robótica'], 200));
    }

    public function testNothingIsAnEmptyText(): void
    {
        $this->assertSame(['', true], OutrasAreas::juntar([], 200));
        $this->assertSame(['', true], OutrasAreas::juntar([' ', ','], 200));
    }

    /**
     * With room for 14 letters:
     *
     *     Solda, Pintura              14 letters: all of it
     *     Solda, Pinturas             the second one does not fit, so it is left out whole
     *     Solda de tubos finos        one long answer: cut between two words
     *     Eletroeletrônica            one long word: there is no better place to cut it
     */
    public function testWhatDoesNotFit(): void
    {
        $this->assertSame(['Solda, Pintura', true], OutrasAreas::juntar(['Solda', 'Pintura'], 14));
        $this->assertSame(['Solda, Pintura', false], OutrasAreas::juntar(['Solda', 'Pintura', 'Robótica'], 14));
        $this->assertSame(['Solda', false], OutrasAreas::juntar(['Solda', 'Pinturas'], 14));
        $this->assertSame(['Solda de tubos', false], OutrasAreas::juntar(['Solda de tubos finos'], 14));
        $this->assertSame(['Eletroeletrôni', false], OutrasAreas::juntar(['Eletroeletrônica'], 14));
    }
}
