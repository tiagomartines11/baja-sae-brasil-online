/*
 * Tests for sorting.ts: ordering a results table by a column.
 *
 * The little table used here has three teams and two value columns:
 *
 *   key   car  team      column 0 (Projeto)  column 1 (Enduro)
 *   "5"    5   Poli              250                400
 *   "12"  12   Araucária         300              (none)
 *   "7"    7   Sabiá             250                "DNF"
 *
 * The official ranking is 5, 12, 7.
 */
import { describe, expect, it } from 'vitest';
import {
	choiceAfterPressing,
	OFFICIAL_ORDER,
	sortRowKeys,
	type SortableRow,
	type SortChoice
} from './sorting';

const rows: SortableRow[] = [
	{ key: '5', carNumber: 5, teamName: 'Poli', sortValues: [250, 400] },
	{ key: '12', carNumber: 12, teamName: 'Araucária', sortValues: [300, null] },
	{ key: '7', carNumber: 7, teamName: 'Sabiá', sortValues: [250, 'DNF'] }
];
const rowsByKey = new Map(rows.map((row) => [row.key, row]));
const officialRanking = ['5', '12', '7'];

function sortedBy(choice: SortChoice): string[] {
	return sortRowKeys(rowsByKey, officialRanking, choice);
}

describe('sortRowKeys', () => {
	it('keeps the official ranking when asked for it', () => {
		expect(sortedBy(OFFICIAL_ORDER)).toEqual(['5', '12', '7']);
	});

	it('can show the official ranking from last to first', () => {
		expect(sortedBy({ column: 'ranking', direction: 'descending' })).toEqual(['7', '12', '5']);
	});

	it('sorts by car number as numbers, so 12 comes after 7', () => {
		// Sorted as text, "12" would come before "5". It must not.
		expect(sortedBy({ column: 'carNumber', direction: 'ascending' })).toEqual(['5', '7', '12']);
	});

	it('sorts team names alphabetically, ignoring accents', () => {
		expect(sortedBy({ column: 'teamName', direction: 'ascending' })).toEqual(['12', '5', '7']);
	});

	it('sorts a value column from highest to lowest', () => {
		expect(sortedBy({ column: { valueColumn: 0 }, direction: 'descending' })).toEqual(['12', '5', '7']);
	});

	it('keeps teams with equal values in their official order', () => {
		// Cars 5 and 7 both have 250 in column 0; 5 is ahead in the ranking.
		expect(sortedBy({ column: { valueColumn: 0 }, direction: 'ascending' })).toEqual(['5', '7', '12']);
	});

	it('puts a team without a value last, whichever the direction', () => {
		// Car 12 has nothing in column 1.
		expect(sortedBy({ column: { valueColumn: 1 }, direction: 'descending' }).at(-1)).toBe('12');
		expect(sortedBy({ column: { valueColumn: 1 }, direction: 'ascending' }).at(-1)).toBe('12');
	});

	it('puts numbers before words such as DNF when ascending', () => {
		expect(sortedBy({ column: { valueColumn: 1 }, direction: 'ascending' })).toEqual(['5', '7', '12']);
	});

	it('does not change the list it was given', () => {
		sortedBy({ column: 'carNumber', direction: 'descending' });
		expect(officialRanking).toEqual(['5', '12', '7']);
	});
});

describe('choiceAfterPressing (what pressing a header does)', () => {
	const columnIsNumeric = true;

	it('starts a numeric column with the biggest numbers first', () => {
		expect(choiceAfterPressing(OFFICIAL_ORDER, { valueColumn: 1 }, columnIsNumeric)).toEqual({
			column: { valueColumn: 1 },
			direction: 'descending'
		});
	});

	it('starts a text column from A to Z', () => {
		expect(choiceAfterPressing(OFFICIAL_ORDER, 'teamName', !columnIsNumeric)).toEqual({
			column: 'teamName',
			direction: 'ascending'
		});
	});

	it('reverses the direction when the same header is pressed again', () => {
		const sortedByColumn1: SortChoice = { column: { valueColumn: 1 }, direction: 'descending' };
		expect(choiceAfterPressing(sortedByColumn1, { valueColumn: 1 }, columnIsNumeric).direction).toBe('ascending');
	});

	it('returns to the official order when "Pos." is pressed', () => {
		const sortedByTeam: SortChoice = { column: 'teamName', direction: 'descending' };
		expect(choiceAfterPressing(sortedByTeam, 'ranking', columnIsNumeric)).toEqual(OFFICIAL_ORDER);
	});
});
