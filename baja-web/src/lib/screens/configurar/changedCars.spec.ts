import { describe, expect, it } from 'vitest';
import { sortRows } from '#lib/components/columnSort.ts';
import { changeSortValue, mainValue, type ChangedCar } from './changedCars.ts';

const car = (number: number, after: number | null, values: Record<string, string | null>): ChangedCar => ({
	car: number,
	team: `Equipe ${number}`,
	position: { before: 1, after },
	values: Object.entries(values).map(([name, value]) => ({ name, before: '0', after: value }))
});
const cars = [car(4, 2, { Tempo: '500', Pontos: '100' }), car(12, null, { Pontos: '33.33' }), car(3, 10, { Pontos: null }), car(5, 9, { Tempo: '1' })];

describe('mainValue', () => {
	it('is the one that changes in most cars', () => expect(mainValue(cars)).toBe('Pontos'));
	it('is the first in a tie', () => expect(mainValue([cars[0]])).toBe('Tempo'));
	it('is none when only positions change', () => expect(mainValue([car(1, 2, {})])).toBeNull());
});

describe('changeSortValue', () => {
	const order = (column: string) => sortRows(cars, (one) => changeSortValue(one, column, mainValue(cars)), 'ascending').map((one) => one.car);
	it('sorts cars by number', () => expect(order('car')).toEqual([3, 4, 5, 12]));
	it('sorts by the new position, and a car without one last', () => expect(order('position')).toEqual([4, 5, 3, 12]));
	it('sorts by the new value, and a car without it last', () => expect(order('values')).toEqual([12, 4, 3, 5]));
});
