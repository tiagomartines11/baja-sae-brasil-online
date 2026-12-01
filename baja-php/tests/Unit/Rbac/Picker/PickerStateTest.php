<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac\Picker;

use Baja\Rbac\Picker\PickerState;
use PHPUnit\Framework\TestCase;

/**
 * Reading the role page's form from a request (BAJAAPP-116).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * PHP turns form fields named like "linhas[0][programa]" into nested
 * arrays: $_POST['linhas'][0]['programa']. These tests hand PickerState
 * such arrays directly, as PHP would. Anything that is not what the form
 * sends (a list where a text was expected, a row number of a million) is
 * dropped, never trusted: the request comes from the outside.
 */
final class PickerStateTest extends TestCase
{
    /** A whole form, as "continuar" sends it. */
    public function testTheFieldsOfTheFormAreRead(): void
    {
        $state = PickerState::fromRequest([
            'role' => 'judge',
            'papel_visto' => 'judge',
            'linhas' => [
                0 => ['programa' => 'BAJA', 'evento' => '27BR', 'anteriores' => '1', 'visto' => 'BAJA/27BR'],
                3 => ['programa' => 'AERO', 'evento' => ''],
            ],
            'nodes' => ['prova:27BR/END', 'prova:27BR/END', 'prova:27BR/ACE'],
            'valid_until' => ' 2027-03-24 ',
        ]);

        $this->assertSame('judge', $state->roleCode);
        $this->assertSame('judge', $state->roleSeen);
        $this->assertSame([0, 3], array_keys($state->rows), 'row numbers are kept as sent');
        $this->assertSame(['programa' => 'BAJA', 'evento' => '27BR', 'anteriores' => true, 'visto' => 'BAJA/27BR'], $state->rows[0]);
        $this->assertNull($state->rows[3]['visto'], 'no "visto" sent: null, so it is not checked');
        $this->assertSame(['prova:27BR/END', 'prova:27BR/ACE'], $state->nodes, 'the same place twice counts once');
        $this->assertSame('2027-03-24', $state->validUntil, 'spaces around are dropped');
        $this->assertTrue($state->isTicked('prova:27BR/ACE'));
    }

    /** An empty request (the page just opened): one empty row, nothing else. */
    public function testAnEmptyRequestGivesOneEmptyRow(): void
    {
        $state = PickerState::fromRequest([]);

        $this->assertSame('', $state->roleCode);
        $this->assertNull($state->roleSeen);
        $this->assertSame([0 => PickerState::emptyRow()], $state->rows);
        $this->assertSame([], $state->nodes);
    }

    /** What the form never sends is dropped: lists instead of texts, odd row numbers, too many rows. */
    public function testMalformedFieldsAreDropped(): void
    {
        $rows = ['x' => ['programa' => 'BAJA'], 1000 => ['programa' => 'BAJA'], 2 => 'not a row', 5 => ['programa' => ['BAJA']]];
        for ($i = 10; $i < 60; $i++) {
            $rows[$i] = ['programa' => 'AERO'];
        }

        $state = PickerState::fromRequest(['role' => ['judge'], 'linhas' => $rows, 'nodes' => 'prova:1', 'valid_until' => 7]);

        $this->assertSame('', $state->roleCode);
        $this->assertArrayNotHasKey(1000, $state->rows);
        $this->assertArrayNotHasKey(2, $state->rows);
        $this->assertSame('', $state->rows[5]['programa'], 'a list where a text was expected: empty');
        $this->assertCount(PickerState::MAX_ROWS, $state->rows, 'at most MAX_ROWS rows');
        $this->assertSame([], $state->nodes);
        $this->assertSame('', $state->validUntil);
    }

    /** "+ outro lugar" adds an empty row after the last; "remover" takes one away. */
    public function testRowsAreAddedAndRemoved(): void
    {
        $state = PickerState::fromRequest(['linhas' => [0 => ['programa' => 'BAJA'], 4 => ['programa' => 'AERO']]]);

        $more = $state->withNewRow();
        $this->assertSame([0, 4, 5], array_keys($more->rows));
        $this->assertSame(PickerState::emptyRow(), $more->rows[5]);

        $less = $more->withoutRow(0);
        $this->assertSame([4, 5], array_keys($less->rows));
    }

    /** Removing the only row leaves an empty one: the form always has a row. */
    public function testTheLastRowStays(): void
    {
        $state = PickerState::fromRequest(['linhas' => [0 => ['programa' => 'BAJA']]])->withoutRow(0);

        $this->assertSame([0 => PickerState::emptyRow()], $state->rows);
    }
}
