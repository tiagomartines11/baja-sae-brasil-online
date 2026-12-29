import { describe, expect, it } from 'vitest';
import { sortAfterPress, sortRows, sortValueOf, type ColumnSort, type SortValue } from './columnSort.ts';

/** Sorts a column of values. */
const sorted = (values: SortValue[], direction: 'ascending' | 'descending' = 'ascending') => sortRows(values, (value) => value, direction);

describe('sortAfterPress', () => {
	it('goes up, down, and back to the own order', () => {
		let sort: ColumnSort = null;
		sort = sortAfterPress(sort, 'team');
		expect(sort).toEqual({ column: 'team', direction: 'ascending' });
		sort = sortAfterPress(sort, 'team');
		expect(sort).toEqual({ column: 'team', direction: 'descending' });
		expect(sortAfterPress(sort, 'team')).toBeNull();
	});

	it('starts again on another column', () => {
		expect(sortAfterPress({ column: 'team', direction: 'descending' }, 'car')).toEqual({ column: 'car', direction: 'ascending' });
	});
});

describe('sortRows', () => {
	it('sorts numbers as numbers', () => {
		expect(sorted([10, 9, -5, 100, 0])).toEqual([-5, 0, 9, 10, 100]);
		expect(sorted([10, 9, -5, 100, 0], 'descending')).toEqual([100, 10, 9, 0, -5]);
	});

	it('sorts words as a Portuguese dictionary does', () => {
		expect(sorted(['Zebu', 'água', 'Órbita', 'abelha', 'Bode', 'ONÇA'])).toEqual(['abelha', 'água', 'Bode', 'ONÇA', 'Órbita', 'Zebu']);
		expect(sorted(['Equipe 10', 'Equipe 9'])).toEqual(['Equipe 9', 'Equipe 10']);
	});

	it('takes capital and small letters as the same', () => {
		expect(sorted(['tucano', 'TUCANO', 'Tucano'])).toEqual(['tucano', 'TUCANO', 'Tucano']);
	});

	it('keeps empty values last in both directions', () => {
		expect(sorted([null, 2, '', 1, NaN])).toEqual([1, 2, null, '', NaN]);
		expect(sorted([null, 2, '', 1, NaN], 'descending')).toEqual([2, 1, null, '', NaN]);
	});

	it('puts words after numbers', () => {
		expect(sorted(['DNF', 12, 3])).toEqual([3, 12, 'DNF']);
	});

	it('keeps ties in the order given, in both directions', () => {
		const cars = [
			{ car: 7, laps: 3 },
			{ car: 2, laps: 5 },
			{ car: 9, laps: 3 },
			{ car: 4, laps: null },
			{ car: 1, laps: 3 },
			{ car: 3, laps: null }
		];
		const order = (direction: 'ascending' | 'descending') => sortRows(cars, ({ laps }) => laps, direction).map(({ car }) => car);
		expect(order('ascending')).toEqual([7, 9, 1, 2, 4, 3]);
		expect(order('descending')).toEqual([2, 7, 9, 1, 4, 3]);
	});

	it('does not change the list given', () => {
		const rows = [2, 1];
		sortRows(rows, (row) => row, 'ascending');
		expect(rows).toEqual([2, 1]);
	});
});

describe('sortValueOf', () => {
	it.each([
		['4,35', 4.35],
		['4.35', 4.35],
		['-10', -10],
		['−10', -10],
		[' 7 ', 7],
		['10:30', '10:30'],
		['DNF', 'DNF'],
		['1, 2', '1, 2'],
		['', null],
		['  ', null],
		[null, null],
		[undefined, null]
	])('%j is %j', (text, value) => expect(sortValueOf(text)).toBe(value));
});
