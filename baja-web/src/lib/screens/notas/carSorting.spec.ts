import { describe, expect, it } from 'vitest';
import { sortRows } from '#lib/components/columnSort.ts';
import { carSortValue, fieldColumn, type CarRow } from './carSorting.ts';
import type { ScoreField } from './scoreForm.ts';

const field = (code: string, type: string, options: { value: string; label: string }[] = []) => ({ code, name: code, type, options, multiple: false }) as unknown as ScoreField;
const fields = [field('T', 'number'), field('HORA', 'time'), field('NOTA', 'enum', [{ value: 'a', label: 'Ruim' }, { value: 'b', label: 'Bom' }, { value: 'c', label: '-10' }, { value: 'd', label: '-5' }]), field('team', 'number')];
const row = (number: number, values: Record<string, string> = {}, more: Partial<CarRow> = {}): CarRow => ({ number, team: `Equipe ${number}`, values, entries: 0, statusText: 'sem nota', isGone: false, ...more });
const order = (rows: CarRow[], column: string) => sortRows(rows, (one) => carSortValue(one, column, fields), 'ascending').map(({ number }) => number);

describe('carSortValue', () => {
	it('sorts a number as a number, and a car without it last', () => {
		expect(order([row(1), row(2, { T: '100' }), row(3, { T: '9.5' }), row(4, { T: '21.25' })], fieldColumn('T'))).toEqual([3, 4, 2, 1]);
	});

	it('sorts hours', () => {
		expect(order([row(1, { HORA: '10:30' }), row(2, { HORA: '09:45' }), row(3, { HORA: '10:05' })], fieldColumn('HORA'))).toEqual([2, 3, 1]);
	});

	it('sorts options by their names, as numbers when they are', () => {
		expect(order([row(1, { NOTA: 'a' }), row(2, { NOTA: 'b' })], fieldColumn('NOTA'))).toEqual([2, 1]);
		expect(order([row(1, { NOTA: 'd' }), row(2, { NOTA: 'c' })], fieldColumn('NOTA'))).toEqual([2, 1]);
	});

	it('does not take a field called "team" for the team', () => {
		expect(carSortValue(row(1, { team: '3' }), fieldColumn('team'), fields)).toBe(3);
		expect(carSortValue(row(1, { team: '3' }), 'team', fields)).toBe('Equipe 1');
	});

	it('takes no entries as empty, and a car that left after the numbers', () => {
		const rows = [row(1), row(2, {}, { entries: 3, isGone: true, statusText: 'não está mais presente' }), row(3, {}, { entries: 12 }), row(4, {}, { entries: 2 })];
		expect(order(rows, 'entries')).toEqual([4, 3, 2, 1]);
	});

	it('has nothing for a column that is no longer in the form', () => {
		expect(carSortValue(row(1, { OLD: '3' }), fieldColumn('OLD'), fields)).toBeNull();
	});
});
