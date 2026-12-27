<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Notas;

use Baja\Notas\RollingEntries;
use PHPUnit\Framework\TestCase;

/**
 * How one entry of a rolling prova is named, so that a judge can correct or
 * remove exactly the one they see.
 *
 * In a rolling prova (penalties at the endurance, say) a car has a LIST of
 * entries, and none has a number. The id is its place in the list plus a
 * fingerprint of its content. These tests need no database: they work on the
 * values as they are stored.
 */
final class RollingEntriesTest extends TestCase
{
    private const FIRST = ['PTS' => 5.0, 'MOT' => 'Excesso', 'ts' => 1000];
    private const SECOND = ['PTS' => 10.0, 'MOT' => 'Bandeira', 'ts' => 2000];

    /** Two entries typed in the same second with the same values are still two: the place tells them apart. */
    public function testEveryEntryHasAnIdOfItsOwn(): void
    {
        $ids = array_keys(RollingEntries::of(['entries' => [self::FIRST, self::FIRST, self::SECOND]]));

        $this->assertCount(3, array_unique($ids));
        $this->assertMatchesRegularExpression('/^1-[0-9a-f]{12}$/', $ids[0]);
    }

    /** Reading the list again gives the same ids: the page and the server must agree on them. */
    public function testTheIdDependsOnlyOnThePlaceAndTheContent(): void
    {
        $values = ['entries' => [self::FIRST, self::SECOND]];
        $readAgain = json_decode((string)json_encode($values, JSON_PRESERVE_ZERO_FRACTION), true);

        $this->assertSame(array_keys(RollingEntries::of($values)), array_keys(RollingEntries::of($readAgain)));
    }

    /** The spreadsheet can rewrite an entry without raising the car's version. Its id changes, so an old one finds nothing. */
    public function testAChangedEntryHasAnotherId(): void
    {
        $id = array_key_first(RollingEntries::of(['entries' => [self::FIRST]]));

        $this->assertArrayNotHasKey($id, RollingEntries::of(['entries' => [['PTS' => 6.0] + self::FIRST]]));
    }

    /**
     * Ana has the first entry open. Meanwhile somebody corrects it, or
     * removes one before it. Ana must be shown what THAT entry holds now,
     * and be told that it is gone only when it is.
     */
    public function testAnEntryIsFoundAgainAfterTheListChanged(): void
    {
        $third = ['ts' => 3000] + self::FIRST;
        $id = array_keys(RollingEntries::of(['entries' => [self::FIRST, self::SECOND, $third]]))[1];
        $corrected = ['PTS' => 99.0] + self::SECOND;
        $idOf = static fn(array $list, int $place): string => array_keys(RollingEntries::of(['entries' => $list]))[$place];

        $this->assertSame($id, RollingEntries::find(['entries' => [self::FIRST, self::SECOND]], $id), 'nothing happened to it');
        $this->assertSame($idOf([self::SECOND, $third], 0), RollingEntries::find(['entries' => [self::SECOND, $third]], $id), 'one before it was removed');
        $this->assertSame($idOf([self::FIRST, $corrected, $third], 1), RollingEntries::find(['entries' => [self::FIRST, $corrected, $third]], $id), 'it was corrected');
        $this->assertNull(RollingEntries::find(['entries' => [self::FIRST, $third]], $id), 'it was removed');
    }

    /** Two judges punish the same car in the same second. The second entry gets the next free one, or nothing could tell them apart. */
    public function testTwoEntriesOfACarNeverHaveTheSameTime(): void
    {
        $values = [];
        for ($i = 0; $i < 3; $i++) {
            $values = RollingEntries::add($values, self::FIRST);
        }

        $this->assertSame([1000, 1001, 1002], array_column($values['entries'], 'ts'));
    }

    public function testCorrectingChangesOnlyThatEntry(): void
    {
        $values = ['entries' => [self::FIRST, self::SECOND]];
        $corrected = ['PTS' => 7.0] + self::FIRST;

        $after = RollingEntries::replace($values, array_key_first(RollingEntries::of($values)), $corrected);

        $this->assertSame(['entries' => [$corrected, self::SECOND]], $after);
    }

    public function testRemovingLeavesTheOthersInOrder(): void
    {
        $values = ['entries' => [self::FIRST, self::SECOND, self::FIRST]];

        $after = RollingEntries::remove($values, array_keys(RollingEntries::of($values))[1]);

        $this->assertSame(['entries' => [self::FIRST, self::FIRST]], $after);
    }

    /** Without entries there is nothing to keep. An empty list would count as one empty entry in the points. */
    public function testRemovingTheLastOneLeavesNothing(): void
    {
        $values = ['entries' => [self::FIRST]];

        $this->assertSame([], RollingEntries::remove($values, array_key_first(RollingEntries::of($values))));
    }

    /**
     * The old "Editar" replaced a car's list by the values of one form. The
     * points still count them, so the judge must see them. Adding an entry
     * after that keeps them, as the first of the list.
     */
    public function testValuesLeftByTheOldEditarAreOneEntry(): void
    {
        $left = ['PTS' => 3.0, 'MOT' => 'Excesso'];

        $this->assertSame([$left], array_values(RollingEntries::of($left)));
        $this->assertSame(['entries' => [$left, self::SECOND]], RollingEntries::add($left, self::SECOND));
        $this->assertSame([], RollingEntries::of(['PTS' => null, 'MOT' => null]), 'a form with nothing in it is no entry');
        $this->assertSame([], RollingEntries::of([]));
    }
}
