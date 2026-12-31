<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\ResultadoOficial;

use Baja\ResultadoOficial\Difference;
use Baja\ResultadoOficial\DifferenceKind;
use Baja\ResultadoOficial\KnownDifferences;
use Baja\ResultadoOficial\Loading\FormatOne;
use PHPUnit\Framework\TestCase;

/** What the loading of old events needs and no database: is a text in format 1, and is a difference known. */
final class LoadingTest extends TestCase
{
    /** What the app itself saves is in format 1: if a sample does not pass, the check is wrong, not the sample. */
    public function testTheSamplesOfFormatOneOpen(): void
    {
        $text = static fn(string $name): array => json_decode((string) file_get_contents(__DIR__ . "/formats/1.$name.saved.json"), true);
        $this->assertNull(FormatOne::wrongInTable($text('tabela.25SU_GER')));
        $this->assertNull(FormatOne::wrongInTable($text('tabela.22NE_SUS')));
        $this->assertNull(FormatOne::wrongInBracket($text('chave.23SU_SPR')));
        $withoutTeams = array_map(static fn(array $category): array => array_diff_key($category, ['teams' => 0, 'plain_text' => 0]), $text('premiacao.26BR_PRE')['categories']);
        $this->assertNull(FormatOne::wrongInCategories($withoutTeams));
    }

    public function testWhatDoesNotOpen(): void
    {
        $bracket = json_decode((string) file_get_contents(__DIR__ . '/formats/1.chave.23SU_SPR.saved.json'), true);
        $bracket['rounds'][0]['matches'][0]['slots'][0] = ['type' => 'new'];
        $this->assertStringContainsString('is of no known type', (string) FormatOne::wrongInBracket($bracket));
        $table = json_decode((string) file_get_contents(__DIR__ . '/formats/1.tabela.22NE_SUS.saved.json'), true);
        $table['rows'][0]['position'] = '1';
        $this->assertSame('the position of row 1 is not a whole number', FormatOne::wrongInTable($table));
        array_pop($table['rows'][1]['cells']);
        $table['rows'][0]['position'] = 1;
        $this->assertSame('row 2 has not one cell for each column', FormatOne::wrongInTable($table));
        foreach (['text', null, []] as $body) {
            $this->assertNotNull(FormatOne::wrongInTable($body));
            $this->assertNotNull(FormatOne::wrongInBracket($body));
        }
        $this->assertNotNull(FormatOne::wrongInCategories('text'));
    }

    public function testKnownDifferences(): void
    {
        $of = static fn(string $what): Difference => new Difference(DifferenceKind::Result, 'tabela/19SU_X', $what);
        $known = KnownDifferences::of(['A warning somebody accepted', ...KnownDifferences::toWarnings([$of('car 1, "Idade": 20 -> 27')], [$of('car 2: new')])]);
        $this->assertSame([], $known->newInStored([$of('car 1, "Idade": 20 -> 27')]));
        // The same place, another day.
        $this->assertSame([], $known->newInStored([$of('car 1, "Idade": 20 -> 28')]));
        $this->assertCount(1, $known->newInStored([$of('car 3, "Idade": 20 -> 27')]));
        $this->assertCount(1, $known->newInStored([$of('car 2: new')]), 'It was known of a new calculation, not of what is stored.');
        $this->assertSame([], $known->newInRecalculated([$of('car 2: new')]));
    }
}
