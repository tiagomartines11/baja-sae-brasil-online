/** Sorting a list that is all in the browser: what each press on a header does to its order. */
import { describe, expect, it } from 'vitest';
import { sortRows } from './sorting.svelte.ts';

// In the usual order, which is no order that a computer would guess.
const rows = [{ name: 'Vegana', people: 3 }, { name: 'Água de coco', people: 12 }, { name: 'Lactose', people: 3 }, { name: 'banana', people: 1 }];
const sorted = (sort: string) => sortRows(rows, sort, (row, column) => (column === 'name' ? row.name : row.people)).map(({ name }) => name);

describe('sorting', () => {
	it('names as people order them: accents and capitals do not matter', () => {
		// Letter by letter, as a computer does, "Água" would come after "Vegana", and "banana" too.
		expect(sorted('name')).toEqual(['Água de coco', 'banana', 'Lactose', 'Vegana']);
		expect(sorted('-name')).toEqual(['Vegana', 'Lactose', 'banana', 'Água de coco']);
	});

	it('numbers by size, and not as words', () => {
		// As words, "12" comes before "3".
		expect(sorted('people')).toEqual(['banana', 'Vegana', 'Lactose', 'Água de coco']);
	});

	it('equal ones stay in the usual order, both ways', () => {
		// Vegana and Lactose have 3 each, and Vegana usually comes first.
		expect(sorted('-people')).toEqual(['Água de coco', 'Vegana', 'Lactose', 'banana']);
	});

	it('without a column it is the usual order, and the list it was given did not change', () => {
		expect(sorted('')).toEqual(['Vegana', 'Água de coco', 'Lactose', 'banana']);
	});
});
